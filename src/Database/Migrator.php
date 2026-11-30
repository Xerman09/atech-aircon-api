<?php
declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;

/** Applies NNN_up.sql / NNN_down.sql pairs and records them in schema_migrations. */
final class Migrator
{
    public function __construct(private readonly PDO $pdo, private readonly string $dir)
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(10) NOT NULL, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (version)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    /** @return list<string> versions found on disk, ascending */
    public function available(): array
    {
        $versions = [];
        foreach (glob($this->dir . '/*_up.sql') ?: [] as $file) {
            $version = explode('_', basename($file))[0];
            if (!is_file($this->dir . "/{$version}_down.sql")) {
                throw new RuntimeException("Migration {$version} has no matching down script.");
            }
            $versions[] = $version;
        }
        sort($versions, SORT_STRING);
        return $versions;
    }

    /** @return list<string> */
    public function applied(): array
    {
        return $this->pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<string> versions applied by this call */
    public function up(): array
    {
        $done = [];
        foreach (array_diff($this->available(), $this->applied()) as $version) {
            $this->runFile($this->dir . "/{$version}_up.sql");
            $this->pdo->prepare('INSERT INTO schema_migrations (version) VALUES (:v)')->execute(['v' => $version]);
            $done[] = $version;
        }
        return $done;
    }

    /** Rolls back the most recent $steps migrations. @return list<string> */
    public function down(int $steps = 1): array
    {
        $done = [];
        foreach (array_slice(array_reverse($this->applied()), 0, max(1, $steps)) as $version) {
            $this->runFile($this->dir . "/{$version}_down.sql");
            $this->pdo->prepare('DELETE FROM schema_migrations WHERE version = :v')->execute(['v' => $version]);
            $done[] = $version;
        }
        return $done;
    }

    private function runFile(string $file): void
    {
        foreach (self::splitStatements((string) file_get_contents($file)) as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /** @return list<string> */
    public static function splitStatements(string $sql): array
    {
        $lines = array_filter(preg_split('/\R/', $sql) ?: [], static fn (string $l): bool => !str_starts_with(ltrim($l), '--'));
        $parts = array_map('trim', explode(";\n", str_replace("\r", '', implode("\n", $lines) . "\n")));
        return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    }
}
