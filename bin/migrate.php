<?php
declare(strict_types=1);

// Usage: php bin/migrate.php [up|down [steps]|status]
require __DIR__ . '/bootstrap.php';

use App\Config\Env;
use App\Database\Connection;
use App\Database\Migrator;

$command = $argv[1] ?? 'status';
$db = (string) Env::get('DB_NAME', 'atech_aircon');
if (preg_match('/^[A-Za-z0-9_]+$/', $db) !== 1) {
    fwrite(STDERR, "Invalid DB_NAME.\n");
    exit(1);
}
Connection::make(null)->exec("CREATE DATABASE IF NOT EXISTS `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$migrator = new Migrator(Connection::make($db), __DIR__ . '/../database/migrations');

$result = match ($command) {
    'up' => $migrator->up(),
    'down' => $migrator->down((int) ($argv[2] ?? 1)),
    'status' => $migrator->applied(),
    default => null,
};
if ($result === null) {
    fwrite(STDERR, "Unknown command '{$command}'. Use up, down [steps] or status.\n");
    exit(1);
}
echo ucfirst($command) . ': ' . ($result === [] ? '(none)' : implode(', ', $result)) . PHP_EOL;
