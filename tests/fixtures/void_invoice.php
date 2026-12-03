<?php
declare(strict_types=1);

// Test helper (run as a separate process): sends PATCH /v1/invoices/{id}/status {status: void} through the App
// against a test database and prints "<http status> <json body>".
// Usage: php void_invoice.php <db_name> <invoice_id> <bearer_token>
require __DIR__ . '/../../bin/bootstrap.php';

[$script, $dbName, $invoiceId, $token] = $argv + [null, null, null, null];
if (preg_match('/^[A-Za-z0-9_]+_test$/', (string) $dbName) !== 1) {
    fwrite(STDERR, "refusing to run against a non-test database\n");
    exit(1);
}

$pdo = App\Database\Connection::make((string) $dbName);
$app = new App\App(static fn () => $pdo, dirname(__DIR__, 2));
$res = $app->handle(new App\Http\Request(
    'PATCH',
    '/v1/invoices/' . (int) $invoiceId . '/status',
    ['authorization' => 'Bearer ' . $token, 'content-type' => 'application/json'],
    [],
    (string) json_encode(['status' => 'void']),
    '10.9.9.9',
    App\Http\Request::cleanRequestId(null),
));
echo $res->status . ' ' . json_encode($res->body) . PHP_EOL;
