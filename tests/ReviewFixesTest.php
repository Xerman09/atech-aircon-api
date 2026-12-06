<?php
declare(strict_types=1);

// Regression tests for the 2026-12-03 code review findings:
//  1. Invoice void/issue lock the invoice row so a concurrent payment cannot be wiped by a void.
//  2. Plan module entitlements (plan_definitions.modules_json) are enforced on tenant API routes.
// (Subscription payment idempotent replay is covered in SubscriptionBillingTest.)
use App\App;
use App\Auth\PasswordHasher;
use App\Database\Connection;
use App\Http\Request;
use App\Http\Response;

$db = freshTestDb();
$pdo = $db['pdo'];
$db['migrator']->up();
$app = new App(static fn () => $pdo, dirname(__DIR__));

$password = 'Review2026pass';
$hash = PasswordHasher::hash($password);
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};

$bizPro = $insert('businesses', ['slug' => 'pro-shop', 'name' => 'Pro Shop', 'status' => 'active', 'subscription_plan' => 'pro']);
$bizFree = $insert('businesses', ['slug' => 'free-shop', 'name' => 'Free Shop', 'status' => 'active', 'subscription_plan' => 'free']);
$insert('users', ['business_id' => $bizPro, 'role' => 'business_admin', 'full_name' => 'Pro Admin', 'email' => 'admin@pro.test', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizFree, 'role' => 'business_admin', 'full_name' => 'Free Admin', 'email' => 'admin@free.test', 'password_hash' => $hash]);
$insert('users', ['business_id' => null, 'role' => 'super_admin', 'full_name' => 'Root', 'email' => 'root@atech.test', 'password_hash' => $hash]);
$custPro = $insert('customers', ['business_id' => $bizPro, 'customer_code' => 'CUST-0001', 'full_name' => 'Lock Test Customer']);
$custFree = $insert('customers', ['business_id' => $bizFree, 'customer_code' => 'CUST-0001', 'full_name' => 'Free Customer']);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = []) use ($app, &$ipSeq): Response {
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), [], $raw, '10.9.1.' . (++$ipSeq % 250 + 1), Request::cleanRequestId(null)));
};
$login = static function (string $email, ?string $slug) use ($call, $password): array {
    $res = $call('POST', '/v1/auth/login', array_filter(['email' => $email, 'password' => $password, 'business_slug' => $slug]));
    assertSame(200, $res->status, "login {$email}");
    return ['Authorization' => 'Bearer ' . $res->body['data']['token']];
};
$proAuth = $login('admin@pro.test', 'pro-shop');
$freeAuth = $login('admin@free.test', 'free-shop');
$superAuth = $login('root@atech.test', null);

$newInvoice = static function () use ($call, $proAuth, $custPro): int {
    $res = $call('POST', '/v1/invoices', [
        'customer_id' => $custPro,
        'document_type' => 'invoice',
        'status' => 'issued',
        'issue_date' => '2026-12-01',
        'items' => [['item_type' => 'service', 'description' => 'Cleaning', 'quantity' => 1, 'unit_price' => 1500]],
    ], $proAuth);
    assertSame(201, $res->status, 'invoice create');
    return (int) $res->body['data']['id'];
};

return [
    'a void racing an in-flight payment does not wipe the payment' => function () use ($proAuth, $newInvoice, $pdo, $db, $bizPro): void {
        $invoiceId = $newInvoice();
        // This connection plays the in-flight payment: it holds the invoice row lock (as PaymentController::store does).
        $payer = Connection::make($db['name']);
        $payer->beginTransaction();
        $payer->prepare('SELECT id FROM invoices WHERE business_id = :b AND id = :id FOR UPDATE')->execute(['b' => $bizPro, 'id' => $invoiceId]);

        // The void runs in a child process and must block on that lock.
        $token = substr($proAuth['Authorization'], 7);
        $proc = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/void_invoice.php', $db['name'], (string) $invoiceId, $token],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        assertTrue(is_resource($proc), 'could not start void process');
        $waiting = false;
        for ($i = 0; $i < 400 && !$waiting; $i++) {
            usleep(25_000);
            // MariaDB 10.4 does not list a lock-waiting trx in INNODB_TRX; PROCESSLIST shows the blocked statement.
            // Only the statements that wait on the payer's row lock match: the fixed SELECT ... FOR UPDATE, or the
            // old code's void UPDATE (its earlier plain read never blocks).
            $waiting = (int) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.PROCESSLIST
                 WHERE ID <> CONNECTION_ID() AND INFO LIKE '%invoices%'
                   AND (INFO LIKE '%FOR UPDATE%' OR INFO LIKE '%SET status = ''void''%')"
            )->fetchColumn() > 0;
        }
        // Commit the payment while the void is blocked. Old code had already read amount_paid = 0 before blocking
        // (it only waited at its UPDATE), so it went on to void the paid invoice.
        $payer->prepare("UPDATE invoices SET amount_paid = 500.00, balance_due = 1000.00, status = 'partially_paid' WHERE business_id = :b AND id = :id")
            ->execute(['b' => $bizPro, 'id' => $invoiceId]);
        $payer->commit();
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = (string) stream_get_contents($pipes[2]);
        proc_close($proc);
        assertTrue($waiting, 'void never blocked on the payment lock; output: ' . $out . $err);

        assertSame('422', substr($out, 0, 3), 'void went through after a payment committed: ' . $out . $err);
        $row = $pdo->query("SELECT status, amount_paid, balance_due FROM invoices WHERE id = {$invoiceId}")->fetch();
        assertSame('partially_paid', $row['status']);
        assertSame('500.00', (string) $row['amount_paid']);
        assertSame('1000.00', (string) $row['balance_due']);
        assertTrue(!$pdo->inTransaction(), 'void left a transaction open');
    },
    'voiding twice is rejected and unpaid invoices still void normally' => function () use ($call, $proAuth, $newInvoice): void {
        $invoiceId = $newInvoice();
        $first = $call('PATCH', "/v1/invoices/{$invoiceId}/status", ['status' => 'void', 'reason' => 'Duplicate'], $proAuth);
        assertSame(200, $first->status);
        assertSame('void', $first->body['data']['status']);
        assertSame(0.0, $first->body['data']['balance_due']);
        assertSame(422, $call('PATCH', "/v1/invoices/{$invoiceId}/status", ['status' => 'void'], $proAuth)->status);
    },
    'free plan is blocked from paid modules with 403 module_not_in_plan' => function () use ($call, $freeAuth, $custFree): void {
        $cases = [
            ['GET', '/v1/invoices', null, 'invoicing'],
            ['POST', '/v1/invoices', ['customer_id' => $custFree, 'issue_date' => '2026-12-01', 'items' => []], 'invoicing'],
            ['GET', '/v1/payments', null, 'ar_payments'],
            ['GET', '/v1/expenses', null, 'expense_tracker'],
            ['GET', '/v1/service-logs', null, 'service_history'],
            ['GET', '/v1/reports/ar-aging', null, 'financial_reports'],
            ['GET', '/v1/reports/financials', null, 'financial_reports'],
        ];
        foreach ($cases as [$method, $path, $body, $module]) {
            $res = $call($method, $path, $body, $freeAuth);
            assertSame(403, $res->status, "{$method} {$path}");
            assertSame('module_not_in_plan', $res->body['error']['code'], "{$method} {$path}");
            assertSame($module, $res->body['error']['details']['module'], "{$method} {$path}");
        }
    },
    'free plan keeps the modules it includes' => function () use ($call, $freeAuth): void {
        foreach (['/v1/customers', '/v1/inquiries', '/v1/dashboard', '/v1/business'] as $path) {
            assertSame(200, $call('GET', $path, null, $freeAuth)->status, $path);
        }
    },
    'free plan cannot change brand colours but can edit contact details' => function () use ($call, $freeAuth): void {
        $colors = $call('PATCH', '/v1/business/storefront', ['primary_color' => '#112233'], $freeAuth);
        assertSame(403, $colors->status);
        assertSame('brand_customizer', $colors->body['error']['details']['module']);
        $contact = $call('PATCH', '/v1/business/storefront', ['phone' => '0917 555 0101'], $freeAuth);
        assertSame(200, $contact->status);
    },
    'GET /v1/business exposes the plan modules for the app navigation' => function () use ($call, $freeAuth, $proAuth): void {
        $free = $call('GET', '/v1/business', null, $freeAuth)->body['data']['modules'];
        assertSame(false, $free['invoicing']);
        assertSame(true, $free['customer_crm']);
        $pro = $call('GET', '/v1/business', null, $proAuth)->body['data']['modules'];
        assertSame(true, $pro['invoicing']);
    },
    'enabling a module on the plan takes effect immediately' => function () use ($call, $freeAuth, $superAuth): void {
        $res = $call('PATCH', '/v1/super-admin/plans/free', ['modules' => ['invoicing' => true]], $superAuth);
        assertSame(200, $res->status);
        assertSame(200, $call('GET', '/v1/invoices', null, $freeAuth)->status);
        $call('PATCH', '/v1/super-admin/plans/free', ['modules' => ['invoicing' => false]], $superAuth);
        assertSame(403, $call('GET', '/v1/invoices', null, $freeAuth)->status);
    },
    'super admins acting on a tenant are not restricted by its plan' => function () use ($call, $superAuth, $bizFree): void {
        assertSame(200, $call('GET', '/v1/invoices', null, $superAuth + ['X-Business-Id' => (string) $bizFree])->status);
    },
    'a plan with no definition row does not lock the tenant out' => function () use ($call, $freeAuth, $pdo): void {
        $pdo->exec("UPDATE plan_definitions SET is_active = 0 WHERE plan_key = 'free'");
        try {
            assertSame(200, $call('GET', '/v1/invoices', null, $freeAuth)->status);
        } finally {
            $pdo->exec("UPDATE plan_definitions SET is_active = 1 WHERE plan_key = 'free'");
        }
    },
    'cleanup test database' => function () use ($db): void {
        dropTestDb($db);
    },
];
