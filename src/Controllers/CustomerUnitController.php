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
 * Tenant-scoped AC Unit Registry sub-module per customer.
 * Every query filters by `business_id = :business_id AND is_deleted = 0`.
 */
final class CustomerUnitController
{
    public const UNIT_TYPES = ['window', 'split', 'floor_mounted', 'cassette', 'ducted', 'portable', 'other'];
    public const STATUSES = ['active', 'inactive', 'removed'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
    ) {
    }

    /** GET /v1/customers/{customer_id}/units?q=&unit_type=&status= */
    public function index(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $customerId = self::routeId($request->params['customer_id'] ?? '', 'Customer not found.');
        $this->ensureCustomerExists($businessId, $customerId);

        $q = self::filter($request->query['q'] ?? null, 100);
        $unitType = self::enumFilter($request->query['unit_type'] ?? null, self::UNIT_TYPES, 'unit_type');
        $status = self::enumFilter($request->query['status'] ?? null, self::STATUSES, 'status');

        $where = ['u.business_id = :business_id', 'u.customer_id = :customer_id', 'u.is_deleted = 0'];
        $params = ['business_id' => $businessId, 'customer_id' => $customerId];

        if ($q !== null) {
            $like = '%' . self::escapeLike($q) . '%';
            $where[] = "(u.brand LIKE :q1 ESCAPE '!' OR u.model LIKE :q2 ESCAPE '!' OR u.serial_number LIKE :q3 ESCAPE '!' OR u.room_location LIKE :q4 ESCAPE '!')";
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
        }
        if ($unitType !== null) {
            $where[] = 'u.unit_type = :unit_type';
            $params['unit_type'] = $unitType;
        }
        if ($status !== null) {
            $where[] = 'u.status = :status';
            $params['status'] = $status;
        }
        $whereSql = implode(' AND ', $where);

        $stmt = $this->pdo->prepare(
            "SELECT u.id, u.business_id, u.customer_id, u.brand, u.model, u.unit_type, u.horsepower,
                    u.is_inverter, u.serial_number, u.room_location, u.install_date, u.warranty_until,
                    u.status, u.notes, u.created_at,
                    COALESCE(s_stats.service_count, 0) AS service_count,
                    s_stats.last_service_date,
                    s_stats.next_pms_due_date AS next_pms_date
             FROM customer_units u
             LEFT JOIN (
                 SELECT business_id, customer_unit_id,
                        COUNT(*) AS service_count,
                        MAX(service_date) AS last_service_date,
                        MAX(next_pms_due_date) AS next_pms_due_date
                 FROM service_logs
                 WHERE is_deleted = 0 AND status != 'cancelled'
                 GROUP BY business_id, customer_unit_id
             ) s_stats ON s_stats.business_id = u.business_id AND s_stats.customer_unit_id = u.id
             WHERE {$whereSql}
             ORDER BY FIELD(u.status, 'active', 'inactive', 'removed'), u.id DESC"
        );
        $stmt->execute($params);

        $items = array_map([self::class, 'formatUnit'], $stmt->fetchAll());
        return Response::ok($items);
    }

    /** GET /v1/units/{id} */
    public function show(Request $request): Response
    {
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '', 'AC unit not found.');
        return Response::ok(self::formatUnit($this->findUnitOrFail($businessId, $id)));
    }

    /** POST /v1/customers/{customer_id}/units */
    public function store(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $customerId = self::routeId($request->params['customer_id'] ?? '', 'Customer not found.');
        $this->ensureCustomerExists($businessId, $customerId);

        $body = $request->json();
        $in = new Input($body);

        $brand = $in->string('brand', true, 60, 1);
        $model = $in->string('model', false, 100);
        $unitType = $in->oneOf('unit_type', self::UNIT_TYPES, 'split');
        $hp = self::parseHorsepower($body['horsepower'] ?? null, $in);
        $isInverter = self::parseBool($body['is_inverter'] ?? null, false);
        $serial = $in->string('serial_number', false, 100);
        $room = $in->string('room_location', false, 100);
        $installDate = self::parseDate($body['install_date'] ?? null, 'install_date', $in);
        $warrantyUntil = self::parseDate($body['warranty_until'] ?? null, 'warranty_until', $in);
        $status = $in->oneOf('status', self::STATUSES, 'active');
        $notes = $in->string('notes', false, 2000);
        $in->validate();

        $stmt = $this->pdo->prepare(
            'INSERT INTO customer_units (
                business_id, customer_id, brand, model, unit_type, horsepower, is_inverter,
                serial_number, room_location, install_date, warranty_until, status, notes, created_by
             ) VALUES (
                :business_id, :customer_id, :brand, :model, :unit_type, :horsepower, :is_inverter,
                :serial_number, :room_location, :install_date, :warranty_until, :status, :notes, :created_by
             )'
        );
        $stmt->execute([
            'business_id' => $businessId,
            'customer_id' => $customerId,
            'brand' => $brand,
            'model' => $model,
            'unit_type' => $unitType,
            'horsepower' => $hp,
            'is_inverter' => $isInverter ? 1 : 0,
            'serial_number' => $serial,
            'room_location' => $room,
            'install_date' => $installDate,
            'warranty_until' => $warrantyUntil,
            'status' => $status,
            'notes' => $notes,
            'created_by' => $ctx->userId,
        ]);

        $unitId = (int) $this->pdo->lastInsertId();

        $this->audit->log('customer_unit.created', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'customer_unit',
            'entity_id' => $unitId,
            'new' => [
                'customer_id' => $customerId,
                'brand' => $brand,
                'unit_type' => $unitType,
                'horsepower' => $hp,
                'is_inverter' => $isInverter,
            ],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok(self::formatUnit($this->findUnitOrFail($businessId, $unitId)), null, 201);
    }

    /** PATCH /v1/units/{id} */
    public function update(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '', 'AC unit not found.');
        $existing = $this->findUnitOrFail($businessId, $id);

        $body = $request->json();
        $in = new Input($body);

        $brand = array_key_exists('brand', $body) ? $in->string('brand', true, 60, 1) : (string) $existing['brand'];
        $model = array_key_exists('model', $body) ? $in->string('model', false, 100) : $existing['model'];
        $unitType = array_key_exists('unit_type', $body) ? $in->oneOf('unit_type', self::UNIT_TYPES) : (string) $existing['unit_type'];
        $hp = array_key_exists('horsepower', $body)
            ? self::parseHorsepower($body['horsepower'], $in)
            : ($existing['horsepower'] === null ? null : (float) $existing['horsepower']);
        $isInverter = array_key_exists('is_inverter', $body)
            ? self::parseBool($body['is_inverter'], false)
            : ((int) $existing['is_inverter'] === 1);
        $serial = array_key_exists('serial_number', $body) ? $in->string('serial_number', false, 100) : $existing['serial_number'];
        $room = array_key_exists('room_location', $body) ? $in->string('room_location', false, 100) : $existing['room_location'];
        $installDate = array_key_exists('install_date', $body)
            ? self::parseDate($body['install_date'], 'install_date', $in)
            : $existing['install_date'];
        $warrantyUntil = array_key_exists('warranty_until', $body)
            ? self::parseDate($body['warranty_until'], 'warranty_until', $in)
            : $existing['warranty_until'];
        $status = array_key_exists('status', $body) ? $in->oneOf('status', self::STATUSES) : (string) $existing['status'];
        $notes = array_key_exists('notes', $body) ? $in->string('notes', false, 2000) : $existing['notes'];
        $in->validate();

        $stmt = $this->pdo->prepare(
            'UPDATE customer_units
             SET brand = :brand,
                 model = :model,
                 unit_type = :unit_type,
                 horsepower = :horsepower,
                 is_inverter = :is_inverter,
                 serial_number = :serial_number,
                 room_location = :room_location,
                 install_date = :install_date,
                 warranty_until = :warranty_until,
                 status = :status,
                 notes = :notes,
                 updated_by = :actor
             WHERE business_id = :business_id AND id = :id AND is_deleted = 0'
        );
        $stmt->execute([
            'brand' => $brand,
            'model' => $model,
            'unit_type' => $unitType,
            'horsepower' => $hp,
            'is_inverter' => $isInverter ? 1 : 0,
            'serial_number' => $serial,
            'room_location' => $room,
            'install_date' => $installDate,
            'warranty_until' => $warrantyUntil,
            'status' => $status,
            'notes' => $notes,
            'actor' => $ctx->userId,
            'business_id' => $businessId,
            'id' => $id,
        ]);

        $this->audit->log('customer_unit.updated', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'customer_unit',
            'entity_id' => $id,
            'old' => ['brand' => $existing['brand'], 'status' => $existing['status'], 'room_location' => $existing['room_location']],
            'new' => ['brand' => $brand, 'status' => $status, 'room_location' => $room],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok(self::formatUnit($this->findUnitOrFail($businessId, $id)));
    }

    /** DELETE /v1/units/{id} — soft delete only (`business_admin` / `super_admin`). */
    public function destroy(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $businessId = Guard::businessId($request);
        $id = self::routeId($request->params['id'] ?? '', 'AC unit not found.');
        $existing = $this->findUnitOrFail($businessId, $id);

        $this->pdo->prepare(
            'UPDATE customer_units
             SET is_deleted = 1, deleted_at = NOW(), deleted_by = :actor, updated_by = :actor2
             WHERE business_id = :business_id AND id = :id AND is_deleted = 0'
        )->execute([
            'actor' => $ctx->userId,
            'actor2' => $ctx->userId,
            'business_id' => $businessId,
            'id' => $id,
        ]);

        $this->audit->log('customer_unit.deleted', [
            'business_id' => $businessId,
            'user_id' => $ctx->userId,
            'entity_type' => 'customer_unit',
            'entity_id' => $id,
            'old' => ['brand' => $existing['brand'], 'serial_number' => $existing['serial_number'], 'is_deleted' => 0],
            'new' => ['is_deleted' => 1],
            'ip' => $request->ip,
            'user_agent' => $request->userAgent(),
            'request_id' => $request->requestId,
        ]);

        return Response::ok(['deleted' => 1, 'id' => $id]);
    }

    private function ensureCustomerExists(int $businessId, int $customerId): void
    {
        $stmt = $this->pdo->prepare('SELECT id FROM customers WHERE business_id = :business_id AND id = :id AND is_deleted = 0 LIMIT 1');
        $stmt->execute(['business_id' => $businessId, 'id' => $customerId]);
        if ($stmt->fetch() === false) {
            throw HttpException::notFound('Customer not found.');
        }
    }

    /** @return array<string, mixed> */
    private function findUnitOrFail(int $businessId, int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.business_id, u.customer_id, u.brand, u.model, u.unit_type, u.horsepower,
                    u.is_inverter, u.serial_number, u.room_location, u.install_date, u.warranty_until,
                    u.status, u.notes, u.created_at,
                    (SELECT COUNT(*) FROM service_logs s WHERE s.business_id = u.business_id AND s.customer_unit_id = u.id AND s.is_deleted = 0) AS service_count,
                    (SELECT MAX(service_date) FROM service_logs s WHERE s.business_id = u.business_id AND s.customer_unit_id = u.id AND s.is_deleted = 0) AS last_service_date,
                    (SELECT MAX(next_pms_due_date) FROM service_logs s WHERE s.business_id = u.business_id AND s.customer_unit_id = u.id AND s.is_deleted = 0) AS next_pms_date
             FROM customer_units u
             WHERE u.business_id = :business_id AND u.id = :id AND u.is_deleted = 0
             LIMIT 1'
        );
        $stmt->execute(['business_id' => $businessId, 'id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('AC unit not found.');
        }
        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function formatUnit(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'business_id' => (int) $row['business_id'],
            'customer_id' => (int) $row['customer_id'],
            'brand' => $row['brand'],
            'model' => $row['model'],
            'unit_type' => $row['unit_type'],
            'horsepower' => $row['horsepower'] === null ? null : round((float) $row['horsepower'], 2),
            'is_inverter' => (int) $row['is_inverter'] === 1,
            'serial_number' => $row['serial_number'],
            'room_location' => $row['room_location'],
            'install_date' => $row['install_date'],
            'warranty_until' => $row['warranty_until'],
            'status' => $row['status'],
            'notes' => $row['notes'],
            'created_at' => Time::iso($row['created_at'] ?? null),
            'service_count' => (int) ($row['service_count'] ?? 0),
            'last_service_date' => $row['last_service_date'] ?? null,
            'next_pms_date' => $row['next_pms_date'] ?? null,
        ];
    }

    private static function parseBool(mixed $value, bool $default = false): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === null || $value === '') {
            return $default;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $parsed ?? $default;
    }

    private static function parseHorsepower(mixed $raw, Input $in): ?float
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_int($raw) || is_float($raw)) {
            $val = (float) $raw;
        } elseif (is_string($raw) && is_numeric(trim($raw))) {
            $val = (float) trim($raw);
        } else {
            $in->addError('horsepower', 'Horsepower must be a positive number (e.g. 1.5).');
            return null;
        }
        if (!is_finite($val) || $val <= 0 || $val > 99.99) {
            $in->addError('horsepower', 'Horsepower must be between 0.1 and 99.99.');
            return null;
        }
        return round($val, 2);
    }

    private static function parseDate(mixed $raw, string $field, Input $in): ?string
    {
        if ($raw === null || $raw === '') {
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

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
