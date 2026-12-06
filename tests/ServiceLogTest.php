<?php
declare(strict_types=1);

use App\App;
use App\Auth\PasswordHasher;
use App\Http\Request;
use App\Http\Response;

$db = freshTestDb();
$pdo = $db['pdo'];
$db['migrator']->up();
$app = new App(static fn () => $pdo, dirname(__DIR__));

$password = 'ServicePass2026!';
$hash = PasswordHasher::hash($password);
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};

$bizA = $insert('businesses', ['slug' => 'pms-pro', 'name' => 'PMS Pro Aircon', 'status' => 'active', 'subscription_plan' => 'pro']);
$bizB = $insert('businesses', ['slug' => 'other-pms', 'name' => 'Other PMS', 'status' => 'active', 'subscription_plan' => 'pro']);

$insert('users', ['business_id' => $bizA, 'role' => 'business_admin', 'full_name' => 'Admin A', 'email' => 'admin@pms.ph', 'password_hash' => $hash]);
$techA = $insert('users', ['business_id' => $bizA, 'role' => 'staff', 'full_name' => 'Rico Technician', 'email' => 'rico@pms.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizB, 'role' => 'business_admin', 'full_name' => 'Admin B', 'email' => 'admin@otherpms.ph', 'password_hash' => $hash]);

$custA = $insert('customers', ['business_id' => $bizA, 'customer_code' => 'CUST-0001', 'full_name' => 'Cebu Pacific Office']);
$unitA1 = $insert('customer_units', ['business_id' => $bizA, 'customer_id' => $custA, 'brand' => 'Daikin', 'model' => 'VRV-200', 'unit_type' => 'cassette', 'room_location' => 'Boardroom']);
$unitA2 = $insert('customer_units', ['business_id' => $bizA, 'customer_id' => $custA, 'brand' => 'Carrier', 'model' => 'Split-100', 'unit_type' => 'split', 'room_location' => 'Lobby']);

$custB = $insert('customers', ['business_id' => $bizB, 'customer_code' => 'CUST-0001', 'full_name' => 'Other Customer']);
$unitB = $insert('customer_units', ['business_id' => $bizB, 'customer_id' => $custB, 'brand' => 'LG', 'unit_type' => 'window']);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = [], array $query = []) use ($app, &$ipSeq): Response {
    $ip = '10.6.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), $query, $raw, $ip, Request::cleanRequestId(null)));
};

$login = static function (string $email, string $slug) use ($call, $password): string {
    $res = $call('POST', '/v1/auth/login', ['email' => $email, 'password' => $password, 'business_slug' => $slug]);
    assertSame(200, $res->status);
    return (string) $res->body['data']['token'];
};

$adminAAuth = ['Authorization' => 'Bearer ' . $login('admin@pms.ph', 'pms-pro')];
$staffAAuth = ['Authorization' => 'Bearer ' . $login('rico@pms.ph', 'pms-pro')];
$adminBAuth = ['Authorization' => 'Bearer ' . $login('admin@otherpms.ph', 'other-pms')];

$tz = new DateTimeZone('Asia/Manila');
$today = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
$overdueDate = (new DateTimeImmutable('-5 days', $tz))->format('Y-m-d');
$dueSoonDate = (new DateTimeImmutable('+14 days', $tz))->format('Y-m-d');
$farFutureDate = (new DateTimeImmutable('+120 days', $tz))->format('Y-m-d');

return [
    'logs service history per AC unit, updates unit aggregates, and writes audit log' => static function () use ($call, $staffAAuth, $unitA1, $custA, $techA, $today, $overdueDate, $pdo, $bizA): void {
        $res = $call('POST', "/v1/units/{$unitA1}/service-logs", [
            'service_date' => $today,
            'service_type' => 'pms',
            'status' => 'completed',
            'technician_user_id' => $techA,
            'parts_used' => 'Drain hose clamp, capacitor',
            'freon_type' => 'R410A',
            'freon_used_kg' => 0.45,
            'remarks' => 'Flushed drain line and checked suction pressure.',
            'next_pms_due_date' => $overdueDate,
        ], $staffAAuth);

        assertSame(201, $res->status);
        $log = $res->body['data'];
        assertSame('pms', $log['service_type']);
        assertSame('Rico Technician', $log['technician_name']);
        assertSame(0.45, $log['freon_used_kg']);
        assertSame('overdue', $log['pms_due_state']);
        assertSame('Cebu Pacific Office', $log['customer_name']);
        assertSame('Boardroom', $log['unit_room_location']);

        // Unit aggregates reflect new service log
        $units = $call('GET', "/v1/customers/{$custA}/units", null, $staffAAuth);
        assertSame(200, $units->status);
        $u1 = array_values(array_filter($units->body['data'], static fn (array $u): bool => $u['id'] === $unitA1))[0];
        assertSame(1, $u1['service_count']);
        assertSame($today, $u1['last_service_date']);
        assertSame($overdueDate, $u1['next_pms_date']);

        $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'service_log.created' AND business_id = {$bizA}")->fetchColumn();
        assertSame(1, $auditCount);
    },

    'automated PMS due filter returns overdue and due-soon logs sorted by next_pms_due_date' => static function () use ($call, $staffAAuth, $custA, $unitA1, $unitA2, $today, $overdueDate, $dueSoonDate, $farFutureDate): void {
        // Log a due-soon service on unitA2 and a far-future PMS
        assertSame(201, $call('POST', "/v1/units/{$unitA2}/service-logs", [
            'service_date' => $today,
            'service_type' => 'cleaning',
            'technician_name' => 'Jun Tech',
            'next_pms_due_date' => $dueSoonDate,
        ], $staffAAuth)->status);

        assertSame(201, $call('POST', "/v1/units/{$unitA1}/service-logs", [
            'service_date' => $today,
            'service_type' => 'inspection',
            'technician_name' => 'Jun Tech',
            'next_pms_due_date' => $farFutureDate,
        ], $staffAAuth)->status);

        // Cancelled job with overdue PMS date must be excluded from PMS due filters
        assertSame(201, $call('POST', "/v1/units/{$unitA1}/service-logs", [
            'service_date' => $today,
            'service_type' => 'pms',
            'technician_name' => 'Jun Tech',
            'status' => 'cancelled',
            'next_pms_due_date' => $overdueDate,
        ], $staffAAuth)->status);

        // Overdue filter returns only the 1 non-cancelled overdue log
        $overdue = $call('GET', '/v1/service-logs', null, $staffAAuth, ['pms_due' => 'overdue']);
        assertSame(200, $overdue->status);
        assertSame(1, count($overdue->body['data']));
        assertSame('overdue', $overdue->body['data'][0]['pms_due_state']);

        // due_30d filter returns overdue + due_soon (2 logs), excluding farFutureDate
        $due30 = $call('GET', '/v1/service-logs', null, $staffAAuth, ['pms_due' => 'due_30d']);
        assertSame(200, $due30->status);
        assertSame(2, count($due30->body['data']));
        assertSame('overdue', $due30->body['data'][0]['pms_due_state']);
        assertSame('due_soon', $due30->body['data'][1]['pms_due_state']);

        // Cancelled log must not inflate unit service_count (2 non-cancelled logs on unitA1)
        $units = $call('GET', "/v1/customers/{$custA}/units", null, $staffAAuth);
        $u1 = array_values(array_filter($units->body['data'], static fn (array $u): bool => $u['id'] === $unitA1))[0];
        assertSame(2, $u1['service_count']);
    },

    'validates fields, blocks cross-tenant access, and enforces admin-only soft delete' => static function () use ($call, $adminAAuth, $staffAAuth, $adminBAuth, $unitA1, $unitB, $pdo): void {
        $bad = $call('POST', "/v1/units/{$unitA1}/service-logs", [
            'service_date' => 'not-a-date',
            'service_type' => 'car_wash',
            'freon_used_kg' => -2.5,
        ], $adminAAuth);
        assertSame(422, $bad->status);

        // Cross-tenant unit blocked
        assertSame(404, $call('GET', "/v1/units/{$unitB}/service-logs", null, $adminAAuth)->status);
        assertSame(404, $call('POST', "/v1/units/{$unitB}/service-logs", ['service_date' => '2026-11-30', 'service_type' => 'cleaning'], $adminAAuth)->status);

        $unitLogs = $call('GET', "/v1/units/{$unitA1}/service-logs", null, $adminAAuth);
        assertSame(200, $unitLogs->status);
        $logId = (int) $unitLogs->body['data'][0]['id'];

        // Cross-tenant update/delete blocked
        assertSame(404, $call('PATCH', "/v1/service-logs/{$logId}", ['remarks' => 'Hacked'], $adminBAuth)->status);
        assertSame(404, $call('DELETE', "/v1/service-logs/{$logId}", null, $adminBAuth)->status);

        // Staff can update, only business_admin can soft-delete
        assertSame(200, $call('PATCH', "/v1/service-logs/{$logId}", ['remarks' => 'Updated remarks'], $staffAAuth)->status);
        assertSame(403, $call('DELETE', "/v1/service-logs/{$logId}", null, $staffAAuth)->status);
        assertSame(200, $call('DELETE', "/v1/service-logs/{$logId}", null, $adminAAuth)->status);

        $rawDeleted = (int) $pdo->query("SELECT is_deleted FROM service_logs WHERE id = {$logId}")->fetchColumn();
        assertSame(1, $rawDeleted);
    },

    'cleanup service log test db' => static function () use ($db): void {
        dropTestDb($db);
    },
];
