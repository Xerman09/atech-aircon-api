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

$password = 'ExpPass2026!';
$hash = PasswordHasher::hash($password);
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};

$bizA = $insert('businesses', ['slug' => 'exp-air', 'name' => 'Exp Air HVAC', 'status' => 'active', 'subscription_plan' => 'pro', 'currency' => 'PHP']);
$bizB = $insert('businesses', ['slug' => 'other-exp', 'name' => 'Other Exp HVAC', 'status' => 'active', 'subscription_plan' => 'pro']);

$insert('users', ['business_id' => $bizA, 'role' => 'business_admin', 'full_name' => 'Admin A', 'email' => 'admin@expair.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizA, 'role' => 'staff', 'full_name' => 'Staff A', 'email' => 'staff@expair.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizB, 'role' => 'business_admin', 'full_name' => 'Admin B', 'email' => 'admin@otherexp.ph', 'password_hash' => $hash]);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = [], array $query = [], array $files = []) use ($app, &$ipSeq): Response {
    $ip = '10.9.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), $query, $raw, $ip, Request::cleanRequestId(null), $files));
};

$login = static function (string $email, string $slug) use ($call, $password): string {
    $res = $call('POST', '/v1/auth/login', ['email' => $email, 'password' => $password, 'business_slug' => $slug]);
    assertSame(200, $res->status);
    return (string) $res->body['data']['token'];
};

$adminAAuth = ['Authorization' => 'Bearer ' . $login('admin@expair.ph', 'exp-air')];
$staffAAuth = ['Authorization' => 'Bearer ' . $login('staff@expair.ph', 'exp-air')];
$adminBAuth = ['Authorization' => 'Bearer ' . $login('admin@otherexp.ph', 'other-exp')];

$tmpFiles = [];
$createdId = 0;

return [
    'creates categorized expenses, computes category summary totals, and logs audit' => static function () use ($call, $staffAAuth, $pdo, $bizA, &$createdId): void {
        $r1 = $call('POST', '/v1/expenses', [
            'expense_date' => '2026-11-28',
            'category' => 'cogs_parts',
            'subcategory' => 'Refrigerant',
            'description' => '2 Tanks R32 Refrigerant',
            'supplier_name' => 'CoolParts Trading PH',
            'amount' => 8400.00,
            'payment_method' => 'bank_transfer',
            'reference_number' => 'SI-4455',
        ], $staffAAuth);
        assertSame(201, $r1->status);
        $createdId = (int) $r1->body['data']['id'];

        $r2 = $call('POST', '/v1/expenses', [
            'expense_date' => '2026-11-30',
            'category' => 'fuel_field_ops',
            'description' => 'Service Van Diesel Refill',
            'supplier_name' => 'Petron BGC',
            'amount' => 2100.50,
            'payment_method' => 'cash',
        ], $staffAAuth);
        assertSame(201, $r2->status);

        $list = $call('GET', '/v1/expenses', null, $staffAAuth);
        assertSame(200, $list->status);
        assertSame(2, $list->body['meta']['total']);
        assertSame(10500.5, $list->body['meta']['summary']['total_expenses']);
        assertSame(8400.0, $list->body['meta']['summary']['cogs_parts_total']);
        assertSame(2100.5, $list->body['meta']['summary']['fuel_field_ops_total']);

        $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'expense.created' AND business_id = {$bizA}")->fetchColumn();
        assertSame(2, $auditCount);
    },

    'validates supplier receipt magic bytes, uploads valid PNG, and serves it cleanly' => static function () use ($call, $staffAAuth, $adminBAuth, &$createdId, &$tmpFiles, $bizA): void {
        // Reject fake text file disguised as PNG
        $badTmp = tempnam(sys_get_temp_dir(), 'bad_rcpt_');
        file_put_contents($badTmp, 'not a real image');
        $tmpFiles[] = $badTmp;
        $badRes = $call('POST', "/v1/expenses/{$createdId}/receipt", null, $staffAAuth, [], [
            'receipt' => ['tmp_name' => $badTmp, 'error' => UPLOAD_ERR_OK, 'name' => 'fake.png'],
        ]);
        assertSame(422, $badRes->status);

        // Upload valid 1x1 PNG
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
        $goodTmp = tempnam(sys_get_temp_dir(), 'ok_rcpt_');
        file_put_contents($goodTmp, $pngBytes);
        $tmpFiles[] = $goodTmp;

        $okRes = $call('POST', "/v1/expenses/{$createdId}/receipt", null, $staffAAuth, [], [
            'receipt' => ['tmp_name' => $goodTmp, 'error' => UPLOAD_ERR_OK, 'name' => 'receipt.png'],
        ]);
        assertSame(200, $okRes->status);
        $receiptPath = (string) $okRes->body['data']['receipt_path'];
        assertSame("/v1/expenses/{$createdId}/receipt", $receiptPath);
        assertSame('image/png', $okRes->body['data']['receipt_mime']);

        // Unauthenticated and cross-tenant requests are rejected; public uploads rejects receipt-* files
        assertSame(401, $call('GET', $receiptPath)->status);
        assertSame(404, $call('GET', $receiptPath, null, $adminBAuth)->status);
        assertSame(404, $call('GET', "/v1/public/uploads/{$bizA}/receipt-1-0000000000000000.png")->status);

        // Authenticated tenant user downloads receipt with private, no-store cache header
        $serve = $call('GET', $receiptPath, null, $staffAAuth);
        assertSame(200, $serve->status);
        assertSame('image/png', $serve->headers['Content-Type'] ?? '');
        assertSame('private, no-store', $serve->headers['Cache-Control'] ?? '');
    },

    'updates expense, blocks cross-tenant access, and enforces admin-only soft delete' => static function () use ($call, $adminAAuth, $staffAAuth, $adminBAuth, &$createdId): void {
        $upd = $call('PATCH', "/v1/expenses/{$createdId}", ['amount' => 8600.00], $staffAAuth);
        assertSame(200, $upd->status);
        assertSame(8600.0, $upd->body['data']['amount']);

        // Cross-tenant blocked
        assertSame(404, $call('GET', "/v1/expenses/{$createdId}", null, $adminBAuth)->status);

        // Staff cannot delete (403); business_admin soft deletes
        assertSame(403, $call('DELETE', "/v1/expenses/{$createdId}", null, $staffAAuth)->status);
        $del = $call('DELETE', "/v1/expenses/{$createdId}", null, $adminAAuth);
        assertSame(200, $del->status);
        assertSame(404, $call('GET', "/v1/expenses/{$createdId}", null, $adminAAuth)->status);
    },

    'cleanup expense test db and temp files' => static function () use ($db, &$tmpFiles, $bizA): void {
        foreach ($tmpFiles as $f) {
            @unlink($f);
        }
        $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . $bizA;
        if (is_dir($uploadDir)) {
            foreach (glob($uploadDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($uploadDir);
        }
        dropTestDb($db);
    },
];
