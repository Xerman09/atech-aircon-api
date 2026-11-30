<?php
declare(strict_types=1);

namespace App\Database;

use App\Config\Env;
use PDO;

/** PDO factory: exceptions on error, native prepared statements, utf8mb4, Asia/Manila (+08:00) session. */
final class Connection
{
    private static ?PDO $pdo = null;

    public static function get(): PDO
    {
        return self::$pdo ??= self::make(Env::get('DB_NAME', 'atech_aircon'));
    }

    public static function make(?string $database): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;charset=utf8mb4%s',
            Env::get('DB_HOST', '127.0.0.1'),
            Env::get('DB_PORT', '3306'),
            $database !== null ? ';dbname=' . $database : ''
        );
        $pdo = new PDO($dsn, Env::get('DB_USER', 'root'), Env::get('DB_PASS', ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec("SET time_zone = '" . self::safeOffset(Env::get('DB_TIMEZONE', '+08:00')) . "'");
        return $pdo;
    }

    private static function safeOffset(?string $offset): string
    {
        return ($offset !== null && preg_match('/^[+-]\d{2}:\d{2}$/', $offset) === 1) ? $offset : '+08:00';
    }
}
