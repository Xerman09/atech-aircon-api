<?php
declare(strict_types=1);

namespace App\Auth;

use PDO;

/**
 * Opaque bearer tokens: 64 hex chars (256 bits) handed to the client once; only SHA-256(token) is stored.
 */
final class TokenService
{
    public function __construct(private readonly PDO $pdo, private readonly int $ttlHours = 720)
    {
    }

    /** @return array{token: string, token_id: int, expires_at: string} */
    public function issue(int $userId, ?int $businessId, ?string $ip, ?string $userAgent, string $name = 'web', ?int $ttlHours = null): array
    {
        $effectiveTtl = max(1, $ttlHours ?? $this->ttlHours);
        $raw = bin2hex(random_bytes(32));
        $stmt = $this->pdo->prepare(
            'INSERT INTO user_tokens (user_id, business_id, token_hash, name, ip_address, user_agent, expires_at)
             VALUES (:u, :b, :h, :n, :ip, :ua, NOW() + INTERVAL :ttl HOUR)'
        );
        $stmt->execute(['u' => $userId, 'b' => $businessId, 'h' => hash('sha256', $raw), 'n' => $name, 'ip' => $ip, 'ua' => $userAgent, 'ttl' => $effectiveTtl]);
        $id = (int) $this->pdo->lastInsertId();
        $expires = $this->pdo->prepare('SELECT expires_at FROM user_tokens WHERE id = :id');
        $expires->execute(['id' => $id]);
        return ['token' => $raw, 'token_id' => $id, 'expires_at' => (string) $expires->fetchColumn()];
    }

    /**
     * Resolves a raw token to an active principal. Rejects revoked/expired tokens, deleted/inactive users,
     * and users whose business is not pending/active.
     */
    public function resolve(string $raw): ?AuthContext
    {
        $stmt = $this->pdo->prepare(
            "SELECT t.id AS token_id, t.last_used_at, u.id AS user_id, u.business_id, u.role, u.email, u.full_name
             FROM user_tokens t
             JOIN users u ON u.id = t.user_id AND u.is_deleted = 0 AND u.is_active = 1
             LEFT JOIN businesses b ON b.id = u.business_id
             WHERE t.token_hash = :h AND t.revoked_at IS NULL AND t.expires_at > NOW()
               AND (u.business_id IS NULL OR (b.is_deleted = 0 AND b.status IN ('pending', 'active')))
             LIMIT 1"
        );
        $stmt->execute(['h' => hash('sha256', $raw)]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        // Touch last_used_at at most every 5 minutes to avoid a write on every request.
        $this->pdo->prepare('UPDATE user_tokens SET last_used_at = NOW() WHERE id = :id AND (last_used_at IS NULL OR last_used_at < NOW() - INTERVAL 5 MINUTE)')
            ->execute(['id' => $row['token_id']]);
        return new AuthContext(
            (int) $row['user_id'],
            $row['business_id'] === null ? null : (int) $row['business_id'],
            (string) $row['role'],
            (int) $row['token_id'],
            (string) $row['email'],
            (string) $row['full_name'],
        );
    }

    public function revoke(int $tokenId, ?int $revokedBy): void
    {
        $this->pdo->prepare('UPDATE user_tokens SET revoked_at = NOW(), revoked_by = :by WHERE id = :id AND revoked_at IS NULL')
            ->execute(['id' => $tokenId, 'by' => $revokedBy]);
    }

    /** Revokes every active token for a user (logout everywhere / offboarding). Returns the number revoked. */
    public function revokeAllForUser(int $userId, ?int $revokedBy): int
    {
        $stmt = $this->pdo->prepare('UPDATE user_tokens SET revoked_at = NOW(), revoked_by = :by WHERE user_id = :u AND revoked_at IS NULL');
        $stmt->execute(['u' => $userId, 'by' => $revokedBy]);
        return $stmt->rowCount();
    }
}
