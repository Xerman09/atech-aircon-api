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

/**
 * Tenant-scoped Customer CRM & Geotagging controller.
 * Enforces `WHERE business_id = :business_id AND is_deleted = 0` on every read/write and soft-delete only.
 */
final class CustomerController
{
    public const MAX_PER_PAGE = 50;

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
    ) {
    }

    /** GET /v1/customers?q=&city=&geotagged=&page=1&per_page=20 */
    public function index(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $q = self::filter($request->query['q'] ?? null, 100);
        $city = self::filter($request->query['city'] ?? null, 100);
        $geotagged = $request->query['geotagged'] ?? null;
        $page = self::positiveInt($request->query['page'] ?? '1', 'page', 10000);
        $perPage = self::positiveInt($request->query['per_page'] ?? '20', 'per_page', self::MAX_PER_PAGE);

        $where = ['c.business_id = :business_id', 'c.is_deleted = 0'];
        $params = ['business_id' => $businessId];

        if ($q !== null) {
            $like = '%' . self::escapeLike($q) . '%';
            $where[] = "(c.full_name LIKE :q1 ESCAPE '!' OR c.customer_code LIKE :q2 ESCAPE '!' OR c.phone LIKE :q3 ESCAPE '!' OR c.email LIKE :q4 ESCAPE '!' OR c.city LIKE :q5 ESCAPE '!' OR c.barangay LIKE :q6 ESCAPE '!')";
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
            $params['q5'] = $like;
            $params['q6'] = $like;
        }
        if ($city !== null) {
            $where[] = 'c.city = :city';
            $params['city'] = $city;
        }
        if ($geotagged === '1' || $geotagged === 'true') {
            $where[] = 'c.latitude IS NOT NULL AND c.longitude IS NOT NULL';
        } elseif ($geotagged === '0' || $geotagged === 'false') {
            $where[] = '(c.latitude IS NULL OR c.longitude IS NULL)';
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM customers c WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT c.id, c.business_id, c.customer_code, c.full_name, c.phone, c.email,
                       c.address_line, c.barangay, c.city, c.province, c.latitude, c.longitude,
                       c.notes, c.source_inquiry_id, c.consent_at, c.created_at,
                       COALESCE(u_stats.unit_count, 0) AS unit_count
                FROM customers c
                LEFT JOIN (
                    SELECT business_id, customer_id, COUNT(*) AS unit_count
                    FROM customer_units
                    WHERE is_deleted = 0
                    GROUP BY business_id, customer_id
                ) u_stats ON u_stats.business_id = c.business_id AND u_stats.customer_id = c.id
                WHERE {$whereSql}
                ORDER BY c.created_at DESC, c.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map([self::class, 'formatCustomer'], $stmt->fetchAll());

        return Response::ok($items, [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
        ]);
    }

    /** GET /v1/customers/{id} */
    public function show(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '');
        return Response::ok(self::formatCustomer($this->findCustomerOrFail($businessId, $id)));
    }

    /** POST /v1/customers */
    public function store(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $body = $request->json();
        $in = new Input($body);

        $fullName = $in->string('full_name', true, 150, 2);
        $phone = $in->phone('phone', false);
        $email = $in->email('email', false);
        $addressLine = $in->string('address_line', false, 255);
        $barangay = $in->string('barangay', false, 100);
        $city = $in->string('city', false, 100);
        $province = $in->string('province', false, 100);
        $notes = $in->string('notes', false, 2000);
        [$lat, $lng] = self::validateCoordinates($body, $in, null, null);
        $in->validate();

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO customers (
                    business_id, full_name, phone, email, address_line, barangay, city, province,
                    latitude, longitude, notes, created_by
                 ) VALUES (
                    :business_id, :full_name, :phone, :email, :address_line, :barangay, :city, :province,
                    :latitude, :longitude, :notes, :created_by
                 )'
            );
            $stmt->execute([
                'business_id' => $businessId,
                'full_name' => $fullName,
                'phone' => $phone,
                'email' => $email,
                'address_line' => $addressLine,
                'barangay' => $barangay,
                'city' => $city,
                'province' => $province,
                'latitude' => $lat,
                'longitude' => $lng,
                'notes' => $notes,
                'created_by' => $ctx->userId,
            ]);

            $id = (int) $this->pdo->lastInsertId();
            $code = sprintf('CUST-%04d', $id);
            $this->pdo->prepare('UPDATE customers SET customer_code = :code WHERE business_id = :business_id AND id = :id')
                ->execute(['code' => $code, 'business_id' => $businessId, 'id' => $id]);

            $this->audit->log('customer.created', [
                'business_id' => $businessId,
                'user_id' => $ctx->userId,
                'entity_type' => 'customer',
                'entity_id' => $id,
                'new' => ['customer_code' => $code, 'city' => $city, 'geotagged' => $lat !== null && $lng !== null],
                'ip' => $request->ip,
                'user_agent' => $request->userAgent(),
                'request_id' => $request->requestId,
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return Response::ok(self::formatCustomer($this->findCustomerOrFail($businessId, $id)), null, 201);
    }

    /** PATCH /v1/customers/{id} */
    public function update(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '');
        $existing = $this->findCustomerOrFail($businessId, $id);

        $body = $request->json();
        $in = new Input($body);

        $fullName = array_key_exists('full_name', $body) ? $in->string('full_name', true, 150, 2) : (string) $existing['full_name'];
        $phone = array_key_exists('phone', $body) ? $in->phone('phone', false) : $existing['phone'];
        $email = array_key_exists('email', $body) ? $in->email('email', false) : $existing['email'];
        $addressLine = array_key_exists('address_line', $body) ? $in->string('address_line', false, 255) : $existing['address_line'];
        $barangay = array_key_exists('barangay', $body) ? $in->string('barangay', false, 100) : $existing['barangay'];
        $city = array_key_exists('city', $body) ? $in->string('city', false, 100) : $existing['city'];
        $province = array_key_exists('province', $body) ? $in->string('province', false, 100) : $existing['province'];
        $notes = array_key_exists('notes', $body) ? $in->string('notes', false, 2000) : $existing['notes'];

        $existingLat = $existing['latitude'] === null ? null : (float) $existing['latitude'];
        $existingLng = $existing['longitude'] === null ? null : (float) $existing['longitude'];
        [$lat, $lng] = self::validateCoordinates($body, $in, $existingLat, $existingLng);
        $in->validate();

        $stmt = $this->pdo->prepare(
            'UPDATE customers
             SET full_name = :full_name,
                 phone = :phone,
                 email = :email,
                 address_line = :address_line,
                 barangay = :barangay,
                 city = :city,
                 province = :province,
                 latitude = :latitude,
                 longitude = :longitude,
                 notes = :notes,
                 updated_by = :actor
             WHERE business_id = :business_id AND id = :id AND is_deleted = 0'
        );
        $stmt->execute([
            'full_name' => $fullName,
            'phone' => $phone,
            'email' => $email,
            'address_line' => $addressLine,
            'barangay' => $barangay,
            'city' => $city,
            'province' => $province,
            'latitude' => $lat,
            'longitude' => $lng,
            'notes' => $notes,
            'actor' => $ctx->userId,
            'business_id' => $businessId,
            'id' => $id,
        ]);

        $this->audit->log('customer.updated', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'customer',
            'entity_id' => $id,
            'old' => ['latitude' => $existingLat, 'longitude' => $existingLng, 'city' => $existing['city']],
            'new' => ['latitude' => $lat, 'longitude' => $lng, 'city' => $city],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok(self::formatCustomer($this->findCustomerOrFail($businessId, $id)));
    }

    /** DELETE /v1/customers/{id} — soft delete only (`business_admin` / `super_admin`). */
    public function destroy(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '');
        $existing = $this->findCustomerOrFail($businessId, $id);

        $this->pdo->prepare(
            'UPDATE customers SET is_deleted = 1, deleted_at = NOW(), deleted_by = :actor, updated_by = :actor2
             WHERE business_id = :business_id AND id = :id AND is_deleted = 0'
        )->execute([
            'actor' => $ctx->userId,
            'actor2' => $ctx->userId,
            'business_id' => $businessId,
            'id' => $id,
        ]);

        $this->audit->log('customer.deleted', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'customer',
            'entity_id' => $id,
            'old' => ['customer_code' => $existing['customer_code'], 'is_deleted' => 0],
            'new' => ['is_deleted' => 1],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok(['deleted' => 1, 'id' => $id]);
    }

    /** @return array<string, mixed> */
    private function findCustomerOrFail(int $businessId, int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.business_id, c.customer_code, c.full_name, c.phone, c.email,
                    c.address_line, c.barangay, c.city, c.province, c.latitude, c.longitude,
                    c.notes, c.source_inquiry_id, c.consent_at, c.created_at,
                    (SELECT COUNT(*) FROM customer_units u WHERE u.business_id = c.business_id AND u.customer_id = c.id AND u.is_deleted = 0) AS unit_count
             FROM customers c
             WHERE c.business_id = :business_id AND c.id = :id AND c.is_deleted = 0
             LIMIT 1'
        );
        $stmt->execute(['business_id' => $businessId, 'id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('Customer not found.');
        }
        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function formatCustomer(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'business_id' => (int) ($row['business_id'] ?? 0),
            'customer_code' => $row['customer_code'] ?? null,
            'full_name' => $row['full_name'] ?? '',
            'phone' => $row['phone'] ?? null,
            'email' => $row['email'] ?? null,
            'address_line' => $row['address_line'] ?? null,
            'barangay' => $row['barangay'] ?? null,
            'city' => $row['city'] ?? null,
            'province' => $row['province'] ?? null,
            'latitude' => $row['latitude'] === null ? null : round((float) $row['latitude'], 7),
            'longitude' => $row['longitude'] === null ? null : round((float) $row['longitude'], 7),
            'notes' => $row['notes'] ?? null,
            'source_inquiry_id' => ($row['source_inquiry_id'] ?? null) === null ? null : (int) $row['source_inquiry_id'],
            'consent_at' => Time::iso($row['consent_at'] ?? null),
            'created_at' => Time::iso($row['created_at'] ?? null),
            'unit_count' => (int) ($row['unit_count'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: float|null, 1: float|null}
     */
    private static function validateCoordinates(array $body, Input $in, ?float $defaultLat, ?float $defaultLng): array
    {
        $lat = array_key_exists('latitude', $body)
            ? self::parseCoord($body['latitude'], -90.0, 90.0, 'latitude', $in)
            : $defaultLat;
        $lng = array_key_exists('longitude', $body)
            ? self::parseCoord($body['longitude'], -180.0, 180.0, 'longitude', $in)
            : $defaultLng;

        if (($lat === null) !== ($lng === null) && !$in->hasError('latitude') && !$in->hasError('longitude')) {
            $missing = $lat === null ? 'latitude' : 'longitude';
            $in->addError($missing, 'Provide both latitude and longitude together, or leave both empty.');
        }

        return [$lat, $lng];
    }

    private static function parseCoord(mixed $raw, float $min, float $max, string $field, Input $in): ?float
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_int($raw) || is_float($raw)) {
            $val = (float) $raw;
        } elseif (is_string($raw) && is_numeric(trim($raw))) {
            $val = (float) trim($raw);
        } else {
            $in->addError($field, "Must be a number between {$min} and {$max}.");
            return null;
        }
        if (!is_finite($val) || $val < $min || $val > $max) {
            $in->addError($field, "Must be between {$min} and {$max}.");
            return null;
        }
        return round($val, 7);
    }

    private static function routeId(string $raw): int
    {
        if (preg_match('/^[1-9]\d{0,18}$/', $raw) !== 1) {
            throw HttpException::notFound('Customer not found.');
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
