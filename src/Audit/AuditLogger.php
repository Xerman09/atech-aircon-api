<?php
declare(strict_types=1);

namespace App\Audit;

use PDO;
use Throwable;

/**
 * Append-only, hash-chained audit trail. row_hash = sha256(prev_hash | canonical JSON of the entry),
 * so editing or deleting any row breaks verifyChain(). Never log raw passwords or tokens.
 */
final class AuditLogger
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array{business_id?: ?int, user_id?: ?int, entity_type?: ?string, entity_id?: ?int, old?: ?array, new?: ?array, ip?: ?string, user_agent?: ?string, request_id?: ?string} $ctx
     */
    public function log(string $action, array $ctx = []): void
    {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $prev = $this->pdo->query('SELECT row_hash FROM audit_logs ORDER BY id DESC LIMIT 1 FOR UPDATE')->fetchColumn();
            $prev = $prev === false ? null : (string) $prev;
            $createdAt = (string) $this->pdo->query('SELECT NOW(3)')->fetchColumn();
            $entry = [
                'business_id' => $ctx['business_id'] ?? null,
                'user_id' => $ctx['user_id'] ?? null,
                'action' => $action,
                'entity_type' => $ctx['entity_type'] ?? null,
                'entity_id' => $ctx['entity_id'] ?? null,
                'old_values' => isset($ctx['old']) ? json_encode($ctx['old'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
                'new_values' => isset($ctx['new']) ? json_encode($ctx['new'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
                'ip_address' => $ctx['ip'] ?? null,
                'user_agent' => isset($ctx['user_agent']) ? mb_substr((string) $ctx['user_agent'], 0, 255) : null,
                'request_id' => $ctx['request_id'] ?? null,
                'created_at' => $createdAt,
            ];
            $entry['prev_hash'] = $prev;
            $entry['row_hash'] = self::hash($prev, $entry);
            $cols = array_keys($entry);
            $this->pdo->prepare(sprintf('INSERT INTO audit_logs (%s) VALUES (:%s)', implode(', ', $cols), implode(', :', $cols)))->execute($entry);
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return int|null id of the first broken row, or null when the chain is intact */
    public function verifyChain(): ?int
    {
        $prev = null;
        $rows = $this->pdo->query('SELECT id, business_id, user_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent, request_id, created_at, prev_hash, row_hash FROM audit_logs ORDER BY id');
        foreach ($rows as $row) {
            $entry = $row;
            unset($entry['id'], $entry['prev_hash'], $entry['row_hash']);
            if ($row['prev_hash'] !== $prev || !hash_equals((string) $row['row_hash'], self::hash($prev, $entry))) {
                return (int) $row['id'];
            }
            $prev = (string) $row['row_hash'];
        }
        return null;
    }

    /** @param array<string, mixed> $entry */
    private static function hash(?string $prev, array $entry): string
    {
        $fields = ['business_id', 'user_id', 'action', 'entity_type', 'entity_id', 'old_values', 'new_values', 'ip_address', 'user_agent', 'request_id', 'created_at'];
        $canonical = [];
        foreach ($fields as $f) {
            $v = $entry[$f] ?? null;
            $canonical[$f] = $v === null ? null : (string) $v;
        }
        return hash('sha256', ($prev ?? '') . '|' . json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
