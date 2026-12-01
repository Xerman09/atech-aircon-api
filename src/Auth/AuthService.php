<?php
declare(strict_types=1);

namespace App\Auth;

use App\Audit\AuditLogger;
use App\Http\HttpException;
use App\Http\Request;
use PDO;

/**
 * Login with per-account lockout. Tenant users sign in with their business slug; super admins sign in without one.
 * Every failure returns the same generic 401 so the response never reveals whether an account exists.
 */
final class AuthService
{
    public const MAX_FAILED_ATTEMPTS = 5;
    public const LOCKOUT_MINUTES = 15;
    public const SESSION_TTL_HOURS = 12;
    public const REMEMBER_TTL_HOURS = 720;

    public function __construct(
        private readonly PDO $pdo,
        private readonly TokenService $tokens,
        private readonly AuditLogger $audit,
    ) {
    }

    /** @return array{token: string, expires_at: string, remember_me: bool, user: array<string, mixed>} */
    public function login(string $email, string $password, ?string $slug, Request $request, bool $rememberMe = false): array
    {
        $user = $this->findUser($email, $slug);
        $ctx = ['ip' => $request->ip, 'user_agent' => $request->userAgent(), 'request_id' => $request->requestId];

        if ($user === null) {
            // Burn comparable time so missing accounts are not distinguishable by latency.
            PasswordHasher::verify($password, self::dummyHash());
            $this->audit->log('auth.login.failed', $ctx + ['new' => ['reason' => 'unknown_account', 'slug' => $slug]]);
            throw HttpException::unauthorized('Invalid email, password or business.');
        }

        $ctx += ['business_id' => $user['business_id'] === null ? null : (int) $user['business_id'], 'user_id' => (int) $user['id'], 'entity_type' => 'user', 'entity_id' => (int) $user['id']];

        if ((int) $user['is_locked'] === 1) {
            $this->audit->log('auth.login.blocked', $ctx + ['new' => ['reason' => 'locked']]);
            throw HttpException::unauthorized('Invalid email, password or business.');
        }

        if (!PasswordHasher::verify($password, (string) $user['password_hash'])) {
            $this->registerFailure((int) $user['id']);
            $this->audit->log('auth.login.failed', $ctx + ['new' => ['reason' => 'bad_password']]);
            throw HttpException::unauthorized('Invalid email, password or business.');
        }

        if ((int) $user['is_active'] !== 1 || ($user['business_id'] !== null && !in_array($user['business_status'], ['pending', 'active'], true))) {
            $this->audit->log('auth.login.blocked', $ctx + ['new' => ['reason' => 'inactive', 'business_status' => $user['business_status']]]);
            throw HttpException::forbidden('This account is not active. Contact your administrator.');
        }

        $rehash = PasswordHasher::needsRehash((string) $user['password_hash']) ? PasswordHasher::hash($password) : null;
        $this->pdo->prepare('UPDATE users SET failed_login_count = 0, locked_until = NULL, last_login_at = NOW(), password_hash = COALESCE(:h, password_hash) WHERE id = :id')
            ->execute(['id' => $user['id'], 'h' => $rehash]);

        $ttlHours = $rememberMe ? self::REMEMBER_TTL_HOURS : self::SESSION_TTL_HOURS;
        $tokenName = $rememberMe ? 'web-remembered' : 'web';
        $issued = $this->tokens->issue((int) $user['id'], $ctx['business_id'], $request->ip, $request->userAgent(), $tokenName, $ttlHours);
        $this->audit->log('auth.login.success', $ctx + ['new' => ['token_id' => $issued['token_id'], 'remember_me' => $rememberMe]]);

        return ['token' => $issued['token'], 'expires_at' => $issued['expires_at'], 'remember_me' => $rememberMe, 'user' => $this->profile((int) $user['id'])];
    }

    /** Public, trimmed user profile (never includes hashes, MFA secrets or lockout counters). */
    public function profile(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.business_id, u.role, u.full_name, u.email, u.phone, u.timezone, u.mfa_enabled, u.last_login_at,
                    b.slug AS business_slug, b.name AS business_name, b.status AS business_status, b.timezone AS business_timezone, b.currency AS business_currency
             FROM users u LEFT JOIN businesses b ON b.id = u.business_id
             WHERE u.id = :id AND u.is_deleted = 0'
        );
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('User not found.');
        }
        return [
            'id' => (int) $row['id'],
            'role' => $row['role'],
            'full_name' => $row['full_name'],
            'email' => $row['email'],
            'phone' => $row['phone'],
            'timezone' => $row['timezone'] ?? $row['business_timezone'] ?? 'Asia/Manila',
            'mfa_enabled' => (int) $row['mfa_enabled'] === 1,
            'last_login_at' => \App\Support\Time::iso($row['last_login_at']),
            'business' => $row['business_id'] === null ? null : [
                'id' => (int) $row['business_id'],
                'slug' => $row['business_slug'],
                'name' => $row['business_name'],
                'status' => $row['business_status'],
                'timezone' => $row['business_timezone'],
                'currency' => $row['business_currency'],
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    private function findUser(string $email, ?string $slug): ?array
    {
        $select = 'SELECT u.id, u.business_id, u.password_hash, u.is_active, b.status AS business_status,
                          (u.locked_until IS NOT NULL AND u.locked_until > NOW()) AS is_locked
                   FROM users u LEFT JOIN businesses b ON b.id = u.business_id AND b.is_deleted = 0 ';
        if ($slug === null) {
            $stmt = $this->pdo->prepare($select . "WHERE u.email = :e AND u.business_id IS NULL AND u.role = 'super_admin' AND u.is_deleted = 0 LIMIT 1");
            $stmt->execute(['e' => $email]);
        } else {
            $stmt = $this->pdo->prepare($select . 'WHERE u.email = :e AND b.slug = :s AND u.is_deleted = 0 LIMIT 1');
            $stmt->execute(['e' => $email, 's' => $slug]);
        }
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    private function registerFailure(int $userId): void
    {
        $this->pdo->prepare(
            'UPDATE users SET locked_until = IF(failed_login_count + 1 >= :max, NOW() + INTERVAL :mins MINUTE, locked_until),
                    failed_login_count = failed_login_count + 1
             WHERE id = :id'
        )->execute(['id' => $userId, 'max' => self::MAX_FAILED_ATTEMPTS, 'mins' => self::LOCKOUT_MINUTES]);
    }

    private static function dummyHash(): string
    {
        static $hash = null;
        return $hash ??= PasswordHasher::hash('timing-equalizer-' . bin2hex(random_bytes(8)));
    }
}
