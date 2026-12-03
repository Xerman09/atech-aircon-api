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

$password = 'DashPass2026!';
$hash = PasswordHasher::hash($password);
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};

$bizA = $insert('businesses', ['slug' => 'dash-air', 'name' => 'Dash Air HVAC', 'status' => 'active', 'subscription_plan' => 'pro', 'currency' => 'PHP']);
$bizB = $insert('businesses', ['slug' => 'other-dash', 'name' => 'Other Dash HVAC', 'status' => 'active', 'subscription_plan' => 'pro']);

$insert('users', ['business_id' => $bizA, 'role' => 'business_admin', 'full_name' => 'Admin A', 'email' => 'admin@dashair.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizB, 'role' => 'business_admin', 'full_name' => 'Admin B', 'email' => 'admin@otherdash.ph', 'password_hash' => $hash]);

$tz = new DateTimeZone('Asia/Manila');
$today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
$pmsDue = (new DateTimeImmutable('+5 days', $tz))->format('Y-m-d');

$custA = $insert('customers', [
    'business_id' => $bizA,
    'customer_code' => 'CUST-0001',
    'full_name' => 'Salcedo Tower',
    'phone' => '0917 555 1111',
    'city' => 'Makati',
    'latitude' => 14.5597,
    'longitude' => 121.0226,
]);
$unitA = $insert('customer_units', ['business_id' => $bizA, 'customer_id' => $custA, 'brand' => 'Carrier', 'model' => 'Aura 1.5HP', 'unit_type' => 'split']);
$insert('service_logs', [
    'business_id' => $bizA,
    'customer_id' => $custA,
    'customer_unit_id' => $unitA,
    'service_date' => $today,
    'service_type' => 'pms',
    'status' => 'scheduled',
    'technician_name' => 'Rico Santos',
    'next_pms_due_date' => $pmsDue,
]);
$insert('inquiries', [
    'business_id' => $bizA,
    'full_name' => 'New Web Lead',
    'phone' => '0917 999 0000',
    'service_type' => 'cleaning',
    'status' => 'new',
    'consent_given' => 1,
    'consent_version' => '2026-01',
    'consent_at' => $today . ' 09:00:00',
]);
$insert('invoices', [
    'business_id' => $bizA,
    'customer_id' => $custA,
    'invoice_number' => 'INV-2026-0001',
    'document_type' => 'invoice',
    'status' => 'issued',
    'issue_date' => $today,
    'subtotal' => 12000,
    'total_amount' => 12000,
    'amount_paid' => 0,
    'balance_due' => 12000,
]);
$insert('expenses', [
    'business_id' => $bizA,
    'expense_date' => $today,
    'category' => 'fuel_field_ops',
    'description' => 'Service van fuel',
    'amount' => 1500,
]);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = []) use ($app, &$ipSeq): Response {
    $ip = '10.10.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), [], $raw, $ip, Request::cleanRequestId(null)));
};

$login = static function (string $email, string $slug) use ($call, $password): string {
    $res = $call('POST', '/v1/auth/login', ['email' => $email, 'password' => $password, 'business_slug' => $slug]);
    assertSame(200, $res->status);
    return (string) $res->body['data']['token'];
};

$adminAAuth = ['Authorization' => 'Bearer ' . $login('admin@dashair.ph', 'dash-air')];
$adminBAuth = ['Authorization' => 'Bearer ' . $login('admin@otherdash.ph', 'other-dash')];

return [
    'returns tenant-scoped KPIs, today jobs, pending inquiries, due PMS, and geotagged pins' => static function () use ($call, $adminAAuth, $adminBAuth): void {
        $resA = $call('GET', '/v1/dashboard', null, $adminAAuth);
        assertSame(200, $resA->status);
        $d = $resA->body['data'];
        assertSame(1, $d['kpis']['today_jobs_count']);
        assertSame(1, $d['kpis']['pending_inquiries_count']);
        assertSame(1, $d['kpis']['due_pms_count']);
        assertSame(12000.0, $d['kpis']['outstanding_ar_balance']);
        assertSame(1500.0, $d['kpis']['month_expenses']);
        assertSame(1, count($d['today_jobs']));
        assertSame(1, count($d['pending_inquiries']));
        assertSame(1, count($d['due_pms']));
        assertSame(1, count($d['geotagged_customers']));
        assertSame('Salcedo Tower', $d['geotagged_customers'][0]['full_name']);

        // Tenant B sees zero of Tenant A's data
        $resB = $call('GET', '/v1/dashboard', null, $adminBAuth);
        assertSame(200, $resB->status);
        assertSame(0, $resB->body['data']['kpis']['today_jobs_count']);
        assertSame(0, count($resB->body['data']['geotagged_customers']));
    },

    'cleanup dashboard test db' => static function () use ($db): void {
        dropTestDb($db);
    },
];
