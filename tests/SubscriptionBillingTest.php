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

$hash = PasswordHasher::hash('BillingPass2026!');
$pdo->prepare("INSERT INTO businesses (slug, name, status, subscription_plan, subscription_status, phone) VALUES ('shop-one', 'Shop One Aircon', 'active', 'pro', 'past_due', '09171110001')")->execute();
$bizOne = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO businesses (slug, name, status, subscription_plan, subscription_status, phone) VALUES ('shop-two', 'Shop Two Cooling', 'active', 'starter', 'active', '09171110002')")->execute();
$bizTwo = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO users (business_id, role, full_name, email, password_hash) VALUES (NULL, 'super_admin', 'Root Billing', 'root@billing.test', :h)")->execute(['h' => $hash]);
$pdo->prepare("INSERT INTO users (business_id, role, full_name, email, password_hash) VALUES (:bid, 'business_admin', 'Owner One', 'one@shop.test', :h)")->execute(['bid' => $bizOne, 'h' => $hash]);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = [], array $query = []) use ($app, &$ipSeq): Response {
    $ip = '10.3.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), $query, $raw, $ip, Request::cleanRequestId(null)));
};

$login = static function (string $email, ?string $slug = null) use ($call): string {
    $payload = ['email' => $email, 'password' => 'BillingPass2026!'];
    if ($slug !== null) {
        $payload['business_slug'] = $slug;
    }
    $res = $call('POST', '/v1/auth/login', $payload);
    assertSame(200, $res->status);
    return (string) $res->body['data']['token'];
};

$superAuth = ['Authorization' => 'Bearer ' . $login('root@billing.test')];
$tenantAuth = ['Authorization' => 'Bearer ' . $login('one@shop.test', 'shop-one')];

return [
    'subscription billing endpoints reject unauthenticated and non-super-admin callers' => static function () use ($call, $tenantAuth): void {
        assertSame(401, $call('GET', '/v1/super-admin/subscription-billing')->status);
        assertSame(403, $call('GET', '/v1/super-admin/subscription-billing', null, $tenantAuth)->status);
        assertSame(403, $call('POST', '/v1/super-admin/subscription-invoices', [], $tenantAuth)->status);
    },

    'creates subscription bills, ranks unpaid businesses, posts partial/full payments idempotently, and aggregates profit logs' => static function () use ($call, $superAuth, $bizOne, $bizTwo, $pdo): void {
        // Bill Shop One overdue 1,999.00 PHP and Shop Two open 999.00 PHP
        $inv1Res = $call('POST', '/v1/super-admin/subscription-invoices', [
            'business_id' => $bizOne,
            'plan_key' => 'pro',
            'billing_period_start' => '2026-10-01',
            'billing_period_end' => '2026-10-31',
            'issue_date' => '2026-10-01',
            'due_date' => '2026-10-15',
            'amount_due' => 1999.00,
        ], $superAuth);
        assertSame(201, $inv1Res->status);
        $inv1Id = (int) $inv1Res->body['data']['id'];
        assertSame('overdue', $inv1Res->body['data']['status']);

        $inv2Res = $call('POST', '/v1/super-admin/subscription-invoices', [
            'business_id' => $bizTwo,
            'plan_key' => 'starter',
            'billing_period_start' => '2026-12-01',
            'billing_period_end' => '2026-12-31',
            'issue_date' => '2026-12-01',
            'due_date' => '2027-12-15',
            'amount_due' => 999.00,
        ], $superAuth);
        assertSame(201, $inv2Res->status);
        $inv2Id = (int) $inv2Res->body['data']['id'];

        // Overview shows Shop One ranked #1 unpaid with overdue balance
        $ov1 = $call('GET', '/v1/super-admin/subscription-billing', null, $superAuth);
        assertSame(200, $ov1->status);
        assertSame(2998.0, (float) $ov1->body['data']['summary']['total_unpaid_balance']);
        assertSame(1999.0, (float) $ov1->body['data']['summary']['overdue_balance']);
        assertSame(2, $ov1->body['data']['summary']['unpaid_business_count']);
        assertSame('Shop One Aircon', $ov1->body['data']['unpaid_customers'][0]['business_name']);

        // Partial payment on Shop Two (500 PHP via GCash) + duplicate idempotency rejection
        $payPart = $call('POST', "/v1/super-admin/subscription-invoices/{$inv2Id}/payments", [
            'payment_date' => '2026-12-01',
            'amount' => 500.00,
            'method' => 'gcash',
            'reference_number' => 'GC-1001',
            'or_number' => 'OR-001',
            'idempotency_key' => 'idem-sub-001',
        ], $superAuth);
        assertSame(201, $payPart->status);
        assertSame('partially_paid', $payPart->body['data']['invoice_status']);
        assertSame(499.0, (float) $payPart->body['data']['balance_due']);

        // A retry with the same key replays the original payment instead of failing or double-posting.
        $dup = $call('POST', "/v1/super-admin/subscription-invoices/{$inv2Id}/payments", [
            'payment_date' => '2026-12-01',
            'amount' => 500.00,
            'method' => 'gcash',
            'idempotency_key' => 'idem-sub-001',
        ], $superAuth);
        assertSame(200, $dup->status);
        assertSame(true, $dup->body['meta']['idempotent_replay'] ?? null);
        assertSame($payPart->body['data']['payment']['id'], $dup->body['data']['payment']['id']);
        assertSame(499.0, (float) $dup->body['data']['balance_due']);
        $paidCount = (int) $pdo->query("SELECT COUNT(*) FROM subscription_payments WHERE subscription_invoice_id = {$inv2Id}")->fetchColumn();
        assertSame(1, $paidCount, 'retry double-posted');

        // The same key on a different invoice is a client error.
        $reuse = $call('POST', "/v1/super-admin/subscription-invoices/{$inv1Id}/payments", [
            'payment_date' => '2026-12-01',
            'amount' => 100.00,
            'method' => 'gcash',
            'idempotency_key' => 'idem-sub-001',
        ], $superAuth);
        assertSame(409, $reuse->status);
        assertSame('idempotency_key_conflict', $reuse->body['error']['code']);

        // Full payoff on Shop One activates subscription and updates collected profit logs
        $payFull = $call('POST', "/v1/super-admin/subscription-invoices/{$inv1Id}/payments", [
            'payment_date' => '2026-12-01',
            'amount' => 1999.00,
            'method' => 'bank_transfer',
            'reference_number' => 'BPI-9002',
            'idempotency_key' => 'idem-sub-002',
        ], $superAuth);
        assertSame(201, $payFull->status);
        assertSame('paid', $payFull->body['data']['invoice_status']);

        $bizOneStatus = $pdo->query("SELECT subscription_status FROM businesses WHERE id = {$bizOne}")->fetchColumn();
        assertSame('active', $bizOneStatus);

        $ov2 = $call('GET', '/v1/super-admin/subscription-billing', null, $superAuth);
        assertSame(2499.0, (float) $ov2->body['data']['summary']['collected_revenue']);
        assertSame(499.0, (float) $ov2->body['data']['summary']['total_unpaid_balance']);
        assertSame(1, count($ov2->body['data']['unpaid_customers']));
        assertSame('Shop Two Cooling', $ov2->body['data']['unpaid_customers'][0]['business_name']);
        assertSame('2026-12', $ov2->body['data']['monthly_logs'][0]['month']);
        assertSame(2499.0, (float) $ov2->body['data']['monthly_logs'][0]['collected_profit']);
    },

    'cleanup subscription billing test db' => static function () use ($db): void {
        dropTestDb($db);
    },
];
