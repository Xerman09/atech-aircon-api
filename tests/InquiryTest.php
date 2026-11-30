<?php
declare(strict_types=1);

use App\App;
use App\Http\Request;
use App\Http\Response;

$db = freshTestDb();
$pdo = $db['pdo'];
$db['migrator']->up();
$app = new App(static fn () => $pdo, dirname(__DIR__));

$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};

$bizActive = $insert('businesses', ['slug' => 'breeze-ph', 'name' => 'Breeze PH Aircon', 'status' => 'active']);
$bizSuspended = $insert('businesses', ['slug' => 'paused-ph', 'name' => 'Paused Aircon', 'status' => 'suspended']);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, ?string $ip = null) use ($app, &$ipSeq): Response {
    $ip ??= '10.3.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, [], [], $raw, $ip, Request::cleanRequestId(null)));
};

$tomorrow = (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
$yesterday = (new DateTimeImmutable('yesterday', new DateTimeZone('Asia/Manila')))->format('Y-m-d');

return [
    'public inquiry saves lead tagged with business_id, RA 10173 consent, and audit log' => static function () use ($call, $pdo, $bizActive, $tomorrow): void {
        $res = $call('POST', '/v1/public/businesses/breeze-ph/inquiries', [
            'full_name' => 'Juan Dela Cruz',
            'phone' => '0917 555 1234',
            'email' => 'juan@example.ph',
            'address_line' => '101 Ortigas Ave',
            'barangay' => 'San Antonio',
            'city' => 'Pasig',
            'service_type' => 'cleaning',
            'preferred_date' => $tomorrow,
            'message' => '2 split-type units need general cleaning.',
            'consent_given' => true,
            // Mass-assignment probes that must be ignored
            'business_id' => 9999,
            'status' => 'converted',
            'source' => 'manual',
        ], '203.177.10.5');

        assertSame(201, $res->status);
        $data = $res->body['data'];
        assertSame('breeze-ph', $data['business_slug']);
        assertSame('cleaning', $data['service_type']);
        assertSame('new', $data['status']);

        $row = $pdo->query('SELECT business_id, status, source, consent_given, consent_version, consent_ip FROM inquiries WHERE id = ' . (int) $data['id'])->fetch();
        assertSame($bizActive, (int) $row['business_id'], 'business_id must come from slug');
        assertSame('new', $row['status'], 'status must default to new');
        assertSame('web', $row['source'], 'source must be web');
        assertSame(1, (int) $row['consent_given']);
        assertSame('RA10173-2026-01', $row['consent_version']);
        assertSame('203.177.10.5', $row['consent_ip']);

        $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'inquiry.submitted' AND business_id = {$bizActive}")->fetchColumn();
        assertSame(1, $auditCount);
    },

    'public inquiry requires explicit RA 10173 consent and validates fields' => static function () use ($call, $yesterday): void {
        $res = $call('POST', '/v1/public/businesses/breeze-ph/inquiries', [
            'full_name' => 'A',
            'phone' => '123',
            'email' => 'not-an-email',
            'service_type' => 'plumbing',
            'preferred_date' => $yesterday,
            'consent_given' => false,
        ]);
        assertSame(422, $res->status);
        $fields = $res->body['error']['details']['fields'] ?? [];
        assertTrue(isset($fields['full_name']), 'full_name validated');
        assertTrue(isset($fields['phone']), 'phone validated');
        assertTrue(isset($fields['email']), 'email validated');
        assertTrue(isset($fields['service_type']), 'service_type validated');
        assertTrue(isset($fields['preferred_date']), 'past preferred_date rejected');
        assertTrue(isset($fields['consent_given']), 'consent_given required');
    },

    'public inquiry returns 404 for unknown or suspended businesses' => static function () use ($call, $bizSuspended): void {
        assertTrue($bizSuspended > 0, 'suspended business seeded');
        $payload = ['full_name' => 'Maria Clara', 'phone' => '09171234567', 'consent_given' => true];
        assertSame(404, $call('POST', '/v1/public/businesses/paused-ph/inquiries', $payload)->status);
        assertSame(404, $call('POST', '/v1/public/businesses/no-such-slug/inquiries', $payload)->status);
    },

    'production refuses public inquiries when bot verifier is unconfigured' => static function () use ($pdo): void {
        $prevEnv = getenv('APP_ENV');
        putenv('APP_ENV=production');
        try {
            $prodApp = new App(static fn () => $pdo, dirname(__DIR__), new \App\Security\TurnstileVerifier(''));
            $raw = (string) json_encode([
                'full_name' => 'Maria Clara',
                'phone' => '09171234567',
                'consent_given' => true,
            ]);
            $req = new Request('POST', '/v1/public/businesses/breeze-ph/inquiries', [], [], $raw, '203.177.10.99', Request::cleanRequestId(null));
            $res = $prodApp->handle($req);
            assertSame(503, $res->status);
        } finally {
            putenv($prevEnv === false ? 'APP_ENV' : "APP_ENV={$prevEnv}");
        }
    },

    'cleanup inquiry test db' => static function () use ($db): void {
        dropTestDb($db);
    },
];
