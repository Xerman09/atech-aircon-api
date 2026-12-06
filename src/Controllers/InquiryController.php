<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Audit\AuditLogger;
use App\Auth\Guard;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Support\Input;
use App\Support\Time;
use PDO;
use Throwable;

/**
 * Tenant-scoped inquiry queue & 1-click customer conversion.
 * Every query filters by `business_id = :business_id AND is_deleted = 0`.
 */
final class InquiryController
{
    public const MAX_PER_PAGE = 50;
    private const STATUSES = ['new', 'contacted', 'converted', 'closed', 'spam'];
    private const SERVICE_TYPES = [
        'installation',
        'cleaning',
        'repair',
        'pms',
        'freon_charging',
        'inspection',
        'unit_purchase',
        'other',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
    ) {
    }

    /** GET /v1/inquiries?q=&status=&service_type=&page=1&per_page=20 */
    public function index(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $q = self::filter($request->query['q'] ?? null, 100);
        $status = self::enumFilter($request->query['status'] ?? null, self::STATUSES, 'status');
        $serviceType = self::enumFilter($request->query['service_type'] ?? null, self::SERVICE_TYPES, 'service_type');
        $page = self::positiveInt($request->query['page'] ?? '1', 'page', 10000);
        $perPage = self::positiveInt($request->query['per_page'] ?? '20', 'per_page', self::MAX_PER_PAGE);

        $where = ['business_id = :business_id', 'is_deleted = 0'];
        $params = ['business_id' => $businessId];

        if ($q !== null) {
            $like = '%' . self::escapeLike($q) . '%';
            $where[] = "(full_name LIKE :q1 ESCAPE '!' OR phone LIKE :q2 ESCAPE '!' OR email LIKE :q3 ESCAPE '!' OR city LIKE :q4 ESCAPE '!')";
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
        }
        if ($status !== null) {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }
        if ($serviceType !== null) {
            $where[] = 'service_type = :service_type';
            $params['service_type'] = $serviceType;
        }
        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM inquiries WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            "SELECT id, business_id, full_name, phone, email, address_line, barangay, city,
                    service_type, preferred_date, message, status, converted_customer_id, converted_at,
                    consent_given, consent_version, consent_at, source, created_at
             FROM inquiries
             WHERE {$whereSql}
             ORDER BY FIELD(status, 'new', 'contacted', 'converted', 'closed', 'spam'), created_at DESC, id DESC
             LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map([self::class, 'formatInquiry'], $stmt->fetchAll());

        return Response::ok($items, [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
        ]);
    }

    /** PATCH /v1/inquiries/{id}/status  { status } */
    public function updateStatus(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '');
        $existing = $this->findInquiryOrFail($businessId, $id);

        $in = new Input($request->json());
        $nextStatus = $in->oneOf('status', ['new', 'contacted', 'closed', 'spam']);
        $in->validate();

        $this->pdo->prepare(
            'UPDATE inquiries SET status = :status, updated_by = :actor WHERE business_id = :business_id AND id = :id AND is_deleted = 0'
        )->execute([
            'status' => $nextStatus,
            'actor' => $ctx->userId,
            'business_id' => $businessId,
            'id' => $id,
        ]);

        $this->audit->log('inquiry.status.updated', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'inquiry',
            'entity_id' => $id,
            'old' => ['status' => $existing['status']],
            'new' => ['status' => $nextStatus],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok(self::formatInquiry($this->findInquiryOrFail($businessId, $id)));
    }

    /** POST /v1/inquiries/{id}/convert — 1-click convert inquiry into a customer record. */
    public function convert(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '');

        $this->pdo->beginTransaction();
        try {
            $lockStmt = $this->pdo->prepare(
                'SELECT id, business_id, full_name, phone, email, address_line, barangay, city,
                        service_type, preferred_date, message, status, converted_customer_id, converted_at,
                        consent_given, consent_version, consent_at, source, created_at
                 FROM inquiries
                 WHERE business_id = :business_id AND id = :id AND is_deleted = 0
                 LIMIT 1
                 FOR UPDATE'
            );
            $lockStmt->execute(['business_id' => $businessId, 'id' => $id]);
            $inquiry = $lockStmt->fetch();
            if ($inquiry === false) {
                $this->pdo->rollBack();
                throw HttpException::notFound('Inquiry not found.');
            }

            if ($inquiry['converted_customer_id'] !== null) {
                $custStmt = $this->pdo->prepare(
                    'SELECT id, business_id, customer_code, full_name, phone, email, address_line, barangay, city, province,
                            latitude, longitude, notes, source_inquiry_id, consent_at, created_at
                     FROM customers WHERE business_id = :business_id AND id = :id AND is_deleted = 0'
                );
                $custStmt->execute(['business_id' => $businessId, 'id' => (int) $inquiry['converted_customer_id']]);
                $existingCustomer = $custStmt->fetch();
                if ($existingCustomer !== false) {
                    $this->pdo->commit();
                    return Response::ok([
                        'inquiry' => self::formatInquiry($inquiry),
                        'customer' => CustomerController::formatCustomer($existingCustomer),
                    ]);
                }
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO customers (
                    business_id, full_name, phone, email, address_line, barangay, city,
                    notes, source_inquiry_id, consent_at, created_by
                 ) VALUES (
                    :business_id, :full_name, :phone, :email, :address_line, :barangay, :city,
                    :notes, :source_inquiry_id, :consent_at, :created_by
                 )'
            );
            $insert->execute([
                'business_id' => $businessId,
                'full_name' => $inquiry['full_name'],
                'phone' => $inquiry['phone'],
                'email' => $inquiry['email'],
                'address_line' => $inquiry['address_line'],
                'barangay' => $inquiry['barangay'],
                'city' => $inquiry['city'],
                'notes' => $inquiry['message'],
                'source_inquiry_id' => $id,
                'consent_at' => $inquiry['consent_at'],
                'created_by' => $ctx->userId,
            ]);
            $customerId = (int) $this->pdo->lastInsertId();
            $code = sprintf('CUST-%04d', $customerId);

            $this->pdo->prepare('UPDATE customers SET customer_code = :code WHERE business_id = :business_id AND id = :id')
                ->execute(['code' => $code, 'business_id' => $businessId, 'id' => $customerId]);

            $this->pdo->prepare(
                "UPDATE inquiries
                 SET status = 'converted',
                     converted_customer_id = :cid,
                     converted_at = NOW(),
                     updated_by = :actor
                 WHERE business_id = :business_id AND id = :id AND is_deleted = 0"
            )->execute([
                'cid' => $customerId,
                'actor' => $ctx->userId,
                'business_id' => $businessId,
                'id' => $id,
            ]);

            $this->audit->log('inquiry.converted', [
                'business_id' => $businessId,
                'user_id' => $ctx->userId,
                'entity_type' => 'inquiry',
                'entity_id' => $id,
                'old' => ['status' => $inquiry['status']],
                'new' => ['status' => 'converted', 'converted_customer_id' => $customerId, 'customer_code' => $code],
                'ip' => $request->ip,
                'user_agent' => $request->userAgent(),
                'request_id' => $request->requestId,
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $custStmt = $this->pdo->prepare(
            'SELECT id, business_id, customer_code, full_name, phone, email, address_line, barangay, city, province,
                    latitude, longitude, notes, source_inquiry_id, consent_at, created_at
             FROM customers WHERE business_id = :business_id AND id = :id AND is_deleted = 0'
        );
        $custStmt->execute(['business_id' => $businessId, 'id' => $customerId]);
        $customer = $custStmt->fetch();

        return Response::ok([
            'inquiry' => self::formatInquiry($this->findInquiryOrFail($businessId, $id)),
            'customer' => CustomerController::formatCustomer($customer ?: []),
        ], null, 201);
    }

    /** @return array<string, mixed> */
    private function findInquiryOrFail(int $businessId, int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, business_id, full_name, phone, email, address_line, barangay, city,
                    service_type, preferred_date, message, status, converted_customer_id, converted_at,
                    consent_given, consent_version, consent_at, source, created_at
             FROM inquiries
             WHERE business_id = :business_id AND id = :id AND is_deleted = 0
             LIMIT 1'
        );
        $stmt->execute(['business_id' => $businessId, 'id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('Inquiry not found.');
        }
        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function formatInquiry(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'business_id' => (int) $row['business_id'],
            'full_name' => $row['full_name'],
            'phone' => $row['phone'],
            'email' => $row['email'],
            'address_line' => $row['address_line'],
            'barangay' => $row['barangay'],
            'city' => $row['city'],
            'service_type' => $row['service_type'],
            'preferred_date' => $row['preferred_date'],
            'message' => $row['message'],
            'status' => $row['status'],
            'converted_customer_id' => $row['converted_customer_id'] === null ? null : (int) $row['converted_customer_id'],
            'converted_at' => Time::iso($row['converted_at'] ?? null),
            'consent_given' => (int) ($row['consent_given'] ?? 0) === 1,
            'consent_version' => $row['consent_version'] ?? null,
            'consent_at' => Time::iso($row['consent_at'] ?? null),
            'source' => $row['source'] ?? 'web',
            'created_at' => Time::iso($row['created_at'] ?? null),
        ];
    }

    private static function routeId(string $raw): int
    {
        if (preg_match('/^[1-9]\d{0,18}$/', $raw) !== 1) {
            throw HttpException::notFound('Inquiry not found.');
        }
        return (int) $raw;
    }

    private static function filter(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $max) {
            throw HttpException::validation(['q' => "Search query must be at most {$max} characters."]);
        }
        return $value;
    }

    /** @param list<string> $allowed */
    private static function enumFilter(mixed $value, array $allowed, string $field): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (!in_array($value, $allowed, true)) {
            throw HttpException::validation([$field => 'Choose one of: ' . implode(', ', $allowed) . '.']);
        }
        return $value;
    }

    private static function positiveInt(mixed $value, string $field, int $max): int
    {
        if (!is_string($value) || preg_match('/^[1-9]\d{0,5}$/', $value) !== 1 || (int) $value > $max) {
            throw HttpException::validation([$field => "Must be a whole number between 1 and {$max}."]);
        }
        return (int) $value;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
