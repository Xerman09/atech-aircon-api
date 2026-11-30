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

$password = 'CrmPass2026!';
$hash = PasswordHasher::hash($password);
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};

$bizA = $insert('businesses', ['slug' => 'metro-cool', 'name' => 'Metro Cool Aircon', 'status' => 'active']);
$bizB = $insert('businesses', ['slug' => 'island-hvac', 'name' => 'Island HVAC', 'status' => 'active']);

$insert('users', ['business_id' => $bizA, 'role' => 'business_admin', 'full_name' => 'Admin A', 'email' => 'admin@metro.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizA, 'role' => 'staff', 'full_name' => 'Staff A', 'email' => 'staff@metro.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizB, 'role' => 'business_admin', 'full_name' => 'Admin B', 'email' => 'admin@island.ph', 'password_hash' => $hash]);

$inqA = $insert('inquiries', [
    'business_id' => $bizA,
    'full_name' => 'Liza Soberano',
    'phone' => '0917 800 1122',
    'email' => 'liza@example.ph',
    'address_line' => '18 Rockwell Dr',
    'barangay' => 'Poblacion',
    'city' => 'Makati',
    'service_type' => 'cleaning',
    'message' => '3 inverter units',
    'status' => 'new',
    'consent_given' => 1,
    'consent_version' => 'RA10173-2026-01',
    'consent_at' => '2026-11-30 10:00:00',
    'source' => 'web',
]);
$inqB = $insert('inquiries', [
    'business_id' => $bizB,
    'full_name' => 'Other Tenant Lead',
    'phone' => '0918 900 3344',
    'service_type' => 'repair',
    'status' => 'new',
    'consent_given' => 1,
    'source' => 'web',
]);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = [], array $query = []) use ($app, &$ipSeq): Response {
    $ip = '10.4.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), $query, $raw, $ip, Request::cleanRequestId(null)));
};

$login = static function (string $email, string $slug) use ($call, $password): string {
    $res = $call('POST', '/v1/auth/login', ['email' => $email, 'password' => $password, 'business_slug' => $slug]);
    assertSame(200, $res->status);
    return (string) $res->body['data']['token'];
};

$adminAAuth = ['Authorization' => 'Bearer ' . $login('admin@metro.ph', 'metro-cool')];
$staffAAuth = ['Authorization' => 'Bearer ' . $login('staff@metro.ph', 'metro-cool')];
$adminBAuth = ['Authorization' => 'Bearer ' . $login('admin@island.ph', 'island-hvac')];

return [
    'inquiry queue lists only own tenant inquiries and blocks cross-tenant access' => static function () use ($call, $adminAAuth, $inqA, $inqB): void {
        $list = $call('GET', '/v1/inquiries', null, $adminAAuth);
        assertSame(200, $list->status);
        assertSame(1, count($list->body['data']));
        assertSame($inqA, $list->body['data'][0]['id']);

        // Cross-tenant status update or convert returns 404
        assertSame(404, $call('PATCH', "/v1/inquiries/{$inqB}/status", ['status' => 'contacted'], $adminAAuth)->status);
        assertSame(404, $call('POST', "/v1/inquiries/{$inqB}/convert", null, $adminAAuth)->status);
    },

    '1-click inquiry conversion creates linked customer, is idempotent, and logs audit' => static function () use ($call, $staffAAuth, $inqA, $pdo, $bizA): void {
        $statusRes = $call('PATCH', "/v1/inquiries/{$inqA}/status", ['status' => 'contacted'], $staffAAuth);
        assertSame(200, $statusRes->status);
        assertSame('contacted', $statusRes->body['data']['status']);

        $conv = $call('POST', "/v1/inquiries/{$inqA}/convert", null, $staffAAuth);
        assertSame(201, $conv->status);
        $customer = $conv->body['data']['customer'];
        $inquiry = $conv->body['data']['inquiry'];

        assertSame('converted', $inquiry['status']);
        assertSame($customer['id'], $inquiry['converted_customer_id']);
        assertSame('Liza Soberano', $customer['full_name']);
        assertSame($inqA, $customer['source_inquiry_id']);
        assertTrue(str_starts_with((string) $customer['customer_code'], 'CUST-'), 'customer_code generated');

        // Repeat convert is idempotent and returns existing customer
        $again = $call('POST', "/v1/inquiries/{$inqA}/convert", null, $staffAAuth);
        assertSame(200, $again->status);
        assertSame($customer['id'], $again->body['data']['customer']['id']);

        $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'inquiry.converted' AND business_id = {$bizA}")->fetchColumn();
        assertSame(1, $auditCount);
    },

    'manual customer registration, geotagging validation, update, and soft delete' => static function () use ($call, $adminAAuth, $staffAAuth, $adminBAuth, $pdo): void {
        // Invalid coordinates rejected (422)
        $badCoord = $call('POST', '/v1/customers', [
            'full_name' => 'Bad Coord',
            'latitude' => 95.5,
            'longitude' => 121.0,
        ], $adminAAuth);
        assertSame(422, $badCoord->status);

        // Half coordinates rejected (422)
        $halfCoord = $call('POST', '/v1/customers', [
            'full_name' => 'Half Coord',
            'latitude' => 14.5547,
        ], $adminAAuth);
        assertSame(422, $halfCoord->status);

        // Create geotagged customer
        $created = $call('POST', '/v1/customers', [
            'full_name' => 'Marco Polo Suites',
            'phone' => '0917 222 3344',
            'email' => 'facilities@marcopolo.ph',
            'address_line' => 'Meralco Ave',
            'barangay' => 'San Antonio',
            'city' => 'Pasig',
            'province' => 'Metro Manila',
            'latitude' => 14.5869123,
            'longitude' => 121.0634123,
            'notes' => 'Commercial contract',
        ], $adminAAuth);
        assertSame(201, $created->status);
        $cid = (int) $created->body['data']['id'];
        assertSame(14.5869123, $created->body['data']['latitude']);
        assertSame(121.0634123, $created->body['data']['longitude']);

        // Geotagged filter works
        $geoList = $call('GET', '/v1/customers', null, $adminAAuth, ['geotagged' => '1']);
        assertSame(200, $geoList->status);
        assertSame(1, count($geoList->body['data']));
        assertSame($cid, $geoList->body['data'][0]['id']);

        // Update geotag coordinates via PATCH
        $updated = $call('PATCH', "/v1/customers/{$cid}", [
            'latitude' => 14.554729,
            'longitude' => 121.024445,
            'city' => 'Makati',
        ], $staffAAuth);
        assertSame(200, $updated->status);
        assertSame(14.554729, $updated->body['data']['latitude']);
        assertSame('Makati', $updated->body['data']['city']);

        // Cross-tenant access blocked (404)
        assertSame(404, $call('GET', "/v1/customers/{$cid}", null, $adminBAuth)->status);
        assertSame(404, $call('PATCH', "/v1/customers/{$cid}", ['city' => 'Cebu'], $adminBAuth)->status);
        assertSame(404, $call('DELETE', "/v1/customers/{$cid}", null, $adminBAuth)->status);

        // Staff cannot delete (403); business_admin soft-deletes
        assertSame(403, $call('DELETE', "/v1/customers/{$cid}", null, $staffAAuth)->status);
        assertSame(200, $call('DELETE', "/v1/customers/{$cid}", null, $adminAAuth)->status);
        assertSame(404, $call('GET', "/v1/customers/{$cid}", null, $adminAAuth)->status);

        $rawDeleted = (int) $pdo->query("SELECT is_deleted FROM customers WHERE id = {$cid}")->fetchColumn();
        assertSame(1, $rawDeleted, 'must be soft-deleted in database');
    },

    'cleanup crm test db' => static function () use ($db): void {
        dropTestDb($db);
    },
];
