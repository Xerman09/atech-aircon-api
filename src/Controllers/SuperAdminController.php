<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Audit\AuditLogger;
use App\Auth\Guard;
use App\Config\Env;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Support\Input;
use App\Support\Time;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Platform administration endpoints restricted to `super_admin` via route middleware.
 * Manages registered businesses, account approval/suspension, subscription statuses, and platform metrics.
 */
final class SuperAdminController
{
    public const MAX_PER_PAGE = 50;
    private const STATUSES = ['pending', 'active', 'suspended', 'closed'];
    private const PLANS = ['free', 'starter', 'pro', 'enterprise'];
    private const SUBSCRIPTION_STATUSES = ['trialing', 'active', 'past_due', 'cancelled', 'expired'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
        private readonly string $storageDir = '',
        private readonly string $version = '',
    ) {
    }

    /** GET /v1/super-admin/metrics */
    public function metrics(Request $request): Response
    {
        Guard::auth($request);

        $biz = $this->pdo->query(
            "SELECT
                COUNT(*) AS total,
                SUM(status = 'pending') AS pending,
                SUM(status = 'active') AS active,
                SUM(status = 'suspended') AS suspended,
                SUM(status = 'closed') AS closed,
                SUM(subscription_status = 'trialing') AS sub_trialing,
                SUM(subscription_status = 'active') AS sub_active,
                SUM(subscription_status = 'past_due') AS sub_past_due,
                SUM(subscription_status = 'cancelled') AS sub_cancelled,
                SUM(subscription_status = 'expired') AS sub_expired,
                SUM(subscription_plan = 'free') AS plan_free,
                SUM(subscription_plan = 'starter') AS plan_starter,
                SUM(subscription_plan = 'pro') AS plan_pro,
                SUM(subscription_plan = 'enterprise') AS plan_enterprise,
                SUM(created_at >= NOW() - INTERVAL 30 DAY) AS recent_30d
             FROM businesses
             WHERE is_deleted = 0"
        )->fetch() ?: [];

        $users = $this->pdo->query(
            "SELECT
                COUNT(*) AS total,
                SUM(role = 'business_admin') AS business_admins,
                SUM(role = 'staff') AS staff
             FROM users
             WHERE is_deleted = 0 AND role <> 'super_admin'"
        )->fetch() ?: [];

        return Response::ok([
            'businesses' => [
                'total' => (int) ($biz['total'] ?? 0),
                'pending' => (int) ($biz['pending'] ?? 0),
                'active' => (int) ($biz['active'] ?? 0),
                'suspended' => (int) ($biz['suspended'] ?? 0),
                'closed' => (int) ($biz['closed'] ?? 0),
            ],
            'subscriptions' => [
                'trialing' => (int) ($biz['sub_trialing'] ?? 0),
                'active' => (int) ($biz['sub_active'] ?? 0),
                'past_due' => (int) ($biz['sub_past_due'] ?? 0),
                'cancelled' => (int) ($biz['sub_cancelled'] ?? 0),
                'expired' => (int) ($biz['sub_expired'] ?? 0),
            ],
            'plans' => [
                'free' => (int) ($biz['plan_free'] ?? 0),
                'starter' => (int) ($biz['plan_starter'] ?? 0),
                'pro' => (int) ($biz['plan_pro'] ?? 0),
                'enterprise' => (int) ($biz['plan_enterprise'] ?? 0),
            ],
            'users' => [
                'total' => (int) ($users['total'] ?? 0),
                'business_admins' => (int) ($users['business_admins'] ?? 0),
                'staff' => (int) ($users['staff'] ?? 0),
            ],
            'recent_registrations_30d' => (int) ($biz['recent_30d'] ?? 0),
        ]);
    }

    /** GET /v1/super-admin/businesses?q=&status=&plan=&subscription_status=&page=1&per_page=20 */
    public function businesses(Request $request): Response
    {
        Guard::auth($request);

        $q = self::filter($request->query['q'] ?? null, 100);
        $status = self::enumFilter($request->query['status'] ?? null, self::STATUSES, 'status');
        $plan = self::enumFilter($request->query['plan'] ?? null, self::PLANS, 'plan');
        $subStatus = self::enumFilter($request->query['subscription_status'] ?? null, self::SUBSCRIPTION_STATUSES, 'subscription_status');
        $page = self::positiveInt($request->query['page'] ?? '1', 'page', 10000);
        $perPage = self::positiveInt($request->query['per_page'] ?? '20', 'per_page', self::MAX_PER_PAGE);

        $where = ['b.is_deleted = 0'];
        $params = [];
        if ($q !== null) {
            $like = '%' . self::escapeLike($q) . '%';
            $where[] = "(b.name LIKE :q1 ESCAPE '!' OR b.slug LIKE :q2 ESCAPE '!' OR b.email LIKE :q3 ESCAPE '!' OR b.city LIKE :q4 ESCAPE '!')";
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
        }
        if ($status !== null) {
            $where[] = 'b.status = :status';
            $params['status'] = $status;
        }
        if ($plan !== null) {
            $where[] = 'b.subscription_plan = :plan';
            $params['plan'] = $plan;
        }
        if ($subStatus !== null) {
            $where[] = 'b.subscription_status = :sub_status';
            $params['sub_status'] = $subStatus;
        }
        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM businesses b WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT b.id, b.slug, b.name, b.status, b.subscription_plan, b.subscription_status,
                       b.subscription_expires_at, b.email, b.phone, b.barangay, b.city, b.province,
                       b.timezone, b.currency, b.approved_at, b.suspended_at, b.suspension_reason, b.created_at,
                       u_stats.user_count, u_stats.owner_name, u_stats.owner_email
                FROM businesses b
                LEFT JOIN (
                    SELECT business_id,
                           COUNT(*) AS user_count,
                           SUBSTRING_INDEX(GROUP_CONCAT(IF(role = 'business_admin', full_name, NULL) ORDER BY id ASC SEPARATOR '||'), '||', 1) AS owner_name,
                           SUBSTRING_INDEX(GROUP_CONCAT(IF(role = 'business_admin', email, NULL) ORDER BY id ASC SEPARATOR '||'), '||', 1) AS owner_email
                    FROM users
                    WHERE is_deleted = 0 AND business_id IS NOT NULL
                    GROUP BY business_id
                ) u_stats ON u_stats.business_id = b.id
                WHERE {$whereSql}
                ORDER BY FIELD(b.status, 'pending', 'active', 'suspended', 'closed'), b.created_at DESC, b.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map([self::class, 'formatBusiness'], $stmt->fetchAll());

        return Response::ok($items, [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
        ]);
    }

    /** GET /v1/super-admin/businesses/{id} */
    public function showBusiness(Request $request): Response
    {
        Guard::auth($request);
        $id = self::routeId($request->params['id'] ?? '');
        return Response::ok(self::formatBusiness($this->findBusinessOrFail($id)));
    }

    /** GET /v1/super-admin/audit-logs?q=&action=&page=1&per_page=25 */
    public function auditLogs(Request $request): Response
    {
        Guard::auth($request);

        $q = self::filter($request->query['q'] ?? null, 100);
        $action = self::filter($request->query['action'] ?? null, 100);
        $page = self::positiveInt($request->query['page'] ?? '1', 'page', 10000);
        $perPage = self::positiveInt($request->query['per_page'] ?? '25', 'per_page', self::MAX_PER_PAGE);

        $where = ['1 = 1'];
        $params = [];
        if ($q !== null) {
            $like = '%' . self::escapeLike($q) . '%';
            $where[] = "(a.action LIKE :q1 ESCAPE '!' OR b.name LIKE :q2 ESCAPE '!' OR b.slug LIKE :q3 ESCAPE '!' OR u.email LIKE :q4 ESCAPE '!' OR a.request_id LIKE :q5 ESCAPE '!')";
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
            $params['q5'] = $like;
        }
        if ($action !== null) {
            $where[] = 'a.action = :action';
            $params['action'] = $action;
        }
        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*)
             FROM audit_logs a
             LEFT JOIN businesses b ON b.id = a.business_id
             LEFT JOIN users u ON u.id = a.user_id
             WHERE {$whereSql}"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT a.id, a.business_id, a.user_id, a.action, a.entity_type, a.entity_id,
                       a.ip_address, a.request_id, a.created_at,
                       b.name AS business_name, b.slug AS business_slug,
                       u.full_name AS actor_name, u.email AS actor_email
                FROM audit_logs a
                LEFT JOIN businesses b ON b.id = a.business_id
                LEFT JOIN users u ON u.id = a.user_id
                WHERE {$whereSql}
                ORDER BY a.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'action' => (string) $r['action'],
            'entity_type' => $r['entity_type'],
            'entity_id' => $r['entity_id'] !== null ? (int) $r['entity_id'] : null,
            'business_id' => $r['business_id'] !== null ? (int) $r['business_id'] : null,
            'business_name' => $r['business_name'],
            'business_slug' => $r['business_slug'],
            'actor_name' => $r['actor_name'],
            'actor_email' => $r['actor_email'],
            'ip_address' => $r['ip_address'],
            'request_id' => $r['request_id'],
            'created_at' => Time::iso($r['created_at']),
        ], $stmt->fetchAll() ?: []);

        $actionsStmt = $this->pdo->query('SELECT DISTINCT action FROM audit_logs ORDER BY action ASC LIMIT 50');
        $distinctActions = array_values(array_map('strval', $actionsStmt ? $actionsStmt->fetchAll(PDO::FETCH_COLUMN) : []));

        return Response::ok($items, [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
            'actions' => $distinctActions,
        ]);
    }

    /** GET /v1/super-admin/system-health */
    public function systemHealth(Request $request): Response
    {
        Guard::auth($request);

        $dbOk = true;
        try {
            $this->pdo->query('SELECT 1')->fetchColumn();
        } catch (Throwable) {
            $dbOk = false;
        }

        $storageWritable = $this->storageDir !== '' && is_dir($this->storageDir) && is_writable($this->storageDir);
        $counts = $this->pdo->query(
            "SELECT
                (SELECT COUNT(*) FROM audit_logs) AS audit_logs,
                (SELECT COUNT(*) FROM user_tokens WHERE revoked_at IS NULL AND expires_at > NOW()) AS active_sessions,
                (SELECT COUNT(*) FROM inquiries WHERE is_deleted = 0) AS inquiries,
                (SELECT COUNT(*) FROM invoices WHERE is_deleted = 0) AS invoices"
        )->fetch() ?: [];

        return Response::ok([
            'status' => ($dbOk && $storageWritable) ? 'ok' : 'degraded',
            'api_version' => $this->version !== '' ? $this->version : '0.21.0',
            'php_version' => PHP_VERSION,
            'app_env' => (string) Env::get('APP_ENV', 'development'),
            'timezone' => 'Asia/Manila',
            'server_time' => Time::now()->format(DATE_ATOM),
            'checks' => [
                'database' => $dbOk,
                'storage_writable' => $storageWritable,
            ],
            'counts' => [
                'audit_logs' => (int) ($counts['audit_logs'] ?? 0),
                'active_sessions' => (int) ($counts['active_sessions'] ?? 0),
                'inquiries' => (int) ($counts['inquiries'] ?? 0),
                'invoices' => (int) ($counts['invoices'] ?? 0),
            ],
        ]);
    }

    /** PATCH /v1/super-admin/businesses/{id}/status  { status, reason? } */
    public function updateStatus(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $id = self::routeId($request->params['id'] ?? '');
        $existing = $this->findBusinessOrFail($id);

        $in = new Input($request->json());
        $nextStatus = $in->oneOf('status', self::STATUSES);
        $reason = $in->string('reason', false, 255);
        $in->validate();

        $this->pdo->beginTransaction();
        try {
            if ($nextStatus === 'active') {
                $stmt = $this->pdo->prepare(
                    'UPDATE businesses
                     SET status = :status,
                         approved_at = COALESCE(approved_at, NOW()),
                         approved_by = COALESCE(approved_by, :actor1),
                         suspended_at = NULL,
                         suspension_reason = NULL,
                         updated_by = :actor2
                     WHERE id = :id AND is_deleted = 0'
                );
                $stmt->execute(['status' => $nextStatus, 'actor1' => $ctx->userId, 'actor2' => $ctx->userId, 'id' => $id]);
            } elseif ($nextStatus === 'suspended') {
                $stmt = $this->pdo->prepare(
                    'UPDATE businesses
                     SET status = :status,
                         suspended_at = NOW(),
                         suspension_reason = :reason,
                         updated_by = :actor
                     WHERE id = :id AND is_deleted = 0'
                );
                $stmt->execute(['status' => $nextStatus, 'reason' => $reason, 'actor' => $ctx->userId, 'id' => $id]);
                $this->revokeBusinessTokens($id, $ctx->userId);
            } elseif ($nextStatus === 'closed') {
                $stmt = $this->pdo->prepare(
                    'UPDATE businesses
                     SET status = :status,
                         suspension_reason = COALESCE(:reason, suspension_reason),
                         updated_by = :actor
                     WHERE id = :id AND is_deleted = 0'
                );
                $stmt->execute(['status' => $nextStatus, 'reason' => $reason, 'actor' => $ctx->userId, 'id' => $id]);
                $this->revokeBusinessTokens($id, $ctx->userId);
            } else {
                $stmt = $this->pdo->prepare(
                    'UPDATE businesses
                     SET status = :status,
                         suspended_at = NULL,
                         suspension_reason = NULL,
                         updated_by = :actor
                     WHERE id = :id AND is_deleted = 0'
                );
                $stmt->execute(['status' => $nextStatus, 'actor' => $ctx->userId, 'id' => $id]);
            }

            $this->audit->log('business.status.updated', [
                'business_id' => $id,
                'user_id' => $ctx->userId,
                'entity_type' => 'business',
                'entity_id' => $id,
                'old' => ['status' => $existing['status'], 'suspension_reason' => $existing['suspension_reason']],
                'new' => ['status' => $nextStatus, 'suspension_reason' => $reason],
                'ip' => $request->ip,
                'user_agent' => $request->userAgent(),
                'request_id' => $request->requestId,
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return Response::ok(self::formatBusiness($this->findBusinessOrFail($id)));
    }

    /** PATCH /v1/super-admin/businesses/{id}/subscription  { subscription_plan, subscription_status, subscription_expires_at? } */
    public function updateSubscription(Request $request): Response
    {
        $ctx = Guard::auth($request);
        $id = self::routeId($request->params['id'] ?? '');
        $existing = $this->findBusinessOrFail($id);

        $body = $request->json();
        $in = new Input($body);
        $plan = $in->oneOf('subscription_plan', self::PLANS);
        $subStatus = $in->oneOf('subscription_status', self::SUBSCRIPTION_STATUSES);

        $expiresProvided = array_key_exists('subscription_expires_at', $body);
        $expiresSql = $existing['subscription_expires_at'];
        if ($expiresProvided) {
            $rawExpires = $body['subscription_expires_at'];
            if ($rawExpires === null || $rawExpires === '') {
                $expiresSql = null;
            } elseif (!is_string($rawExpires)) {
                $in->addError('subscription_expires_at', 'Must be a valid ISO date or datetime string.');
            } else {
                $parsed = self::parseManilaDateTime($rawExpires);
                if ($parsed === null) {
                    $in->addError('subscription_expires_at', 'Must be a valid date (YYYY-MM-DD) or ISO-8601 timestamp.');
                } else {
                    $expiresSql = $parsed;
                }
            }
        }
        $in->validate();

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE businesses
                 SET subscription_plan = :plan,
                     subscription_status = :sub_status,
                     subscription_expires_at = :expires_at,
                     updated_by = :actor
                 WHERE id = :id AND is_deleted = 0'
            );
            $stmt->execute([
                'plan' => $plan,
                'sub_status' => $subStatus,
                'expires_at' => $expiresSql,
                'actor' => $ctx->userId,
                'id' => $id,
            ]);

            $this->audit->log('business.subscription.updated', [
                'business_id' => $id,
                'user_id' => $ctx->userId,
                'entity_type' => 'business',
                'entity_id' => $id,
                'old' => [
                    'subscription_plan' => $existing['subscription_plan'],
                    'subscription_status' => $existing['subscription_status'],
                    'subscription_expires_at' => $existing['subscription_expires_at'],
                ],
                'new' => [
                    'subscription_plan' => $plan,
                    'subscription_status' => $subStatus,
                    'subscription_expires_at' => $expiresSql,
                ],
                'ip' => $request->ip,
                'user_agent' => $request->userAgent(),
                'request_id' => $request->requestId,
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return Response::ok(self::formatBusiness($this->findBusinessOrFail($id)));
    }

    /** @return array<string, mixed> */
    private function findBusinessOrFail(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT b.id, b.slug, b.name, b.status, b.subscription_plan, b.subscription_status,
                    b.subscription_expires_at, b.email, b.phone, b.barangay, b.city, b.province,
                    b.timezone, b.currency, b.approved_at, b.suspended_at, b.suspension_reason, b.created_at,
                    u_stats.user_count, u_stats.owner_name, u_stats.owner_email
             FROM businesses b
             LEFT JOIN (
                 SELECT business_id,
                        COUNT(*) AS user_count,
                        SUBSTRING_INDEX(GROUP_CONCAT(IF(role = 'business_admin', full_name, NULL) ORDER BY id ASC SEPARATOR '||'), '||', 1) AS owner_name,
                        SUBSTRING_INDEX(GROUP_CONCAT(IF(role = 'business_admin', email, NULL) ORDER BY id ASC SEPARATOR '||'), '||', 1) AS owner_email
                 FROM users
                 WHERE is_deleted = 0 AND business_id IS NOT NULL
                 GROUP BY business_id
             ) u_stats ON u_stats.business_id = b.id
             WHERE b.id = :id AND b.is_deleted = 0
             LIMIT 1"
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('Business not found.');
        }
        return $row;
    }

    private function revokeBusinessTokens(int $businessId, int $actorUserId): void
    {
        $this->pdo->prepare(
            'UPDATE user_tokens SET revoked_at = NOW(), revoked_by = :actor WHERE business_id = :bid AND revoked_at IS NULL'
        )->execute(['actor' => $actorUserId, 'bid' => $businessId]);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function formatBusiness(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'slug' => $row['slug'],
            'name' => $row['name'],
            'status' => $row['status'],
            'subscription_plan' => $row['subscription_plan'],
            'subscription_status' => $row['subscription_status'],
            'subscription_expires_at' => Time::iso($row['subscription_expires_at']),
            'email' => $row['email'],
            'phone' => $row['phone'],
            'barangay' => $row['barangay'],
            'city' => $row['city'],
            'province' => $row['province'],
            'timezone' => $row['timezone'],
            'currency' => $row['currency'],
            'approved_at' => Time::iso($row['approved_at']),
            'suspended_at' => Time::iso($row['suspended_at']),
            'suspension_reason' => $row['suspension_reason'],
            'created_at' => Time::iso($row['created_at']),
            'user_count' => (int) ($row['user_count'] ?? 0),
            'owner_name' => $row['owner_name'] ?? null,
            'owner_email' => $row['owner_email'] ?? null,
        ];
    }

    private static function routeId(string $raw): int
    {
        if (preg_match('/^[1-9]\d{0,18}$/', $raw) !== 1) {
            throw HttpException::notFound('Business not found.');
        }
        return (int) $raw;
    }

    private static function parseManilaDateTime(string $value): ?string
    {
        $value = trim($value);
        $tz = new DateTimeZone('Asia/Manila');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);
            if ($dt === false || $dt->format('Y-m-d') !== $value) {
                return null;
            }
            return $dt->setTime(23, 59, 59)->format('Y-m-d H:i:s');
        }
        try {
            $dt = new DateTimeImmutable($value, $tz);
            return $dt->setTimezone($tz)->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    private static function filter(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $max) {
            throw HttpException::validation(['q' => "Search query must be at most {$max} characters."]);
        }
        return $value;
    }

    /** @param list<string> $allowed */
    private static function enumFilter(mixed $value, array $allowed, string $field): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (!in_array($value, $allowed, true)) {
            throw HttpException::validation([$field => 'Choose one of: ' . implode(', ', $allowed) . '.']);
        }
        return $value;
    }

    private static function positiveInt(mixed $value, string $field, int $max): int
    {
        if (!is_string($value) || preg_match('/^[1-9]\d{0,5}$/', $value) !== 1 || (int) $value > $max) {
            throw HttpException::validation([$field => "Must be a whole number between 1 and {$max}."]);
        }
        return (int) $value;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
