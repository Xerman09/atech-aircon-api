<?php
declare(strict_types=1);

// Pure unit tests (no database).
use App\Auth\PasswordHasher;
use App\Http\Cors;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Security\Crypto;
use App\Support\Input;
use App\Support\Time;

$req = static fn (string $method, string $path, array $headers = [], string $body = ''): Request
    => new Request($method, $path, $headers, [], $body, '127.0.0.1', 'test-request-id');

return [
    'router matches params and runs middleware in order' => function () use ($req): void {
        $trail = [];
        $r = (new Router())->get('/v1/things/{id}', function (Request $q) use (&$trail): Response {
            $trail[] = 'handler';
            return Response::ok(['id' => $q->params['id']]);
        }, [function () use (&$trail): void { $trail[] = 'mw1'; }, function () use (&$trail): void { $trail[] = 'mw2'; }]);
        $res = $r->dispatch($req('GET', '/v1/things/42/'));
        assertSame(['id' => '42'], $res->body['data']);
        assertSame(['mw1', 'mw2', 'handler'], $trail);
    },
    'router returns 404 and 405 distinctly' => function () use ($req): void {
        $r = (new Router())->post('/v1/x', static fn () => Response::ok());
        assertSame(404, assertThrows(HttpException::class, fn () => $r->dispatch($req('GET', '/v1/nope')), 'no 404')->status);
        assertSame(405, assertThrows(HttpException::class, fn () => $r->dispatch($req('GET', '/v1/x')), 'no 405')->status);
    },
    'router rejects path params with unsafe characters' => function () use ($req): void {
        $r = (new Router())->get('/v1/things/{id}', static fn () => Response::ok());
        assertThrows(HttpException::class, fn () => $r->dispatch($req('GET', "/v1/things/1'or'1")), 'unsafe param matched');
    },
    'response envelope has success, data, meta, error' => function (): void {
        assertSame(['success', 'data', 'meta', 'error'], array_keys(Response::ok([1])->body));
        $err = Response::error(422, 'validation_failed', 'Bad', ['fields' => ['a' => 'x']], 'rid');
        assertSame(false, $err->body['success']);
        assertSame('validation_failed', $err->body['error']['code']);
        assertSame(['request_id' => 'rid'], $err->body['meta']);
    },
    'cors allows exact origins and https subdomains of allowed suffixes only' => function (): void {
        $cors = Cors::fromCsv('http://localhost:3000,https://aircon-atech.vercel.app', '.vercel.app,.aircon.atech.com');
        assertTrue($cors->isAllowed('http://localhost:3000'), 'exact origin');
        assertTrue($cors->isAllowed('https://aircon-atech-app.vercel.app'), 'vercel suffix');
        assertTrue($cors->isAllowed('https://cool-aircon.aircon.atech.com'), 'tenant subdomain');
        assertTrue(!$cors->isAllowed('http://cool-aircon.aircon.atech.com'), 'plain http suffix must be rejected');
        assertTrue(!$cors->isAllowed('https://evilvercel.app'), 'lookalike domain accepted');
        assertTrue(!$cors->isAllowed('https://x.vercel.app.evil.com'), 'suffix-in-middle accepted');
        assertTrue(!$cors->isAllowed('https://vercel.app'), 'bare suffix accepted');
        assertTrue(!$cors->isAllowed(null), 'missing origin accepted');
        assertSame(['Vary' => 'Origin'], $cors->headersFor('https://evil.com', true));
        assertSame('https://aircon-atech.vercel.app', $cors->headersFor('https://aircon-atech.vercel.app', false)['Access-Control-Allow-Origin']);
    },
    'request parses bearer tokens strictly' => function () use ($req): void {
        $token = str_repeat('a1', 32);
        assertSame($token, $req('GET', '/', ['authorization' => "Bearer {$token}"])->bearerToken());
        assertSame(null, $req('GET', '/', ['authorization' => 'Bearer short'])->bearerToken());
        assertSame(null, $req('GET', '/', ['authorization' => "Basic {$token}"])->bearerToken());
        assertSame(null, $req('GET', '/')->bearerToken());
    },
    'request json rejects non-objects and invalid json' => function () use ($req): void {
        assertSame(['a' => 1], $req('POST', '/', [], '{"a":1}')->json());
        assertSame([], $req('POST', '/', [], '')->json());
        assertThrows(HttpException::class, fn () => $req('POST', '/', [], '{bad')->json(), 'invalid json accepted');
        assertThrows(HttpException::class, fn () => $req('POST', '/', [], '[1,2]')->json(), 'array body accepted');
    },
    'client IP from the BFF is trusted only with the shared secret' => function (): void {
        $secret = str_repeat('s', 40);
        $h = ['x-bff-secret' => $secret, 'x-client-ip' => '203.0.113.7'];
        assertSame('203.0.113.7', Request::resolveIp('10.0.0.1', $h, $secret));
        assertSame('2001:db8::1', Request::resolveIp('10.0.0.1', ['x-bff-secret' => $secret, 'x-client-ip' => '2001:db8::1'], $secret));
        assertSame('10.0.0.1', Request::resolveIp('10.0.0.1', ['x-bff-secret' => 'wrong', 'x-client-ip' => '203.0.113.7'], $secret), 'wrong secret trusted');
        assertSame('10.0.0.1', Request::resolveIp('10.0.0.1', ['x-client-ip' => '203.0.113.7'], $secret), 'missing secret trusted');
        assertSame('10.0.0.1', Request::resolveIp('10.0.0.1', $h, ''), 'empty configured secret trusted');
        assertSame('10.0.0.1', Request::resolveIp('10.0.0.1', ['x-bff-secret' => 'short', 'x-client-ip' => '203.0.113.7'], 'short'), 'weak secret trusted');
        assertSame('10.0.0.1', Request::resolveIp('10.0.0.1', ['x-bff-secret' => $secret, 'x-client-ip' => 'not-an-ip'], $secret), 'invalid IP trusted');
    },
    'request id is sanitized or generated' => function (): void {
        assertSame('abc12345-XYZ', Request::cleanRequestId('abc12345-XYZ'));
        assertSame(32, strlen(Request::cleanRequestId("bad id\n<script>")));
        assertSame(32, strlen(Request::cleanRequestId(null)));
    },
    'password hasher uses argon2id and enforces policy' => function (): void {
        $hash = PasswordHasher::hash('CorrectHorse9');
        assertTrue(str_starts_with($hash, defined('PASSWORD_ARGON2ID') ? '$argon2id$' : '$2y$'), 'unexpected algorithm');
        assertTrue(PasswordHasher::verify('CorrectHorse9', $hash), 'verify failed');
        assertTrue(!PasswordHasher::verify('wrong', $hash), 'wrong password verified');
        assertTrue(PasswordHasher::needsRehash(password_hash('x', PASSWORD_BCRYPT, ['cost' => 4])) === defined('PASSWORD_ARGON2ID'), 'rehash detection');
        assertSame('Password must be at least 12 characters.', PasswordHasher::policyError('Short#1a'));
        foreach (['aircon#2026pass', 'AIRCON#2026PASS', 'Aircon#Cooling!', 'Aircon2026Pass1'] as $weak) {
            assertSame('Password must include an uppercase letter, a lowercase letter, a number and a symbol.', PasswordHasher::policyError($weak), $weak);
        }
        assertSame(null, PasswordHasher::policyError('Aircon#2026Pass'));
        assertSame(null, PasswordHasher::policyError('Ñandú#2026Passé'));
        $me = ['Maria', null, 'Dela Cruz', 'cool.breeze@example.test'];
        foreach (['Maria#2026Pass', 'xCRUZ#2026Pass', 'Breeze#2026Pass'] as $mine) {
            assertSame('Password must not contain your name or email.', PasswordHasher::policyError($mine, $me), $mine);
        }
        assertSame(null, PasswordHasher::policyError('Aircon#2026Pass', $me));
    },
    'crypto round-trips and detects tampering' => function (): void {
        $c = new Crypto(Crypto::generateKey());
        $box = $c->encrypt('JBSWY3DPEHPK3PXP');
        assertSame('JBSWY3DPEHPK3PXP', $c->decrypt($box));
        assertTrue($box !== $c->encrypt('JBSWY3DPEHPK3PXP'), 'iv reuse');
        $box[30] = $box[30] === 'a' ? 'b' : 'a';
        assertThrows(RuntimeException::class, fn () => $c->decrypt($box), 'tampered ciphertext decrypted');
        assertThrows(RuntimeException::class, fn () => new Crypto('dG9vLXNob3J0'), 'short key accepted');
    },
    'input reads only whitelisted fields and reports all errors' => function (): void {
        $in = new Input(['email' => 'NOT-AN-EMAIL', 'name' => '  Ana  ', 'role' => 'super_admin']);
        assertSame('Ana', $in->string('name'));
        $in->email('email');
        $in->string('phone');
        $e = assertThrows(HttpException::class, fn () => $in->validate(), 'no validation error');
        assertSame(422, $e->status);
        assertSame(['email', 'phone'], array_keys($e->details['fields']));
        assertSame('a@b.co', (new Input(['e' => 'A@B.co']))->email('e'));
    },
    'time helpers emit ISO 8601 in Asia/Manila' => function (): void {
        assertSame('2026-11-30T14:22:00+08:00', Time::iso('2026-11-30 14:22:00'));
        assertSame(null, Time::iso(null));
        assertTrue(Time::isValidZone('Asia/Manila') && !Time::isValidZone('Mars/Base'), 'zone validation');
    },
];
