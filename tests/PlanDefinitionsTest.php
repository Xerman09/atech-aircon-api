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

$hash = PasswordHasher::hash('PlanPass2026!');
$pdo->prepare("INSERT INTO businesses (slug, name, status, subscription_plan, subscription_status) VALUES ('sample-shop', 'Sample Shop', 'active', 'pro', 'active')")->execute();
$bizId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO users (business_id, role, full_name, email, password_hash) VALUES (NULL, 'super_admin', 'Root Admin', 'root@plans.test', :h)")->execute(['h' => $hash]);
$pdo->prepare("INSERT INTO users (business_id, role, full_name, email, password_hash) VALUES (:bid, 'business_admin', 'Shop Owner', 'owner@plans.test', :h)")->execute(['bid' => $bizId, 'h' => $hash]);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = []) use ($app, &$ipSeq): Response {
    $ip = '10.2.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), [], $raw, $ip, Request::cleanRequestId(null)));
};

$login = static function (string $email, ?string $slug = null) use ($call): string {
    $payload = ['email' => $email, 'password' => 'PlanPass2026!'];
    if ($slug !== null) {
        $payload['business_slug'] = $slug;
    }
    $res = $call('POST', '/v1/auth/login', $payload);
    assertSame(200, $res->status);
    return (string) $res->body['data']['token'];
};

$superAuth = ['Authorization' => 'Bearer ' . $login('root@plans.test')];
$tenantAuth = ['Authorization' => 'Bearer ' . $login('owner@plans.test', 'sample-shop')];

return [
    'public plans endpoint lists seeded 4 plans and 11 canonical modules' => static function () use ($call): void {
        $res = $call('GET', '/v1/public/plans');
        assertSame(200, $res->status);
        $plans = $res->body['data']['plans'];
        $catalog = $res->body['data']['module_catalog'];
        assertSame(4, count($plans));
        assertSame(11, count($catalog));
        assertSame('free', $plans[0]['plan_key']);
        assertSame(true, $plans[0]['modules']['public_storefront']);
        assertSame(false, $plans[0]['modules']['financial_reports']);
        assertSame(true, $plans[2]['modules']['financial_reports']);
    },

    'super-admin plans endpoint enforces RBAC and includes live business counts' => static function () use ($call, $superAuth, $tenantAuth): void {
        assertSame(401, $call('GET', '/v1/super-admin/plans')->status);
        assertSame(403, $call('GET', '/v1/super-admin/plans', null, $tenantAuth)->status);
        assertSame(403, $call('PATCH', '/v1/super-admin/plans/starter', ['max_users' => 10], $tenantAuth)->status);

        $res = $call('GET', '/v1/super-admin/plans', null, $superAuth);
        assertSame(200, $res->status);
        $plans = $res->body['data']['plans'];
        $pro = $plans[2];
        assertSame('pro', $pro['plan_key']);
        assertSame(1, $pro['business_count']);
    },

    'super-admin can update plan module entitlements, seats, price, and audit log' => static function () use ($call, $superAuth, $pdo): void {
        $bad = $call('PATCH', '/v1/super-admin/plans/starter', [
            'modules' => ['nonexistent_mod' => true],
        ], $superAuth);
        assertSame(422, $bad->status);

        $res = $call('PATCH', '/v1/super-admin/plans/starter', [
            'tagline' => 'Upgraded small shop plan',
            'monthly_price_php' => 999.00,
            'max_users' => 8,
            'allow_custom_branding' => true,
            'modules' => [
                'brand_customizer' => true,
            ],
        ], $superAuth);

        assertSame(200, $res->status);
        assertSame('Upgraded small shop plan', $res->body['data']['tagline']);
        assertSame(999.0, (float) $res->body['data']['monthly_price_php']);
        assertSame(8, $res->body['data']['max_users']);
        assertSame(true, $res->body['data']['allow_custom_branding']);
        assertSame(true, $res->body['data']['modules']['brand_customizer']);
        assertSame(true, $res->body['data']['modules']['invoicing']);

        $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'super_admin.plan.updated'")->fetchColumn();
        assertSame(1, $auditCount);
    },

    'cleanup plan definitions test db' => static function () use ($db): void {
        dropTestDb($db);
    },
];
