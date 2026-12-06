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

$password = 'PayPass2026!';
$hash = PasswordHasher::hash($password);
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};

$bizA = $insert('businesses', ['slug' => 'pay-air', 'name' => 'Pay Air HVAC', 'status' => 'active', 'subscription_plan' => 'pro', 'currency' => 'PHP']);
$bizB = $insert('businesses', ['slug' => 'other-pay', 'name' => 'Other Pay HVAC', 'status' => 'active', 'subscription_plan' => 'pro']);

$insert('users', ['business_id' => $bizA, 'role' => 'business_admin', 'full_name' => 'Admin A', 'email' => 'admin@payair.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizA, 'role' => 'staff', 'full_name' => 'Staff A', 'email' => 'staff@payair.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizB, 'role' => 'business_admin', 'full_name' => 'Admin B', 'email' => 'admin@otherpay.ph', 'password_hash' => $hash]);

$custA = $insert('customers', ['business_id' => $bizA, 'customer_code' => 'CUST-0001', 'full_name' => 'Rockwell Residences']);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = [], array $query = []) use ($app, &$ipSeq): Response {
    $ip = '10.8.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), $query, $raw, $ip, Request::cleanRequestId(null)));
};

$login = static function (string $email, string $slug) use ($call, $password): string {
    $res = $call('POST', '/v1/auth/login', ['email' => $email, 'password' => $password, 'business_slug' => $slug]);
    assertSame(200, $res->status);
    return (string) $res->body['data']['token'];
};

$adminAAuth = ['Authorization' => 'Bearer ' . $login('admin@payair.ph', 'pay-air')];
$staffAAuth = ['Authorization' => 'Bearer ' . $login('staff@payair.ph', 'pay-air')];
$adminBAuth = ['Authorization' => 'Bearer ' . $login('admin@otherpay.ph', 'other-pay')];

$invRes = $call('POST', '/v1/invoices', [
    'customer_id' => $custA,
    'document_type' => 'invoice',
    'status' => 'issued',
    'issue_date' => '2026-11-30',
    'due_date' => '2026-12-15',
    'items' => [
        ['item_type' => 'unit_sale', 'description' => 'Panasonic 2.0HP Split Inverter', 'quantity' => 1, 'unit_price' => 45000.00],
        ['item_type' => 'service', 'description' => 'Standard Installation', 'quantity' => 1, 'unit_price' => 5000.00],
    ],
], $staffAAuth);
assertSame(201, $invRes->status);
$invoiceId = (int) $invRes->body['data']['id'];

return [
    'posts partial GCash payment, updates AR balance to partially_paid, and enforces idempotency replay' => static function () use ($call, $staffAAuth, $invoiceId, $pdo, $bizA): void {
        $headers = array_merge($staffAAuth, ['Idempotency-Key' => 'idem-gcash-20261130-001']);
        $payload = [
            'payment_date' => '2026-11-30',
            'amount' => 20000.00,
            'method' => 'gcash',
            'reference_number' => 'GCASH-99887766',
            'or_number' => 'OR-2026-0101',
            'notes' => '40% Downpayment via GCash',
        ];

        $res = $call('POST', "/v1/invoices/{$invoiceId}/payments", $payload, $headers);
        assertSame(201, $res->status);
        assertSame(false, $res->body['meta']['idempotent_replay']);

        $payment = $res->body['data']['payment'];
        $invoice = $res->body['data']['invoice'];
        assertSame(20000.0, $payment['amount']);
        assertSame('gcash', $payment['method']);
        assertSame('OR-2026-0101', $payment['or_number']);
        assertSame(20000.0, $invoice['amount_paid']);
        assertSame(30000.0, $invoice['balance_due']);
        assertSame('partially_paid', $invoice['status']);

        // Replaying with the exact same Idempotency-Key returns 200 without double-charging
        $replay = $call('POST', "/v1/invoices/{$invoiceId}/payments", $payload, $headers);
        assertSame(200, $replay->status);
        assertSame(true, $replay->body['meta']['idempotent_replay']);
        assertSame($payment['id'], $replay->body['data']['payment']['id']);
        assertSame(30000.0, $replay->body['data']['invoice']['balance_due']);

        $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'payment.posted' AND business_id = {$bizA}")->fetchColumn();
        assertSame(1, $auditCount);
    },

    'posts remaining balance via bank_transfer to mark invoice paid and updates AR ledger summary' => static function () use ($call, $staffAAuth, $invoiceId): void {
        $res = $call('POST', "/v1/invoices/{$invoiceId}/payments", [
            'payment_date' => '2026-11-30',
            'amount' => 30000.00,
            'method' => 'bank_transfer',
            'reference_number' => 'BPI-FT-554433',
            'or_number' => 'OR-2026-0102',
            'idempotency_key' => 'idem-bank-20261130-002',
        ], $staffAAuth);

        assertSame(201, $res->status);
        $invoice = $res->body['data']['invoice'];
        assertSame(50000.0, $invoice['amount_paid']);
        assertSame(0.0, $invoice['balance_due']);
        assertSame('paid', $invoice['status']);
        assertSame(2, count($invoice['payments']));

        $ledger = $call('GET', '/v1/payments', null, $staffAAuth);
        assertSame(200, $ledger->status);
        assertSame(2, $ledger->body['meta']['total']);
        assertSame(50000.0, $ledger->body['meta']['summary']['total_posted']);
        assertSame(20000.0, $ledger->body['meta']['summary']['gcash_total']);
        assertSame(30000.0, $ledger->body['meta']['summary']['bank_transfer_total']);
    },

    'blocks overpayment, missing idempotency key, payment on paid/draft invoice, and cross-tenant access' => static function () use ($call, $adminAAuth, $adminBAuth, $invoiceId, $custA): void {
        // Already paid invoice rejects another payment
        $alreadyPaid = $call('POST', "/v1/invoices/{$invoiceId}/payments", [
            'payment_date' => '2026-11-30',
            'amount' => 100.00,
            'method' => 'cash',
            'idempotency_key' => 'idem-extra-20261130-003',
        ], $adminAAuth);
        assertSame(422, $alreadyPaid->status);

        // Create a new issued invoice of 1,500.00 and attempt overpayment of 2,000.00
        $newInv = $call('POST', '/v1/invoices', [
            'customer_id' => $custA,
            'status' => 'issued',
            'issue_date' => '2026-11-30',
            'items' => [['item_type' => 'service', 'description' => 'General Cleaning', 'quantity' => 1, 'unit_price' => 1500.00]],
        ], $adminAAuth);
        $newInvId = (int) $newInv->body['data']['id'];

        $overpay = $call('POST', "/v1/invoices/{$newInvId}/payments", [
            'payment_date' => '2026-11-30',
            'amount' => 2000.00,
            'method' => 'cash',
            'idempotency_key' => 'idem-overpay-20261130-004',
        ], $adminAAuth);
        assertSame(422, $overpay->status);

        // Missing idempotency_key -> 422
        $noKey = $call('POST', "/v1/invoices/{$newInvId}/payments", [
            'payment_date' => '2026-11-30',
            'amount' => 500.00,
            'method' => 'cash',
        ], $adminAAuth);
        assertSame(422, $noKey->status);

        // Reusing an existing idempotency key on a DIFFERENT invoice -> 409 Conflict
        $conflict = $call('POST', "/v1/invoices/{$newInvId}/payments", [
            'payment_date' => '2026-11-30',
            'amount' => 500.00,
            'method' => 'cash',
            'idempotency_key' => 'idem-gcash-20261130-001',
        ], $adminAAuth);
        assertSame(409, $conflict->status);

        // Cross-tenant access blocked with 404
        assertSame(404, $call('GET', "/v1/invoices/{$invoiceId}/payments", null, $adminBAuth)->status);
    },

    'cleanup payment test db' => static function () use ($db): void {
        dropTestDb($db);
    },
];
