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

$password = 'AgingPass2026!';
$hash = PasswordHasher::hash($password);
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};

$bizA = $insert('businesses', ['slug' => 'aging-air', 'name' => 'Aging Air HVAC', 'status' => 'active', 'subscription_plan' => 'pro', 'currency' => 'PHP']);
$bizB = $insert('businesses', ['slug' => 'other-aging', 'name' => 'Other Aging HVAC', 'status' => 'active', 'subscription_plan' => 'pro']);
$insert('users', ['business_id' => $bizA, 'role' => 'business_admin', 'full_name' => 'Admin A', 'email' => 'admin@agingair.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizB, 'role' => 'business_admin', 'full_name' => 'Admin B', 'email' => 'admin@otheraging.ph', 'password_hash' => $hash]);

$custA = $insert('customers', ['business_id' => $bizA, 'customer_code' => 'CUST-0001', 'full_name' => 'Grand Hyatt BGC']);

// As of 2026-11-30:
// 1. Current (due 2026-12-10): 10,000
$insert('invoices', [
    'business_id' => $bizA, 'customer_id' => $custA, 'invoice_number' => 'INV-CUR-01',
    'document_type' => 'invoice', 'status' => 'issued', 'issue_date' => '2026-11-20', 'due_date' => '2026-12-10',
    'subtotal' => 10000, 'total_amount' => 10000, 'amount_paid' => 0, 'balance_due' => 10000,
]);
// 2. 1-30 days overdue (due 2026-11-15 -> 15 days): 20,000 total - 5,000 paid = 15,000 balance
$inv15 = $insert('invoices', [
    'business_id' => $bizA, 'customer_id' => $custA, 'invoice_number' => 'INV-15D-02',
    'document_type' => 'invoice', 'status' => 'partially_paid', 'issue_date' => '2026-11-01', 'due_date' => '2026-11-15',
    'subtotal' => 20000, 'total_amount' => 20000, 'amount_paid' => 5000, 'balance_due' => 15000,
]);
$insert('payments', [
    'business_id' => $bizA, 'invoice_id' => $inv15, 'customer_id' => $custA,
    'payment_date' => '2026-11-20', 'amount' => 5000, 'method' => 'cash', 'idempotency_key' => 'aging-pay-01', 'status' => 'posted',
]);
// 3. 31-60 days overdue (due 2026-10-15 -> 46 days): 8,000
$insert('invoices', [
    'business_id' => $bizA, 'customer_id' => $custA, 'invoice_number' => 'INV-46D-03',
    'document_type' => 'invoice', 'status' => 'issued', 'issue_date' => '2026-10-01', 'due_date' => '2026-10-15',
    'subtotal' => 8000, 'total_amount' => 8000, 'amount_paid' => 0, 'balance_due' => 8000,
]);
// 4. 60+ days overdue (due 2026-09-01 -> 90 days): 12,000
$insert('invoices', [
    'business_id' => $bizA, 'customer_id' => $custA, 'invoice_number' => 'INV-90D-04',
    'document_type' => 'invoice', 'status' => 'issued', 'issue_date' => '2026-08-15', 'due_date' => '2026-09-01',
    'subtotal' => 12000, 'total_amount' => 12000, 'amount_paid' => 0, 'balance_due' => 12000,
]);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = [], array $query = []) use ($app, &$ipSeq): Response {
    $ip = '10.11.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), $query, $raw, $ip, Request::cleanRequestId(null)));
};

$login = static function (string $email, string $slug) use ($call, $password): string {
    $res = $call('POST', '/v1/auth/login', ['email' => $email, 'password' => $password, 'business_slug' => $slug]);
    assertSame(200, $res->status);
    return (string) $res->body['data']['token'];
};

$adminAAuth = ['Authorization' => 'Bearer ' . $login('admin@agingair.ph', 'aging-air')];
$adminBAuth = ['Authorization' => 'Bearer ' . $login('admin@otheraging.ph', 'other-aging')];

return [
    'categorizes unpaid AR balances into Current, 1-30, 31-60, and 60+ day brackets as of date' => static function () use ($call, $adminAAuth, $adminBAuth): void {
        $res = $call('GET', '/v1/reports/ar-aging', null, $adminAAuth, ['as_of' => '2026-11-30']);
        assertSame(200, $res->status);
        $b = $res->body['data']['brackets'];
        assertSame(10000.0, $b['current']['amount']);
        assertSame(15000.0, $b['days_1_30']['amount']);
        assertSame(8000.0, $b['days_31_60']['amount']);
        assertSame(12000.0, $b['days_60_plus']['amount']);
        assertSame(45000.0, $b['total_ar']['amount']);
        assertSame(4, count($res->body['data']['items']));

        // Filter to 60_plus bracket only
        $f = $call('GET', '/v1/reports/ar-aging', null, $adminAAuth, ['as_of' => '2026-11-30', 'bracket' => '60_plus']);
        assertSame(200, $f->status);
        assertSame(1, count($f->body['data']['items']));
        assertSame('INV-90D-04', $f->body['data']['items'][0]['invoice_number']);

        // Cross-tenant isolation
        $resB = $call('GET', '/v1/reports/ar-aging', null, $adminBAuth, ['as_of' => '2026-11-30']);
        assertSame(0.0, $resB->body['data']['brackets']['total_ar']['amount']);
    },

    'cleanup ar aging test db' => static function () use ($db): void {
        dropTestDb($db);
    },
];
