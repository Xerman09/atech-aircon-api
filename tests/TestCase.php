<?php
declare(strict_types=1);

use App\Config\Env;
use App\Database\Connection;
use App\Database\Migrator;

final class AssertionFailed extends RuntimeException
{
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new AssertionFailed($message);
    }
}

function assertSame(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new AssertionFailed(trim($message . ' expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)));
    }
}

/** Asserts that $fn throws a PDOException (constraint violation). */
function assertDbRejects(callable $fn, string $message): void
{
    try {
        $fn();
    } catch (PDOException) {
        return;
    }
    throw new AssertionFailed($message);
}

/** Asserts that $fn throws an exception of $class. */
function assertThrows(string $class, callable $fn, string $message): Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        throw new AssertionFailed($message . ' (threw ' . $e::class . ': ' . $e->getMessage() . ')');
    }
    throw new AssertionFailed($message);
}

/**
 * Drops and recreates the throwaway test database (name must end in _test).
 * @return array{server: PDO, pdo: PDO, migrator: Migrator, name: string}
 */
function freshTestDb(): array
{
    $name = (string) Env::get('DB_TEST_NAME', 'atech_aircon_test');
    if (preg_match('/^[A-Za-z0-9_]+_test$/', $name) !== 1) {
        throw new RuntimeException('DB_TEST_NAME must end in _test; refusing to touch a non-test database.');
    }
    $server = Connection::make(null);
    $server->exec("DROP DATABASE IF EXISTS `{$name}`");
    $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = Connection::make($name);
    return ['server' => $server, 'pdo' => $pdo, 'migrator' => new Migrator($pdo, __DIR__ . '/../database/migrations'), 'name' => $name];
}

function dropTestDb(array $db): void
{
    $db['server']->exec("DROP DATABASE IF EXISTS `{$db['name']}`");
}
