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

$password = 'InvoicePass2026!';
$hash = PasswordHasher::hash($password);
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};

$bizA = $insert('businesses', ['slug' => 'bill-air', 'name' => 'Bill Air HVAC', 'status' => 'active', 'subscription_plan' => 'pro', 'currency' => 'PHP']);
$bizB = $insert('businesses', ['slug' => 'other-bill', 'name' => 'Other Bill HVAC', 'status' => 'active', 'subscription_plan' => 'pro']);

$insert('users', ['business_id' => $bizA, 'role' => 'business_admin', 'full_name' => 'Admin A', 'email' => 'admin@billair.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizA, 'role' => 'staff', 'full_name' => 'Staff A', 'email' => 'staff@billair.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizB, 'role' => 'business_admin', 'full_name' => 'Admin B', 'email' => 'admin@otherbill.ph', 'password_hash' => $hash]);

$custA = $insert('customers', ['business_id' => $bizA, 'customer_code' => 'CUST-0001', 'full_name' => 'SM Aura Retail']);
$unitA = $insert('customer_units', ['business_id' => $bizA, 'customer_id' => $custA, 'brand' => 'Daikin', 'model' => 'SkyAir 3HP', 'unit_type' => 'cassette']);
$logA = $insert('service_logs', ['business_id' => $bizA, 'customer_id' => $custA, 'customer_unit_id' => $unitA, 'service_date' => '2026-11-30', 'service_type' => 'installation', 'status' => 'completed']);

$custB = $insert('customers', ['business_id' => $bizB, 'customer_code' => 'CUST-0001', 'full_name' => 'Other Tenant Customer']);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = [], array $query = []) use ($app, &$ipSeq): Response {
    $ip = '10.7.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), $query, $raw, $ip, Request::cleanRequestId(null)));
};

$login = static function (string $email, string $slug) use ($call, $password): string {
    $res = $call('POST', '/v1/auth/login', ['email' => $email, 'password' => $password, 'business_slug' => $slug]);
    assertSame(200, $res->status);
    return (string) $res->body['data']['token'];
};

$adminAAuth = ['Authorization' => 'Bearer ' . $login('admin@billair.ph', 'bill-air')];
$staffAAuth = ['Authorization' => 'Bearer ' . $login('staff@billair.ph', 'bill-air')];
$adminBAuth = ['Authorization' => 'Bearer ' . $login('admin@otherbill.ph', 'other-bill')];

return [
    'creates transactional invoice combining unit sale, servicing, and parts with computed AR balance' => static function () use ($call, $staffAAuth, $custA, $unitA, $logA, $pdo, $bizA): void {
        $res = $call('POST', '/v1/invoices', [
            'customer_id' => $custA,
            'document_type' => 'invoice',
            'status' => 'issued',
            'issue_date' => '2026-11-30',
            'due_date' => '2026-12-15',
            'tax_total' => 500.00,
            'notes' => 'Net 15 terms',
            'items' => [
                [
                    'item_type' => 'unit_sale',
                    'customer_unit_id' => $unitA,
                    'description' => 'Daikin SkyAir 3.0HP Inverter Cassette',
                    'quantity' => 1,
                    'unit_price' => 68000.00,
                    'discount_amount' => 3000.00,
                ],
                [
                    'item_type' => 'service',
                    'customer_unit_id' => $unitA,
                    'service_log_id' => $logA,
                    'description' => 'Commercial Cassette Installation Labor',
                    'quantity' => 1,
                    'unit_price' => 6500.00,
                    'discount_amount' => 0,
                ],
                [
                    'item_type' => 'parts',
                    'description' => 'Extra Copper Piping & Insulation (per ft)',
                    'quantity' => 15,
                    'unit_price' => 300.00,
                    'discount_amount' => 500.00,
                ],
            ],
        ], $staffAAuth);

        assertSame(201, $res->status);
        $inv = $res->body['data'];
        assertTrue(str_starts_with((string) $inv['invoice_number'], 'INV-2026-'), 'INV number prefix');
        // Gross: 68000 + 6500 + (15*300 = 4500) = 79000.00
        assertSame(79000.0, $inv['subtotal']);
        // Discount: 3000 + 0 + 500 = 3500.00
        assertSame(3500.0, $inv['discount_total']);
        assertSame(500.0, $inv['tax_total']);
        // Total & Initial AR Balance: 79000 - 3500 + 500 = 76000.00
        assertSame(76000.0, $inv['total_amount']);
        assertSame(0.0, $inv['amount_paid']);
        assertSame(76000.0, $inv['balance_due']);
        assertSame(3, count($inv['items']));

        // Service log was linked to this invoice
        $linkedInvId = (int) $pdo->query("SELECT invoice_id FROM service_logs WHERE id = {$logA}")->fetchColumn();
        assertSame($inv['id'], $linkedInvId);

        // List endpoint returns AR summary in meta
        $list = $call('GET', '/v1/invoices', null, $staffAAuth);
        assertSame(200, $list->status);
        assertSame(76000.0, $list->body['meta']['summary']['total_billed']);
        assertSame(76000.0, $list->body['meta']['summary']['total_ar_balance']);

        $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'invoice.created' AND business_id = {$bizA}")->fetchColumn();
        assertSame(1, $auditCount);
    },

    'validates line items, date ordering, and blocks cross-tenant access' => static function () use ($call, $adminAAuth, $adminBAuth, $custA, $custB): void {
        // Empty items, due_date < issue_date, discount > gross
        $bad = $call('POST', '/v1/invoices', [
            'customer_id' => $custA,
            'issue_date' => '2026-11-30',
            'due_date' => '2026-11-01',
            'items' => [
                ['item_type' => 'service', 'description' => 'Cleaning', 'quantity' => 1, 'unit_price' => 1000, 'discount_amount' => 1500],
            ],
        ], $adminAAuth);
        assertSame(422, $bad->status);
        $fields = $bad->body['error']['details']['fields'] ?? [];
        assertTrue(isset($fields['due_date']), 'due_date before issue_date rejected');
        assertTrue(isset($fields['items.0.discount_amount']), 'excess discount rejected');

        // Cannot bill another tenant's customer
        $cross = $call('POST', '/v1/invoices', [
            'customer_id' => $custB,
            'issue_date' => '2026-11-30',
            'items' => [['item_type' => 'service', 'description' => 'Clean', 'quantity' => 1, 'unit_price' => 1000]],
        ], $adminAAuth);
        assertSame(422, $cross->status);

        // Tenant B cannot view Tenant A's invoice
        $listA = $call('GET', '/v1/invoices', null, $adminAAuth);
        $invId = (int) $listA->body['data'][0]['id'];
        assertSame(404, $call('GET', "/v1/invoices/{$invId}", null, $adminBAuth)->status);
    },

    'issues draft job order and voids unpaid invoice (business_admin only)' => static function () use ($call, $adminAAuth, $staffAAuth, $custA): void {
        $draft = $call('POST', '/v1/invoices', [
            'customer_id' => $custA,
            'document_type' => 'job_order',
            'status' => 'draft',
            'issue_date' => '2026-11-30',
            'items' => [
                ['item_type' => 'service', 'description' => 'Diagnostic check', 'quantity' => 1, 'unit_price' => 850],
            ],
        ], $staffAAuth);
        assertSame(201, $draft->status);
        $joId = (int) $draft->body['data']['id'];
        assertTrue(str_starts_with((string) $draft->body['data']['invoice_number'], 'JO-2026-'), 'JO prefix');

        // Issue draft
        $issued = $call('PATCH', "/v1/invoices/{$joId}/status", ['status' => 'issued'], $staffAAuth);
        assertSame(200, $issued->status);
        assertSame('issued', $issued->body['data']['status']);
        assertTrue($issued->body['data']['issued_at'] !== null, 'issued_at set');

        // Staff cannot void (403); business_admin voids and zeroes balance_due
        assertSame(403, $call('PATCH', "/v1/invoices/{$joId}/status", ['status' => 'void'], $staffAAuth)->status);
        $voided = $call('PATCH', "/v1/invoices/{$joId}/status", ['status' => 'void', 'reason' => 'Duplicate job order'], $adminAAuth);
        assertSame(200, $voided->status);
        assertSame('void', $voided->body['data']['status']);
        assertSame(0.0, $voided->body['data']['balance_due']);
        assertSame('Duplicate job order', $voided->body['data']['void_reason']);
    },

    'cleanup invoice test db' => static function () use ($db): void {
        dropTestDb($db);
    },
];
