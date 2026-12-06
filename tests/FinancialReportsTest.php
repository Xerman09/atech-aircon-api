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

$password = 'FinPass2026!';
$hash = PasswordHasher::hash($password);
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};

$bizA = $insert('businesses', ['slug' => 'fin-air', 'name' => 'Fin Air HVAC', 'status' => 'active', 'subscription_plan' => 'pro', 'currency' => 'PHP']);
$bizB = $insert('businesses', ['slug' => 'other-fin', 'name' => 'Other Fin HVAC', 'status' => 'active', 'subscription_plan' => 'pro']);
$insert('users', ['business_id' => $bizA, 'role' => 'business_admin', 'full_name' => 'Admin A', 'email' => 'admin@finair.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizB, 'role' => 'business_admin', 'full_name' => 'Admin B', 'email' => 'admin@otherfin.ph', 'password_hash' => $hash]);

$custA = $insert('customers', ['business_id' => $bizA, 'customer_code' => 'CUST-0001', 'full_name' => 'One Bonifacio']);

// Invoice: 40,000 unit_sale + 10,000 service = 50,000 total (issued Nov 15, only 25,000 paid Nov 20)
$invId = $insert('invoices', [
    'business_id' => $bizA, 'customer_id' => $custA, 'invoice_number' => 'INV-2026-0001',
    'document_type' => 'invoice', 'status' => 'partially_paid', 'issue_date' => '2026-11-15',
    'subtotal' => 50000, 'total_amount' => 50000, 'amount_paid' => 25000, 'balance_due' => 25000,
]);
$insert('invoice_items', [
    'business_id' => $bizA, 'invoice_id' => $invId, 'item_type' => 'unit_sale',
    'description' => 'Daikin 2HP Inverter', 'quantity' => 1, 'unit_price' => 40000, 'line_total' => 40000,
]);
$insert('invoice_items', [
    'business_id' => $bizA, 'invoice_id' => $invId, 'item_type' => 'service',
    'description' => 'Installation Labor', 'quantity' => 1, 'unit_price' => 10000, 'line_total' => 10000,
]);
$insert('payments', [
    'business_id' => $bizA, 'invoice_id' => $invId, 'customer_id' => $custA,
    'payment_date' => '2026-11-20', 'amount' => 25000, 'method' => 'gcash', 'idempotency_key' => 'fin-pay-01', 'status' => 'posted',
]);

// Expenses in November: 12,000 cogs_parts + 3,000 fuel_field_ops + 5,000 overhead = 20,000
$insert('expenses', ['business_id' => $bizA, 'expense_date' => '2026-11-10', 'category' => 'cogs_parts', 'description' => 'Copper & Freon', 'amount' => 12000]);
$insert('expenses', ['business_id' => $bizA, 'expense_date' => '2026-11-18', 'category' => 'fuel_field_ops', 'description' => 'Van Fuel', 'amount' => 3000]);
$insert('expenses', ['business_id' => $bizA, 'expense_date' => '2026-11-25', 'category' => 'overhead', 'description' => 'Shop Rent', 'amount' => 5000]);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = [], array $query = []) use ($app, &$ipSeq): Response {
    $ip = '10.12.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), $query, $raw, $ip, Request::cleanRequestId(null)));
};

$login = static function (string $email, string $slug) use ($call, $password): string {
    $res = $call('POST', '/v1/auth/login', ['email' => $email, 'password' => $password, 'business_slug' => $slug]);
    assertSame(200, $res->status);
    return (string) $res->body['data']['token'];
};

$adminAAuth = ['Authorization' => 'Bearer ' . $login('admin@finair.ph', 'fin-air')];
$adminBAuth = ['Authorization' => 'Bearer ' . $login('admin@otherfin.ph', 'other-fin')];

return [
    'computes Accrual Basis and Cash Basis Sales, Expenses by category, and Net Income P&L' => static function () use ($call, $adminAAuth, $adminBAuth): void {
        // Accrual Basis: Gross Sales = 50,000 (40k unit_sale + 10k service), Expenses = 20,000 -> Net Income = 30,000
        $accrual = $call('GET', '/v1/reports/financials', null, $adminAAuth, [
            'date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'basis' => 'accrual',
        ]);
        assertSame(200, $accrual->status);
        $a = $accrual->body['data'];
        assertSame('accrual', $a['basis']);
        assertSame(50000.0, $a['sales']['gross_sales']);
        assertSame(40000.0, $a['sales']['unit_sales']);
        assertSame(10000.0, $a['sales']['servicing']);
        assertSame(20000.0, $a['expenses']['total_expenses']);
        assertSame(12000.0, $a['expenses']['by_category']['cogs_parts']['amount']);
        assertSame(3000.0, $a['expenses']['by_category']['fuel_field_ops']['amount']);
        assertSame(5000.0, $a['expenses']['by_category']['overhead']['amount']);
        assertSame(30000.0, $a['pnl']['net_income']);
        assertSame(60.0, $a['pnl']['profit_margin_pct']);

        // Cash Basis: Gross Sales = 25,000 (20k unit_sale + 5k service proportional), Expenses = 20,000 -> Net Income = 5,000
        $cash = $call('GET', '/v1/reports/financials', null, $adminAAuth, [
            'date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'basis' => 'cash',
        ]);
        assertSame(200, $cash->status);
        $c = $cash->body['data'];
        assertSame('cash', $c['basis']);
        assertSame(25000.0, $c['sales']['gross_sales']);
        assertSame(20000.0, $c['sales']['unit_sales']);
        assertSame(5000.0, $c['sales']['servicing']);
        assertSame(20000.0, $c['expenses']['total_expenses']);
        assertSame(5000.0, $c['pnl']['net_income']);

        // Cross-tenant isolation
        $other = $call('GET', '/v1/reports/financials', null, $adminBAuth, ['date_from' => '2026-11-01', 'date_to' => '2026-11-30']);
        assertSame(0.0, $other->body['data']['pnl']['net_income']);
    },

    'cleanup financial reports test db' => static function () use ($db): void {
        dropTestDb($db);
    },
];
