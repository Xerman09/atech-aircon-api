<?php
declare(strict_types=1);

// End-to-end auth & RBAC tests: requests go through App::handle() against a throwaway database.
use App\App;
use App\Audit\AuditLogger;
use App\Auth\AuthContext;
use App\Auth\Guard;
use App\Auth\PasswordHasher;
use App\Auth\TokenService;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;

putenv('CORS_ALLOWED_ORIGINS=http://localhost:3001,https://aircon-atech-app.vercel.app');
putenv('CORS_ALLOWED_SUFFIXES=.aircon.atech.com');

$db = freshTestDb();
$pdo = $db['pdo'];
$db['migrator']->up();
$app = new App(static fn () => $pdo, dirname(__DIR__));

$password = 'Aircon2026pass';
$hash = PasswordHasher::hash($password);
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};
$bizA = $insert('businesses', ['slug' => 'cool-air', 'name' => 'Cool Air', 'status' => 'active']);
$bizB = $insert('businesses', ['slug' => 'frost-co', 'name' => 'Frost Co', 'status' => 'suspended']);
$insert('users', ['business_id' => $bizA, 'role' => 'business_admin', 'full_name' => 'Ana Admin', 'email' => 'ana@cool.test', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizA, 'role' => 'staff', 'full_name' => 'Sam Staff', 'email' => 'sam@cool.test', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizA, 'role' => 'staff', 'full_name' => 'Lia Lock', 'email' => 'lia@cool.test', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizA, 'role' => 'staff', 'full_name' => 'Old Hash', 'email' => 'old@cool.test', 'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4])]);
$insert('users', ['business_id' => $bizB, 'role' => 'business_admin', 'full_name' => 'Ben Frost', 'email' => 'ben@frost.test', 'password_hash' => $hash]);
$insert('users', ['business_id' => null, 'role' => 'super_admin', 'full_name' => 'Root', 'email' => 'root@atech.test', 'password_hash' => $hash]);

$ipCounter = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = [], ?string $ip = null) use ($app, &$ipCounter): Response {
    $ip ??= '10.0.0.' . (++$ipCounter % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), [], $raw, $ip, Request::cleanRequestId($headers['X-Request-ID'] ?? null)));
};
$login = static function (string $email, ?string $slug, string $pw = 'Aircon2026pass', ?string $ip = null) use ($call): Response {
    return $call('POST', '/v1/auth/login', array_filter(['email' => $email, 'password' => $pw, 'business_slug' => $slug]), [], $ip);
};
$tokenFor = static function (string $email, ?string $slug) use ($login): string {
    $res = $login($email, $slug);
    if ($res->status !== 200) {
        throw new AssertionFailed("login for {$email} failed with {$res->status}");
    }
    return $res->body['data']['token'];
};
$bearer = static fn (string $t): array => ['Authorization' => "Bearer {$t}"];

return [
    'health reports php, database and storage' => function () use ($call): void {
        $res = $call('GET', '/v1/health');
        assertSame(200, $res->status);
        assertSame('ok', $res->body['data']['status']);
        assertSame(true, $res->body['data']['checks']['database']['ok']);
    },
    'tenant user logs in with slug and gets a hashed-at-rest token' => function () use ($login, $pdo): void {
        $res = $login('ana@cool.test', 'cool-air');
        assertSame(200, $res->status);
        $token = $res->body['data']['token'];
        assertTrue(preg_match('/^[a-f0-9]{64}$/', $token) === 1, 'token format');
        assertSame('business_admin', $res->body['data']['user']['role']);
        assertSame('cool-air', $res->body['data']['user']['business']['slug']);
        assertTrue(str_ends_with((string) $res->body['data']['expires_at'], '+08:00'), 'expires_at must be ISO with offset');
        assertTrue(!isset($res->body['data']['user']['password_hash']), 'hash leaked');
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM user_tokens WHERE token_hash = :h');
        $stmt->execute(['h' => hash('sha256', $token)]);
        assertSame(1, (int) $stmt->fetchColumn());
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM user_tokens WHERE token_hash = :raw');
        $stmt->execute(['raw' => $token]);
        assertSame(0, (int) $stmt->fetchColumn(), 'raw token stored');
    },
    'wrong password, wrong slug and unknown email share one generic 401' => function () use ($login): void {
        $messages = [];
        foreach ([['ana@cool.test', 'cool-air', 'WrongPass123'], ['ana@cool.test', 'frost-co', 'Aircon2026pass'], ['nobody@cool.test', 'cool-air', 'Aircon2026pass'], ['ana@cool.test', null, 'Aircon2026pass']] as [$e, $s, $p]) {
            $res = $login($e, $s, $p);
            assertSame(401, $res->status, "{$e}/{$s}");
            $messages[] = $res->body['error']['message'];
        }
        assertSame(1, count(array_unique($messages)), 'messages differ');
    },
    'account locks after 5 failed attempts' => function () use ($login): void {
        for ($i = 0; $i < 5; $i++) {
            assertSame(401, $login('lia@cool.test', 'cool-air', 'WrongPass123')->status);
        }
        assertSame(401, $login('lia@cool.test', 'cool-air')->status, 'correct password accepted while locked');
    },
    'users of suspended businesses cannot log in' => function () use ($login): void {
        assertSame(403, $login('ben@frost.test', 'frost-co')->status);
    },
    'legacy bcrypt hash is upgraded on successful login' => function () use ($login, $pdo): void {
        assertSame(200, $login('old@cool.test', 'cool-air')->status);
        $h = (string) $pdo->query("SELECT password_hash FROM users WHERE email = 'old@cool.test'")->fetchColumn();
        assertTrue(!PasswordHasher::needsRehash($h), 'hash not upgraded');
    },
    'me requires a valid token' => function () use ($call, $tokenFor, $bearer): void {
        assertSame(401, $call('GET', '/v1/auth/me')->status);
        assertSame(401, $call('GET', '/v1/auth/me', null, $bearer(str_repeat('0', 64)))->status);
        $res = $call('GET', '/v1/auth/me', null, $bearer($tokenFor('sam@cool.test', 'cool-air')));
        assertSame(200, $res->status);
        assertSame('sam@cool.test', $res->body['data']['email']);
        assertSame('Asia/Manila', $res->body['data']['timezone']);
    },
    'tenant scope is the user\'s own business and ignores X-Business-Id' => function () use ($call, $tokenFor, $bearer, $bizA, $bizB): void {
        $res = $call('GET', '/v1/business', null, $bearer($tokenFor('sam@cool.test', 'cool-air')) + ['X-Business-Id' => (string) $bizB]);
        assertSame(200, $res->status);
        assertSame($bizA, $res->body['data']['id']);
    },
    'super admin logs in without slug and must pick a tenant explicitly' => function () use ($call, $tokenFor, $bearer, $bizB): void {
        $token = $tokenFor('root@atech.test', null);
        assertSame(400, $call('GET', '/v1/business', null, $bearer($token))->status);
        assertSame(404, $call('GET', '/v1/business', null, $bearer($token) + ['X-Business-Id' => '999999'])->status);
        $res = $call('GET', '/v1/business', null, $bearer($token) + ['X-Business-Id' => (string) $bizB]);
        assertSame(200, $res->status);
        assertSame('frost-co', $res->body['data']['slug']);
    },
    'role guard blocks roles that are not listed' => function () use ($pdo, $tokenFor): void {
        $guard = new Guard(new TokenService($pdo), $pdo);
        $router = (new Router())->get('/v1/admin-only', static fn () => Response::ok('secret'), [$guard->authenticate(), $guard->roles([AuthContext::BUSINESS_ADMIN])]);
        $mk = static fn (string $t): Request => new Request('GET', '/v1/admin-only', ['authorization' => "Bearer {$t}"]);
        $e = assertThrows(HttpException::class, fn () => $router->dispatch($mk($tokenFor('sam@cool.test', 'cool-air'))), 'staff passed admin guard');
        assertSame(403, $e->status);
        assertSame('secret', $router->dispatch($mk($tokenFor('ana@cool.test', 'cool-air')))->body['data']);
    },
    'logout revokes the current token only; logout-all revokes every token' => function () use ($call, $tokenFor, $bearer): void {
        $t1 = $tokenFor('ana@cool.test', 'cool-air');
        $t2 = $tokenFor('ana@cool.test', 'cool-air');
        assertSame(200, $call('POST', '/v1/auth/logout', null, $bearer($t1))->status);
        assertSame(401, $call('GET', '/v1/auth/me', null, $bearer($t1))->status);
        assertSame(200, $call('GET', '/v1/auth/me', null, $bearer($t2))->status);
        $t3 = $tokenFor('ana@cool.test', 'cool-air');
        $res = $call('POST', '/v1/auth/logout-all', null, $bearer($t3));
        assertTrue($res->body['data']['revoked'] >= 2, 'logout-all revoked too few');
        assertSame(401, $call('GET', '/v1/auth/me', null, $bearer($t2))->status);
    },
    'expired tokens, deactivated users and suspended tenants lose access' => function () use ($call, $tokenFor, $bearer, $pdo, $bizA): void {
        $t = $tokenFor('sam@cool.test', 'cool-air');
        $pdo->prepare('UPDATE user_tokens SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE token_hash = :h')->execute(['h' => hash('sha256', $t)]);
        assertSame(401, $call('GET', '/v1/auth/me', null, $bearer($t))->status, 'expired token');
        $t = $tokenFor('sam@cool.test', 'cool-air');
        $pdo->exec("UPDATE businesses SET status = 'suspended' WHERE id = {$bizA}");
        assertSame(401, $call('GET', '/v1/auth/me', null, $bearer($t))->status, 'suspended tenant token');
        $pdo->exec("UPDATE businesses SET status = 'active' WHERE id = {$bizA}");
        $pdo->exec("UPDATE users SET is_active = 0 WHERE email = 'sam@cool.test'");
        assertSame(401, $call('GET', '/v1/auth/me', null, $bearer($t))->status, 'deactivated user token');
        $pdo->exec("UPDATE users SET is_active = 1 WHERE email = 'sam@cool.test'");
    },
    'login is rate limited per IP with Retry-After' => function () use ($login): void {
        for ($i = 0; $i < 10; $i++) {
            $login('nobody@cool.test', 'cool-air', 'WrongPass123', '203.0.113.9');
        }
        $res = $login('ana@cool.test', 'cool-air', 'Aircon2026pass', '203.0.113.9');
        assertSame(429, $res->status);
        assertTrue((int) ($res->headers['Retry-After'] ?? 0) > 0, 'missing Retry-After');
        assertSame(200, $login('ana@cool.test', 'cool-air', 'Aircon2026pass', '203.0.113.10')->status, 'other IPs affected');
    },
    'validation and malformed bodies return 422 / 400' => function () use ($call, $app): void {
        $res = $call('POST', '/v1/auth/login', ['email' => 'bad']);
        assertSame(422, $res->status);
        assertSame(['email', 'password'], array_keys($res->body['error']['details']['fields']));
        $res = $app->handle(new Request('POST', '/v1/auth/login', [], [], '{oops', '10.9.9.9'));
        assertSame(400, $res->status);
        assertSame(405, $call('GET', '/v1/auth/login')->status);
        assertSame(404, $call('GET', '/v1/nope')->status);
    },
    'remember_me switches token lifetime between 12h session and 30-day persistent token' => function () use ($call, $pdo): void {
        $bad = $call('POST', '/v1/auth/login', ['email' => 'root@atech.test', 'password' => 'Aircon2026pass', 'remember_me' => 'yes']);
        assertSame(422, $bad->status);

        $short = $call('POST', '/v1/auth/login', ['email' => 'root@atech.test', 'password' => 'Aircon2026pass']);
        assertSame(200, $short->status);
        assertSame(false, $short->body['data']['remember_me']);
        $shortExp = strtotime((string) $short->body['data']['expires_at']);
        assertTrue($shortExp !== false && ($shortExp - time()) <= (13 * 3600), 'default token TTL <= 13h');

        $long = $call('POST', '/v1/auth/login', ['email' => 'root@atech.test', 'password' => 'Aircon2026pass', 'remember_me' => true]);
        assertSame(200, $long->status);
        assertSame(true, $long->body['data']['remember_me']);
        $longExp = strtotime((string) $long->body['data']['expires_at']);
        assertTrue($longExp !== false && ($longExp - time()) >= (29 * 86400), 'remember_me token TTL >= 29d');

        $stmt = $pdo->prepare('SELECT name FROM user_tokens WHERE token_hash = :h');
        $stmt->execute(['h' => hash('sha256', (string) $long->body['data']['token'])]);
        assertSame('web-remembered', $stmt->fetchColumn());
    },
    'auth events are written to a verifiable hash-chained audit log' => function () use ($pdo): void {
        $actions = $pdo->query('SELECT DISTINCT action FROM audit_logs')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['auth.login.success', 'auth.login.failed', 'auth.login.blocked', 'auth.logout', 'auth.logout_all'] as $a) {
            assertTrue(in_array($a, $actions, true), "missing audit action {$a}");
        }
        $audit = new AuditLogger($pdo);
        assertSame(null, $audit->verifyChain());
        $pdo->exec("UPDATE audit_logs SET action = 'auth.login.success' WHERE action = 'auth.login.failed' ORDER BY id LIMIT 1");
        assertTrue($audit->verifyChain() !== null, 'tampering not detected');
        $raw = (string) $pdo->query("SELECT GROUP_CONCAT(COALESCE(new_values, '')) FROM audit_logs")->fetchColumn();
        assertTrue(!str_contains($raw, 'Aircon2026pass') && !str_contains($raw, 'WrongPass123'), 'password leaked into audit log');
    },
    'cors, security headers and request id are applied to every response' => function () use ($call): void {
        $res = $call('GET', '/v1/health', null, ['Origin' => 'https://coolbreeze.aircon.atech.com', 'X-Request-ID' => 'req-abc-12345']);
        assertSame('https://coolbreeze.aircon.atech.com', $res->headers['Access-Control-Allow-Origin'] ?? null);
        assertSame('req-abc-12345', $res->headers['X-Request-ID']);
        assertSame('nosniff', $res->headers['X-Content-Type-Options']);
        assertSame('DENY', $res->headers['X-Frame-Options']);
        $res = $call('GET', '/v1/health', null, ['Origin' => 'https://evil.example']);
        assertTrue(!isset($res->headers['Access-Control-Allow-Origin']), 'evil origin allowed');
        $phish = $call('OPTIONS', '/v1/auth/login', null, ['Origin' => 'https://attacker-phish.vercel.app']);
        assertTrue(!isset($phish->headers['Access-Control-Allow-Origin']), 'arbitrary vercel.app origin allowed');
        $pre = $call('OPTIONS', '/v1/auth/login', null, ['Origin' => 'http://localhost:3001']);
        assertSame(204, $pre->status);
        assertTrue(str_contains($pre->headers['Access-Control-Allow-Headers'], 'Idempotency-Key'), 'preflight headers');
    },
    'cleanup test database' => function () use ($db): void {
        dropTestDb($db);
    },
];
