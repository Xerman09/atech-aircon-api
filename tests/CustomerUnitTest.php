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

$password = 'UnitPass2026!';
$hash = PasswordHasher::hash($password);
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};

$bizA = $insert('businesses', ['slug' => 'kool-unit', 'name' => 'Kool Unit HVAC', 'status' => 'active']);
$bizB = $insert('businesses', ['slug' => 'other-unit', 'name' => 'Other Unit HVAC', 'status' => 'active']);

$insert('users', ['business_id' => $bizA, 'role' => 'business_admin', 'full_name' => 'Admin A', 'email' => 'admin@kool.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizA, 'role' => 'staff', 'full_name' => 'Tech A', 'email' => 'tech@kool.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizB, 'role' => 'business_admin', 'full_name' => 'Admin B', 'email' => 'admin@other.ph', 'password_hash' => $hash]);

$custA = $insert('customers', ['business_id' => $bizA, 'customer_code' => 'CUST-0001', 'full_name' => 'Rosa Rosal']);
$custB = $insert('customers', ['business_id' => $bizB, 'customer_code' => 'CUST-0002', 'full_name' => 'Other Customer']);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = [], array $query = []) use ($app, &$ipSeq): Response {
    $ip = '10.5.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), $query, $raw, $ip, Request::cleanRequestId(null)));
};

$login = static function (string $email, string $slug) use ($call, $password): string {
    $res = $call('POST', '/v1/auth/login', ['email' => $email, 'password' => $password, 'business_slug' => $slug]);
    assertSame(200, $res->status);
    return (string) $res->body['data']['token'];
};

$adminAAuth = ['Authorization' => 'Bearer ' . $login('admin@kool.ph', 'kool-unit')];
$staffAAuth = ['Authorization' => 'Bearer ' . $login('tech@kool.ph', 'kool-unit')];
$adminBAuth = ['Authorization' => 'Bearer ' . $login('admin@other.ph', 'other-unit')];

return [
    'registers AC unit for customer, increments customer unit_count, and logs audit' => static function () use ($call, $staffAAuth, $custA, $pdo, $bizA): void {
        $res = $call('POST', "/v1/customers/{$custA}/units", [
            'brand' => 'Daikin',
            'model' => 'FTKC35TVM',
            'unit_type' => 'split',
            'horsepower' => 1.5,
            'is_inverter' => true,
            'serial_number' => 'SN-DK-998877',
            'room_location' => 'Master Bedroom',
            'install_date' => '2025-04-15',
            'warranty_until' => '2028-04-15',
            'notes' => 'Outdoor condenser on balcony bracket',
        ], $staffAAuth);

        assertSame(201, $res->status);
        $unit = $res->body['data'];
        assertSame('Daikin', $unit['brand']);
        assertSame('split', $unit['unit_type']);
        assertSame(1.5, $unit['horsepower']);
        assertSame(true, $unit['is_inverter']);
        assertSame('SN-DK-998877', $unit['serial_number']);
        assertSame('Master Bedroom', $unit['room_location']);
        assertSame('2025-04-15', $unit['install_date']);

        $cust = $call('GET', "/v1/customers/{$custA}", null, $staffAAuth);
        assertSame(200, $cust->status);
        assertSame(1, $cust->body['data']['unit_count']);

        $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'customer_unit.created' AND business_id = {$bizA}")->fetchColumn();
        assertSame(1, $auditCount);

        // String "false" for is_inverter must be parsed strictly as false, not cast to true
        $nonInv = $call('POST', "/v1/customers/{$custA}/units", [
            'brand' => 'Carrier',
            'unit_type' => 'window',
            'horsepower' => 1.0,
            'is_inverter' => 'false',
        ], $staffAAuth);
        assertSame(201, $nonInv->status);
        assertSame(false, $nonInv->body['data']['is_inverter']);
    },

    'validates unit fields and blocks cross-tenant unit access' => static function () use ($call, $adminAAuth, $adminBAuth, $custA, $custB): void {
        $bad = $call('POST', "/v1/customers/{$custA}/units", [
            'brand' => '',
            'unit_type' => 'central_chiller',
            'horsepower' => -1.0,
            'install_date' => '2025-02-30',
        ], $adminAAuth);
        assertSame(422, $bad->status);
        $fields = $bad->body['error']['details']['fields'] ?? [];
        assertTrue(isset($fields['brand']), 'brand required');
        assertTrue(isset($fields['unit_type']), 'unit_type validated');
        assertTrue(isset($fields['horsepower']), 'horsepower validated');
        assertTrue(isset($fields['install_date']), 'install_date validated');

        // Cannot register or list units on another tenant's customer
        assertSame(404, $call('GET', "/v1/customers/{$custB}/units", null, $adminAAuth)->status);
        assertSame(404, $call('POST', "/v1/customers/{$custB}/units", ['brand' => 'Carrier'], $adminAAuth)->status);

        // Tenant B cannot view Tenant A's unit
        $listA = $call('GET', "/v1/customers/{$custA}/units", null, $adminAAuth);
        $unitId = (int) $listA->body['data'][0]['id'];
        assertSame(404, $call('GET', "/v1/units/{$unitId}", null, $adminBAuth)->status);
        assertSame(404, $call('PATCH', "/v1/units/{$unitId}", ['room_location' => 'Hacked'], $adminBAuth)->status);
        assertSame(404, $call('DELETE', "/v1/units/{$unitId}", null, $adminBAuth)->status);
    },

    'updates unit details, filters list, and soft-deletes (business_admin only)' => static function () use ($call, $adminAAuth, $staffAAuth, $custA, $pdo): void {
        $list = $call('GET', "/v1/customers/{$custA}/units", null, $staffAAuth, ['q' => 'SN-DK']);
        assertSame(200, $list->status);
        assertSame(1, count($list->body['data']));
        $unitId = (int) $list->body['data'][0]['id'];

        $patched = $call('PATCH', "/v1/units/{$unitId}", [
            'room_location' => 'Guest Suite',
            'status' => 'inactive',
        ], $staffAAuth);
        assertSame(200, $patched->status);
        assertSame('Guest Suite', $patched->body['data']['room_location']);
        assertSame('inactive', $patched->body['data']['status']);

        // Staff cannot delete (403); business_admin soft-deletes
        assertSame(403, $call('DELETE', "/v1/units/{$unitId}", null, $staffAAuth)->status);
        assertSame(200, $call('DELETE', "/v1/units/{$unitId}", null, $adminAAuth)->status);
        assertSame(404, $call('GET', "/v1/units/{$unitId}", null, $adminAAuth)->status);

        $rawDeleted = (int) $pdo->query("SELECT is_deleted FROM customer_units WHERE id = {$unitId}")->fetchColumn();
        assertSame(1, $rawDeleted);
    },

    'cleanup unit test db' => static function () use ($db): void {
        dropTestDb($db);
    },
];
