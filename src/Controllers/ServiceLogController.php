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
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Historical service logging per AC unit + tenant-wide service ledger with automated PMS due filtering.
 * Every query filters by `business_id = :business_id AND is_deleted = 0`.
 */
final class ServiceLogController
{
    public const MAX_PER_PAGE = 50;
    public const STATUSES = ['scheduled', 'in_progress', 'completed', 'cancelled'];
    public const SERVICE_TYPES = [
        'installation',
        'cleaning',
        'repair',
        'pms',
        'freon_charging',
        'inspection',
        'dismantling',
        'other',
    ];
    public const PMS_FILTERS = ['due_30d', 'overdue', 'upcoming'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
    ) {
    }

    /** GET /v1/service-logs?q=&service_type=&status=&pms_due=&page=1&per_page=20 */
    public function index(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $q = self::filter($request->query['q'] ?? null, 100);
        $serviceType = self::enumFilter($request->query['service_type'] ?? null, self::SERVICE_TYPES, 'service_type');
        $status = self::enumFilter($request->query['status'] ?? null, self::STATUSES, 'status');
        $pmsDue = self::enumFilter($request->query['pms_due'] ?? null, self::PMS_FILTERS, 'pms_due');
        $page = self::positiveInt($request->query['page'] ?? '1', 'page', 10000);
        $perPage = self::positiveInt($request->query['per_page'] ?? '20', 'per_page', self::MAX_PER_PAGE);

        $where = ['s.business_id = :business_id', 's.is_deleted = 0', 'c.is_deleted = 0', 'u.is_deleted = 0'];
        $params = ['business_id' => $businessId];

        if ($q !== null) {
            $like = '%' . self::escapeLike($q) . '%';
            $where[] = "(c.full_name LIKE :q1 ESCAPE '!' OR u.brand LIKE :q2 ESCAPE '!' OR u.model LIKE :q3 ESCAPE '!' OR u.serial_number LIKE :q4 ESCAPE '!' OR s.technician_name LIKE :q5 ESCAPE '!' OR s.remarks LIKE :q6 ESCAPE '!')";
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
            $params['q5'] = $like;
            $params['q6'] = $like;
        }
        if ($serviceType !== null) {
            $where[] = 's.service_type = :service_type';
            $params['service_type'] = $serviceType;
        }
        if ($status !== null) {
            $where[] = 's.status = :status';
            $params['status'] = $status;
        }

        $today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
        $plus30 = (new DateTimeImmutable('+30 days', new DateTimeZone('Asia/Manila')))->format('Y-m-d');

        if ($pmsDue === 'overdue') {
            $where[] = "s.status != 'cancelled' AND s.next_pms_due_date IS NOT NULL AND s.next_pms_due_date < :today";
            $params['today'] = $today;
        } elseif ($pmsDue === 'due_30d') {
            $where[] = "s.status != 'cancelled' AND s.next_pms_due_date IS NOT NULL AND s.next_pms_due_date <= :plus30";
            $params['plus30'] = $plus30;
        } elseif ($pmsDue === 'upcoming') {
            $where[] = "s.status != 'cancelled' AND s.next_pms_due_date IS NOT NULL AND s.next_pms_due_date >= :today";
            $params['today'] = $today;
        }

        $whereSql = implode(' AND ', $where);
        $joins = 'FROM service_logs s
                  INNER JOIN customers c ON c.business_id = s.business_id AND c.id = s.customer_id
                  INNER JOIN customer_units u ON u.business_id = s.business_id AND u.id = s.customer_unit_id';

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) {$joins} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $orderSql = $pmsDue !== null
            ? 'ORDER BY s.next_pms_due_date ASC, s.service_date DESC, s.id DESC'
            : 'ORDER BY s.service_date DESC, s.id DESC';

        $stmt = $this->pdo->prepare(
            "SELECT s.id, s.business_id, s.customer_id, s.customer_unit_id, s.invoice_id,
                    s.service_date, s.scheduled_time, s.status, s.service_type,
                    s.technician_user_id, s.technician_name, s.parts_used, s.freon_type, s.freon_used_kg,
                    s.remarks, s.next_pms_due_date, s.completed_at, s.created_at,
                    c.full_name AS customer_name, c.customer_code, c.phone AS customer_phone,
                    u.brand AS unit_brand, u.model AS unit_model, u.unit_type, u.room_location AS unit_room_location, u.serial_number AS unit_serial_number
             {$joins}
             WHERE {$whereSql}
             {$orderSql}
             LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map(static fn (array $r): array => self::formatLog($r, $today, $plus30), $stmt->fetchAll());

        return Response::ok($items, [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
        ]);
    }

    /** GET /v1/units/{unit_id}/service-logs */
    public function unitLogs(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $unitId = self::routeId($request->params['unit_id'] ?? '', 'AC unit not found.');
        $this->findUnitOrFail($businessId, $unitId);

        $today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
        $plus30 = (new DateTimeImmutable('+30 days', new DateTimeZone('Asia/Manila')))->format('Y-m-d');

        $stmt = $this->pdo->prepare(
            'SELECT s.id, s.business_id, s.customer_id, s.customer_unit_id, s.invoice_id,
                    s.service_date, s.scheduled_time, s.status, s.service_type,
                    s.technician_user_id, s.technician_name, s.parts_used, s.freon_type, s.freon_used_kg,
                    s.remarks, s.next_pms_due_date, s.completed_at, s.created_at,
                    c.full_name AS customer_name, c.customer_code, c.phone AS customer_phone,
                    u.brand AS unit_brand, u.model AS unit_model, u.unit_type, u.room_location AS unit_room_location, u.serial_number AS unit_serial_number
             FROM service_logs s
             INNER JOIN customers c ON c.business_id = s.business_id AND c.id = s.customer_id
             INNER JOIN customer_units u ON u.business_id = s.business_id AND u.id = s.customer_unit_id
             WHERE s.business_id = :business_id AND s.customer_unit_id = :unit_id AND s.is_deleted = 0
             ORDER BY s.service_date DESC, s.id DESC'
        );
        $stmt->execute(['business_id' => $businessId, 'unit_id' => $unitId]);

        $items = array_map(static fn (array $r): array => self::formatLog($r, $today, $plus30), $stmt->fetchAll());
        return Response::ok($items);
    }

    /** POST /v1/units/{unit_id}/service-logs */
    public function store(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $unitId = self::routeId($request->params['unit_id'] ?? '', 'AC unit not found.');
        $unit = $this->findUnitOrFail($businessId, $unitId);
        $customerId = (int) $unit['customer_id'];

        $body = $request->json();
        $in = new Input($body);

        $serviceDate = self::parseDate($body['service_date'] ?? null, 'service_date', true, $in);
        $serviceType = $in->oneOf('service_type', self::SERVICE_TYPES);
        $status = $in->oneOf('status', self::STATUSES, 'completed');
        $techName = $in->string('technician_name', false, 150);
        $partsUsed = $in->string('parts_used', false, 2000);
        $freonType = $in->string('freon_type', false, 20);
        $freonKg = self::parseFreonKg($body['freon_used_kg'] ?? null, $in);
        $remarks = $in->string('remarks', false, 2000);
        $nextPmsDate = self::parseDate($body['next_pms_due_date'] ?? null, 'next_pms_due_date', false, $in);

        $techUserId = null;
        if (isset($body['technician_user_id']) && $body['technician_user_id'] !== null && $body['technician_user_id'] !== '') {
            $rawTech = $body['technician_user_id'];
            if (!is_int($rawTech) && (!is_string($rawTech) || preg_match('/^[1-9]\d{0,18}$/', $rawTech) !== 1)) {
                $in->addError('technician_user_id', 'Invalid technician account.');
            } else {
                $techStmt = $this->pdo->prepare('SELECT id, full_name FROM users WHERE business_id = :business_id AND id = :id AND is_deleted = 0 LIMIT 1');
                $techStmt->execute(['business_id' => $businessId, 'id' => (int) $rawTech]);
                $techRow = $techStmt->fetch();
                if ($techRow === false) {
                    $in->addError('technician_user_id', 'Technician not found in this business.');
                } else {
                    $techUserId = (int) $techRow['id'];
                    if ($techName === null) {
                        $techName = (string) $techRow['full_name'];
                    }
                }
            }
        }
        $in->validate();

        $completedAt = $status === 'completed' ? (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s') : null;

        $stmt = $this->pdo->prepare(
            'INSERT INTO service_logs (
                business_id, customer_id, customer_unit_id, service_date, status, service_type,
                technician_user_id, technician_name, parts_used, freon_type, freon_used_kg,
                remarks, next_pms_due_date, completed_at, created_by
             ) VALUES (
                :business_id, :customer_id, :customer_unit_id, :service_date, :status, :service_type,
                :technician_user_id, :technician_name, :parts_used, :freon_type, :freon_used_kg,
                :remarks, :next_pms_due_date, :completed_at, :created_by
             )'
        );
        $stmt->execute([
            'business_id' => $businessId,
            'customer_id' => $customerId,
            'customer_unit_id' => $unitId,
            'service_date' => $serviceDate,
            'status' => $status,
            'service_type' => $serviceType,
            'technician_user_id' => $techUserId,
            'technician_name' => $techName,
            'parts_used' => $partsUsed,
            'freon_type' => $freonType,
            'freon_used_kg' => $freonKg,
            'remarks' => $remarks,
            'next_pms_due_date' => $nextPmsDate,
            'completed_at' => $completedAt,
            'created_by' => $ctx->userId,
        ]);

        $logId = (int) $this->pdo->lastInsertId();

        $this->audit->log('service_log.created', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'service_log',
            'entity_id' => $logId,
            'new' => [
                'customer_unit_id' => $unitId,
                'service_date' => $serviceDate,
                'service_type' => $serviceType,
                'status' => $status,
                'next_pms_due_date' => $nextPmsDate,
            ],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok($this->fetchFormattedLog($businessId, $logId), null, 201);
    }

    /** PATCH /v1/service-logs/{id} */
    public function update(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '', 'Service log not found.');
        $existing = $this->findLogOrFail($businessId, $id);

        $body = $request->json();
        $in = new Input($body);

        $serviceDate = array_key_exists('service_date', $body)
            ? self::parseDate($body['service_date'], 'service_date', true, $in)
            : (string) $existing['service_date'];
        $serviceType = array_key_exists('service_type', $body)
            ? $in->oneOf('service_type', self::SERVICE_TYPES)
            : (string) $existing['service_type'];
        $status = array_key_exists('status', $body)
            ? $in->oneOf('status', self::STATUSES)
            : (string) $existing['status'];
        $techName = array_key_exists('technician_name', $body)
            ? $in->string('technician_name', false, 150)
            : $existing['technician_name'];
        $partsUsed = array_key_exists('parts_used', $body)
            ? $in->string('parts_used', false, 2000)
            : $existing['parts_used'];
        $freonType = array_key_exists('freon_type', $body)
            ? $in->string('freon_type', false, 20)
            : $existing['freon_type'];
        $freonKg = array_key_exists('freon_used_kg', $body)
            ? self::parseFreonKg($body['freon_used_kg'], $in)
            : ($existing['freon_used_kg'] === null ? null : (float) $existing['freon_used_kg']);
        $remarks = array_key_exists('remarks', $body)
            ? $in->string('remarks', false, 2000)
            : $existing['remarks'];
        $nextPmsDate = array_key_exists('next_pms_due_date', $body)
            ? self::parseDate($body['next_pms_due_date'], 'next_pms_due_date', false, $in)
            : $existing['next_pms_due_date'];
        $in->validate();

        $completedAt = $existing['completed_at'];
        if ($status === 'completed' && $completedAt === null) {
            $completedAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
        }

        $stmt = $this->pdo->prepare(
            'UPDATE service_logs
             SET service_date = :service_date,
                 service_type = :service_type,
                 status = :status,
                 technician_name = :technician_name,
                 parts_used = :parts_used,
                 freon_type = :freon_type,
                 freon_used_kg = :freon_used_kg,
                 remarks = :remarks,
                 next_pms_due_date = :next_pms_due_date,
                 completed_at = :completed_at,
                 updated_by = :actor
             WHERE business_id = :business_id AND id = :id AND is_deleted = 0'
        );
        $stmt->execute([
            'service_date' => $serviceDate,
            'service_type' => $serviceType,
            'status' => $status,
            'technician_name' => $techName,
            'parts_used' => $partsUsed,
            'freon_type' => $freonType,
            'freon_used_kg' => $freonKg,
            'remarks' => $remarks,
            'next_pms_due_date' => $nextPmsDate,
            'completed_at' => $completedAt,
            'actor' => $ctx->userId,
            'business_id' => $businessId,
            'id' => $id,
        ]);

        $this->audit->log('service_log.updated', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'service_log',
            'entity_id' => $id,
            'old' => ['service_type' => $existing['service_type'], 'status' => $existing['status'], 'next_pms_due_date' => $existing['next_pms_due_date']],
            'new' => ['service_type' => $serviceType, 'status' => $status, 'next_pms_due_date' => $nextPmsDate],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok($this->fetchFormattedLog($businessId, $id));
    }

    /** DELETE /v1/service-logs/{id} — soft delete only (`business_admin` / `super_admin`). */
    public function destroy(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '', 'Service log not found.');
        $existing = $this->findLogOrFail($businessId, $id);

        $this->pdo->prepare(
            'UPDATE service_logs
             SET is_deleted = 1, deleted_at = NOW(), deleted_by = :actor, updated_by = :actor2
             WHERE business_id = :business_id AND id = :id AND is_deleted = 0'
        )->execute([
            'actor' => $ctx->userId,
            'actor2' => $ctx->userId,
            'business_id' => $businessId,
            'id' => $id,
        ]);

        $this->audit->log('service_log.deleted', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'service_log',
            'entity_id' => $id,
            'old' => ['service_date' => $existing['service_date'], 'service_type' => $existing['service_type'], 'is_deleted' => 0],
            'new' => ['is_deleted' => 1],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok(['deleted' => 1, 'id' => $id]);
    }

    /** @return array<string, mixed> */
    private function findUnitOrFail(int $businessId, int $unitId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.customer_id
             FROM customer_units u
             INNER JOIN customers c ON c.business_id = u.business_id AND c.id = u.customer_id AND c.is_deleted = 0
             WHERE u.business_id = :business_id AND u.id = :id AND u.is_deleted = 0
             LIMIT 1'
        );
        $stmt->execute(['business_id' => $businessId, 'id' => $unitId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('AC unit not found.');
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function findLogOrFail(int $businessId, int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, business_id, customer_id, customer_unit_id, service_date, status, service_type,
                    technician_user_id, technician_name, parts_used, freon_type, freon_used_kg,
                    remarks, next_pms_due_date, completed_at
             FROM service_logs
             WHERE business_id = :business_id AND id = :id AND is_deleted = 0
             LIMIT 1'
        );
        $stmt->execute(['business_id' => $businessId, 'id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('Service log not found.');
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function fetchFormattedLog(int $businessId, int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.id, s.business_id, s.customer_id, s.customer_unit_id, s.invoice_id,
                    s.service_date, s.scheduled_time, s.status, s.service_type,
                    s.technician_user_id, s.technician_name, s.parts_used, s.freon_type, s.freon_used_kg,
                    s.remarks, s.next_pms_due_date, s.completed_at, s.created_at,
                    c.full_name AS customer_name, c.customer_code, c.phone AS customer_phone,
                    u.brand AS unit_brand, u.model AS unit_model, u.unit_type, u.room_location AS unit_room_location, u.serial_number AS unit_serial_number
             FROM service_logs s
             INNER JOIN customers c ON c.business_id = s.business_id AND c.id = s.customer_id
             INNER JOIN customer_units u ON u.business_id = s.business_id AND u.id = s.customer_unit_id
             WHERE s.business_id = :business_id AND s.id = :id AND s.is_deleted = 0
             LIMIT 1'
        );
        $stmt->execute(['business_id' => $businessId, 'id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('Service log not found.');
        }
        $today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
        $plus30 = (new DateTimeImmutable('+30 days', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
        return self::formatLog($row, $today, $plus30);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function formatLog(array $row, string $today, string $plus30): array
    {
        $due = $row['next_pms_due_date'] ?? null;
        $pmsState = null;
        if (is_string($due) && $due !== '') {
            if ($due < $today) {
                $pmsState = 'overdue';
            } elseif ($due <= $plus30) {
                $pmsState = 'due_soon';
            } else {
                $pmsState = 'upcoming';
            }
        }

        return [
            'id' => (int) $row['id'],
            'business_id' => (int) $row['business_id'],
            'customer_id' => (int) $row['customer_id'],
            'customer_unit_id' => (int) $row['customer_unit_id'],
            'invoice_id' => $row['invoice_id'] === null ? null : (int) $row['invoice_id'],
            'service_date' => $row['service_date'],
            'scheduled_time' => $row['scheduled_time'],
            'status' => $row['status'],
            'service_type' => $row['service_type'],
            'technician_user_id' => $row['technician_user_id'] === null ? null : (int) $row['technician_user_id'],
            'technician_name' => $row['technician_name'],
            'parts_used' => $row['parts_used'],
            'freon_type' => $row['freon_type'],
            'freon_used_kg' => $row['freon_used_kg'] === null ? null : round((float) $row['freon_used_kg'], 2),
            'remarks' => $row['remarks'],
            'next_pms_due_date' => $due,
            'pms_due_state' => $pmsState,
            'completed_at' => Time::iso($row['completed_at'] ?? null),
            'created_at' => Time::iso($row['created_at'] ?? null),
            'customer_name' => $row['customer_name'] ?? null,
            'customer_code' => $row['customer_code'] ?? null,
            'customer_phone' => $row['customer_phone'] ?? null,
            'unit_brand' => $row['unit_brand'] ?? null,
            'unit_model' => $row['unit_model'] ?? null,
            'unit_type' => $row['unit_type'] ?? null,
            'unit_room_location' => $row['unit_room_location'] ?? null,
            'unit_serial_number' => $row['unit_serial_number'] ?? null,
        ];
    }

    private static function parseFreonKg(mixed $raw, Input $in): ?float
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_int($raw) || is_float($raw)) {
            $val = (float) $raw;
        } elseif (is_string($raw) && is_numeric(trim($raw))) {
            $val = (float) trim($raw);
        } else {
            $in->addError('freon_used_kg', 'Freon amount must be a non-negative number.');
            return null;
        }
        if (!is_finite($val) || $val < 0 || $val > 9999.99) {
            $in->addError('freon_used_kg', 'Freon amount must be between 0 and 9999.99 kg.');
            return null;
        }
        return round($val, 2);
    }

    private static function parseDate(mixed $raw, string $field, bool $required, Input $in): ?string
    {
        if ($raw === null || $raw === '') {
            if ($required) {
                $in->addError($field, 'This field is required.');
            }
            return null;
        }
        if (!is_string($raw)) {
            $in->addError($field, 'Enter a valid date in YYYY-MM-DD format.');
            return null;
        }
        $trimmed = trim($raw);
        $tz = new DateTimeZone('Asia/Manila');
        $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, $tz)
            : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
            $in->addError($field, 'Enter a valid date in YYYY-MM-DD format.');
            return null;
        }
        return $trimmed;
    }

    private static function routeId(string $raw, string $notFoundMsg): int
    {
        if (preg_match('/^[1-9]\d{0,18}$/', $raw) !== 1) {
            throw HttpException::notFound($notFoundMsg);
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
