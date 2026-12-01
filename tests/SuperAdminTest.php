<?php
declare(strict_types=1);

use App\App;
use App\Auth\PasswordHasher;
use App\Http\Request;
use App\Http\Response;

$db = freshTestDb();
$pdo = $db['pdo'];
$db['migrator']->up();
$app = new App(static fn () => $pdo, dirname(__DIR__));

$password = 'SuperPass2026!';
$hash = PasswordHasher::hash($password);
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};

$bizPending = $insert('businesses', [
    'slug' => 'pending-air',
    'name' => 'Pending Aircon Corp',
    'status' => 'pending',
    'subscription_plan' => 'free',
    'subscription_status' => 'trialing',
    'email' => 'hello@pending.ph',
    'city' => 'Makati',
]);
$bizActive = $insert('businesses', [
    'slug' => 'active-cool',
    'name' => 'Active Cool HVAC',
    'status' => 'active',
    'subscription_plan' => 'pro',
    'subscription_status' => 'active',
    'email' => 'ops@activecool.ph',
    'city' => 'Quezon City',
]);
$bizDeleted = $insert('businesses', [
    'slug' => 'deleted-hvac',
    'name' => 'Deleted HVAC',
    'status' => 'closed',
    'is_deleted' => 1,
]);

$insert('users', ['business_id' => null, 'role' => 'super_admin', 'full_name' => 'ATech Root', 'email' => 'super@atech.test', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizPending, 'role' => 'business_admin', 'full_name' => 'Paula Pending', 'email' => 'paula@pending.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizActive, 'role' => 'business_admin', 'full_name' => 'Alex Active', 'email' => 'alex@activecool.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizActive, 'role' => 'staff', 'full_name' => 'Sam Tech', 'email' => 'sam@activecool.ph', 'password_hash' => $hash]);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = [], array $query = []) use ($app, &$ipSeq): Response {
    $ip = '10.1.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), $query, $raw, $ip, Request::cleanRequestId(null)));
};

$login = static function (string $email, ?string $slug = null) use ($call, $password): string {
    $payload = ['email' => $email, 'password' => $password];
    if ($slug !== null) {
        $payload['business_slug'] = $slug;
    }
    $res = $call('POST', '/v1/auth/login', $payload);
    assertSame(200, $res->status, 'login should succeed for ' . $email);
    return (string) $res->body['data']['token'];
};

$superToken = $login('super@atech.test');
$tenantToken = $login('alex@activecool.ph', 'active-cool');
$superAuth = ['Authorization' => 'Bearer ' . $superToken];
$tenantAuth = ['Authorization' => 'Bearer ' . $tenantToken];

return [
    'super-admin endpoints reject unauthenticated and non-super-admin callers' => static function () use ($call, $tenantAuth, $bizPending): void {
        assertSame(401, $call('GET', '/v1/super-admin/metrics')->status, 'unauthenticated metrics');
        assertSame(403, $call('GET', '/v1/super-admin/metrics', null, $tenantAuth)->status, 'tenant metrics forbidden');
        assertSame(403, $call('GET', '/v1/super-admin/businesses', null, $tenantAuth)->status, 'tenant list forbidden');
        assertSame(403, $call('PATCH', "/v1/super-admin/businesses/{$bizPending}/status", ['status' => 'active'], $tenantAuth)->status, 'tenant status patch forbidden');
        assertSame(403, $call('PATCH', "/v1/super-admin/businesses/{$bizPending}/subscription", ['subscription_plan' => 'pro', 'subscription_status' => 'active'], $tenantAuth)->status, 'tenant sub patch forbidden');
        assertSame(403, $call('GET', '/v1/super-admin/audit-logs', null, $tenantAuth)->status, 'tenant audit-logs forbidden');
        assertSame(403, $call('GET', '/v1/super-admin/system-health', null, $tenantAuth)->status, 'tenant system-health forbidden');
    },

    'metrics returns accurate platform counts excluding soft-deleted businesses' => static function () use ($call, $superAuth): void {
        $res = $call('GET', '/v1/super-admin/metrics', null, $superAuth);
        assertSame(200, $res->status);
        $data = $res->body['data'];
        assertSame(2, $data['businesses']['total']);
        assertSame(1, $data['businesses']['pending']);
        assertSame(1, $data['businesses']['active']);
        assertSame(0, $data['businesses']['suspended']);
        assertSame(1, $data['plans']['free']);
        assertSame(1, $data['plans']['pro']);
        assertSame(1, $data['subscriptions']['trialing']);
        assertSame(1, $data['subscriptions']['active']);
        assertSame(3, $data['users']['total']);
        assertSame(2, $data['users']['business_admins']);
        assertSame(1, $data['users']['staff']);
    },

    'businesses list supports search, filters, owner summary, and pagination' => static function () use ($call, $superAuth): void {
        $all = $call('GET', '/v1/super-admin/businesses', null, $superAuth);
        assertSame(200, $all->status);
        assertSame(2, count($all->body['data']));
        // Pending businesses sort first
        assertSame('pending-air', $all->body['data'][0]['slug']);
        assertSame('Paula Pending', $all->body['data'][0]['owner_name']);
        assertSame(1, $all->body['data'][0]['user_count']);
        assertSame(2, $all->body['data'][1]['user_count']);

        $filtered = $call('GET', '/v1/super-admin/businesses', null, $superAuth, ['status' => 'active', 'plan' => 'pro', 'q' => 'Quezon']);
        assertSame(200, $filtered->status);
        assertSame(1, count($filtered->body['data']));
        assertSame('active-cool', $filtered->body['data'][0]['slug']);
        assertSame(1, $filtered->body['meta']['total']);
    },

    'approving a pending business activates it, logs audit, and publishes it to the directory' => static function () use ($call, $superAuth, $bizPending, $pdo): void {
        $res = $call('PATCH', "/v1/super-admin/businesses/{$bizPending}/status", ['status' => 'active'], $superAuth);
        assertSame(200, $res->status);
        assertSame('active', $res->body['data']['status']);
        assertTrue($res->body['data']['approved_at'] !== null, 'approved_at should be set');

        $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'business.status.updated' AND entity_id = {$bizPending}")->fetchColumn();
        assertSame(1, $auditCount, 'audit log should record approval');

        $dir = $call('GET', '/v1/public/providers', null, [], ['q' => 'Pending Aircon']);
        assertSame(200, $dir->status);
        assertSame(1, count($dir->body['data']), 'approved business should appear in public directory');
    },

    'suspending an active business records reason, revokes active tokens immediately, and hides storefront' => static function () use ($call, $superAuth, $tenantAuth, $bizActive): void {
        assertSame(200, $call('GET', '/v1/auth/me', null, $tenantAuth)->status, 'token works before suspension');

        $res = $call('PATCH', "/v1/super-admin/businesses/{$bizActive}/status", [
            'status' => 'suspended',
            'reason' => 'Unpaid invoice past 30 days',
        ], $superAuth);
        assertSame(200, $res->status);
        assertSame('suspended', $res->body['data']['status']);
        assertSame('Unpaid invoice past 30 days', $res->body['data']['suspension_reason']);
        assertTrue($res->body['data']['suspended_at'] !== null, 'suspended_at should be set');

        assertSame(401, $call('GET', '/v1/auth/me', null, $tenantAuth)->status, 'suspended business tokens must be revoked');
        assertSame(404, $call('GET', '/v1/public/businesses/active-cool')->status, 'suspended business storefront must return 404');
    },

    'updating subscription validates input, updates plan/status/expiry, and writes audit log' => static function () use ($call, $superAuth, $bizPending, $bizDeleted, $pdo): void {
        $bad = $call('PATCH', "/v1/super-admin/businesses/{$bizPending}/subscription", [
            'subscription_plan' => 'invalid-tier',
            'subscription_status' => 'active',
            'subscription_expires_at' => 'not-a-date',
        ], $superAuth);
        assertSame(422, $bad->status);

        $missing = $call('PATCH', "/v1/super-admin/businesses/{$bizDeleted}/subscription", [
            'subscription_plan' => 'starter',
            'subscription_status' => 'active',
        ], $superAuth);
        assertSame(404, $missing->status, 'soft-deleted business should return 404');

        $ok = $call('PATCH', "/v1/super-admin/businesses/{$bizPending}/subscription", [
            'subscription_plan' => 'enterprise',
            'subscription_status' => 'active',
            'subscription_expires_at' => '2027-12-31',
        ], $superAuth);
        assertSame(200, $ok->status);
        assertSame('enterprise', $ok->body['data']['subscription_plan']);
        assertSame('active', $ok->body['data']['subscription_status']);
        assertTrue(str_starts_with((string) $ok->body['data']['subscription_expires_at'], '2027-12-31'), 'expires_at should be updated');

        $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'business.subscription.updated' AND entity_id = {$bizPending}")->fetchColumn();
        assertSame(1, $auditCount, 'audit log should record subscription update');
    },

    'audit-logs and system-health endpoints enforce auth and return filtered telemetry' => static function () use ($call, $superAuth): void {
        assertSame(401, $call('GET', '/v1/super-admin/audit-logs')->status);
        assertSame(401, $call('GET', '/v1/super-admin/system-health')->status);

        $logs = $call('GET', '/v1/super-admin/audit-logs', null, $superAuth, ['action' => 'business.subscription.updated']);
        assertSame(200, $logs->status);
        assertSame(1, count($logs->body['data']));
        assertSame('business.subscription.updated', $logs->body['data'][0]['action']);
        assertSame('pending-air', $logs->body['data'][0]['business_slug']);

        $health = $call('GET', '/v1/super-admin/system-health', null, $superAuth);
        assertSame(200, $health->status);
        assertSame(true, $health->body['data']['checks']['database']);
        assertSame(true, $health->body['data']['checks']['storage_writable']);
        assertTrue($health->body['data']['counts']['audit_logs'] >= 1, 'audit_logs count >= 1');
    },

    'cleanup super-admin test db' => static function () use ($db): void {
        dropTestDb($db);
    },
];
