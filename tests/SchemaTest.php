<?php
declare(strict_types=1);

// Integration tests for migration 001 against a throwaway database (DB_TEST_NAME, default atech_aircon_test).
use App\Config\Env;
use App\Database\Connection;
use App\Database\Migrator;

$testDb = (string) Env::get('DB_TEST_NAME', 'atech_aircon_test');
if (preg_match('/_test$/', $testDb) !== 1) {
    throw new RuntimeException('DB_TEST_NAME must end in _test; refusing to touch a non-test database.');
}
$server = Connection::make(null);
$server->exec("DROP DATABASE IF EXISTS `{$testDb}`");
$server->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo = Connection::make($testDb);
$migrator = new Migrator($pdo, __DIR__ . '/../database/migrations');

$allTables = ['businesses', 'users', 'user_tokens', 'inquiries', 'customers', 'customer_units', 'service_logs', 'invoices', 'invoice_items', 'payments', 'expenses', 'audit_logs'];
$primaryTables = array_values(array_diff($allTables, ['user_tokens', 'audit_logs']));
$tenantTables = array_values(array_diff($allTables, ['businesses', 'users', 'user_tokens', 'audit_logs']));
$auditColumns = ['created_by', 'created_at', 'updated_by', 'updated_at', 'is_deleted', 'deleted_at', 'deleted_by'];

$tables = static function () use ($pdo): array {
    return $pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
};
$columns = static function (string $table) use ($pdo): array {
    $stmt = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
    $stmt->execute(['t' => $table]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
};
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $sql = sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols));
    $pdo->prepare($sql)->execute($row);
    return (int) $pdo->lastInsertId();
};
$business = static fn (string $slug): int => $insert('businesses', ['slug' => $slug, 'name' => ucfirst($slug) . ' Aircon']);

return [
    'splits 001_up.sql into individual statements' => function (): void {
        $sql = (string) file_get_contents(__DIR__ . '/../database/migrations/001_up.sql');
        $statements = Migrator::splitStatements($sql);
        assertSame(15, count($statements), 'statement count (2 SET + 12 CREATE + 1 ALTER)');
        assertTrue(!str_contains(implode('', $statements), '-- 001_up.sql'), 'comments stripped');
    },
    'applies migration 001 and records it' => function () use ($migrator): void {
        assertSame(['001'], $migrator->up());
        assertSame(['001'], $migrator->applied());
        assertSame([], $migrator->up(), 'second run is a no-op');
    },
    'creates all 12 core tables' => function () use ($tables, $allTables): void {
        $missing = array_diff($allTables, $tables());
        assertSame([], array_values($missing), 'missing tables');
    },
    'primary tables carry soft-delete and audit columns' => function () use ($primaryTables, $auditColumns, $columns): void {
        foreach ($primaryTables as $table) {
            $missing = array_values(array_diff($auditColumns, $columns($table)));
            assertSame([], $missing, "{$table} missing audit columns");
        }
    },
    'tenant tables are scoped by business_id with leading composite indexes' => function () use ($tenantTables, $columns, $pdo): void {
        $stmt = $pdo->prepare("SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND SEQ_IN_INDEX = 1 AND COLUMN_NAME = 'business_id' AND INDEX_NAME <> 'PRIMARY'");
        foreach ($tenantTables as $table) {
            assertTrue(in_array('business_id', $columns($table), true), "{$table} has no business_id");
            $stmt->execute(['t' => $table]);
            assertTrue((int) $stmt->fetchColumn() >= 2, "{$table} needs tenant key + business_id-led index");
        }
    },
    'session timezone is Asia/Manila (+08:00)' => function () use ($pdo): void {
        assertSame('+08:00', $pdo->query('SELECT @@session.time_zone')->fetchColumn());
        $dbNow = new DateTimeImmutable((string) $pdo->query('SELECT NOW()')->fetchColumn(), new DateTimeZone('Asia/Manila'));
        assertTrue(abs($dbNow->getTimestamp() - time()) < 120, 'DB NOW() matches Manila wall clock');
    },
    'blocks cross-tenant references via composite foreign keys' => function () use ($business, $insert): void {
        $a = $business('tenant-a');
        $b = $business('tenant-b');
        $customerA = $insert('customers', ['business_id' => $a, 'full_name' => 'Juan Dela Cruz']);
        $insert('customer_units', ['business_id' => $a, 'customer_id' => $customerA, 'brand' => 'Carrier']);
        assertDbRejects(fn () => $insert('customer_units', ['business_id' => $b, 'customer_id' => $customerA, 'brand' => 'Daikin']), 'unit in tenant B pointing at tenant A customer was accepted');
    },
    'enforces payment idempotency per tenant' => function () use ($pdo, $insert): void {
        $biz = (int) $pdo->query("SELECT id FROM businesses WHERE slug = 'tenant-a'")->fetchColumn();
        $customer = (int) $pdo->query("SELECT id FROM customers WHERE business_id = {$biz} LIMIT 1")->fetchColumn();
        $invoice = $insert('invoices', ['business_id' => $biz, 'customer_id' => $customer, 'invoice_number' => 'INV-0001', 'issue_date' => '2026-11-30', 'total_amount' => '1250.00', 'balance_due' => '1250.00']);
        $payment = ['business_id' => $biz, 'invoice_id' => $invoice, 'customer_id' => $customer, 'payment_date' => '2026-11-30', 'amount' => '500.00', 'method' => 'gcash', 'idempotency_key' => 'key-123'];
        $insert('payments', $payment);
        assertDbRejects(fn () => $insert('payments', $payment), 'duplicate idempotency key was accepted');
        assertDbRejects(fn () => $insert('payments', ['idempotency_key' => 'key-neg', 'amount' => '-5.00'] + $payment), 'negative payment accepted');
    },
    'user email is unique among active users per tenant and reusable after soft delete' => function () use ($pdo, $insert): void {
        $biz = (int) $pdo->query("SELECT id FROM businesses WHERE slug = 'tenant-a'")->fetchColumn();
        $user = ['business_id' => $biz, 'role' => 'staff', 'full_name' => 'Tech One', 'email' => 'tech@example.com', 'password_hash' => 'x'];
        $id = $insert('users', $user);
        assertDbRejects(fn () => $insert('users', $user), 'duplicate active email accepted');
        $pdo->prepare('UPDATE users SET is_deleted = 1, deleted_at = NOW() WHERE id = :id AND business_id = :b')->execute(['id' => $id, 'b' => $biz]);
        $insert('users', $user);
    },
    'super_admin must not belong to a tenant; other roles must' => function () use ($pdo, $insert): void {
        $biz = (int) $pdo->query("SELECT id FROM businesses WHERE slug = 'tenant-a'")->fetchColumn();
        $insert('users', ['business_id' => null, 'role' => 'super_admin', 'full_name' => 'Root', 'email' => 'root@example.com', 'password_hash' => 'x']);
        assertDbRejects(fn () => $insert('users', ['business_id' => $biz, 'role' => 'super_admin', 'full_name' => 'X', 'email' => 'x@example.com', 'password_hash' => 'x']), 'tenant-bound super_admin accepted');
        assertDbRejects(fn () => $insert('users', ['business_id' => null, 'role' => 'staff', 'full_name' => 'Y', 'email' => 'y@example.com', 'password_hash' => 'x']), 'tenantless staff accepted');
    },
    'web inquiries require RA 10173 consent' => function () use ($pdo, $insert): void {
        $biz = (int) $pdo->query("SELECT id FROM businesses WHERE slug = 'tenant-a'")->fetchColumn();
        assertDbRejects(fn () => $insert('inquiries', ['business_id' => $biz, 'full_name' => 'Maria', 'phone' => '09170000000']), 'web inquiry without consent accepted');
        $insert('inquiries', ['business_id' => $biz, 'full_name' => 'Maria', 'phone' => '09170000000', 'consent_given' => 1, 'consent_version' => '2026-11', 'consent_at' => '2026-11-30 10:00:00']);
    },
    'rejects invalid business slugs' => function () use ($business): void {
        assertDbRejects(fn () => $business('Bad Slug!'), 'invalid slug accepted');
    },
    'rolls back cleanly and re-applies' => function () use ($migrator, $tables, $allTables, $server, $testDb): void {
        assertSame(['001'], $migrator->down());
        assertSame([], array_values(array_intersect($allTables, $tables())), 'tables left after down');
        assertSame(['001'], $migrator->up());
        assertSame([], array_values(array_diff($allTables, $tables())), 'tables missing after re-up');
        $server->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    },
];
