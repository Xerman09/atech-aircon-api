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

$password = 'StorePass2026!';
$hash = PasswordHasher::hash($password);
$insert = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $cols), implode(', :', $cols)))->execute($row);
    return (int) $pdo->lastInsertId();
};

$bizId = $insert('businesses', [
    'slug' => 'arctic-pro',
    'name' => 'Arctic Pro Aircon',
    'status' => 'active',
    'subscription_plan' => 'pro',
    'city' => 'Makati',
]);
$insert('users', ['business_id' => $bizId, 'role' => 'business_admin', 'full_name' => 'Owner One', 'email' => 'owner@arctic.ph', 'password_hash' => $hash]);
$insert('users', ['business_id' => $bizId, 'role' => 'staff', 'full_name' => 'Tech One', 'email' => 'tech@arctic.ph', 'password_hash' => $hash]);

$ipSeq = 0;
$call = static function (string $method, string $path, ?array $body = null, array $headers = [], array $files = []) use ($app, &$ipSeq): Response {
    $ip = '10.2.0.' . (++$ipSeq % 250 + 1);
    $raw = $body === null ? '' : (string) json_encode($body);
    return $app->handle(new Request($method, $path, array_change_key_case($headers), [], $raw, $ip, Request::cleanRequestId(null), $files));
};

$login = static function (string $email) use ($call, $password): string {
    $res = $call('POST', '/v1/auth/login', ['email' => $email, 'password' => $password, 'business_slug' => 'arctic-pro']);
    assertSame(200, $res->status);
    return (string) $res->body['data']['token'];
};

$adminAuth = ['Authorization' => 'Bearer ' . $login('owner@arctic.ph')];
$staffAuth = ['Authorization' => 'Bearer ' . $login('tech@arctic.ph')];

// Minimal valid 1x1 PNG binary
$validPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
$tempFiles = [];

return [
    'staff cannot update storefront or upload logo (403)' => static function () use ($call, $staffAuth): void {
        assertSame(403, $call('PATCH', '/v1/business/storefront', ['tagline' => 'Blocked'], $staffAuth)->status);
        assertSame(403, $call('POST', '/v1/business/logo', null, $staffAuth)->status);
    },

    'business_admin updates branding, contacts, coverage, service rates, and AC catalog' => static function () use ($call, $adminAuth, $pdo, $bizId): void {
        $payload = [
            'name' => 'Arctic Pro Cooling',
            'phone' => '0917 888 9999',
            'email' => 'care@arctic.ph',
            'address_line' => '45 Ayala Ave',
            'barangay' => 'Bel-Air',
            'city' => 'Makati',
            'province' => 'Metro Manila',
            'primary_color' => '#0F294A',
            'accent_color' => '#0284C7',
            'timezone' => 'Asia/Manila',
            'currency' => 'PHP',
            'tagline' => 'Fast residential and commercial aircon servicing across Metro Manila.',
            'about' => 'Licensed HVAC technicians with transparent pricing.',
            'business_hours' => 'Mon-Sat, 8:00 AM - 6:00 PM',
            'coverage_areas' => [
                ['city' => 'Makati', 'barangays' => ['Bel-Air', 'Poblacion']],
                ['city' => 'Taguig', 'barangays' => ['BGC']],
            ],
            'service_rates' => [
                ['id' => 'clean-split', 'name' => 'Split-Type General Cleaning', 'price' => 1200, 'unit' => 'per unit', 'description' => 'Full chemical wash and filter check'],
            ],
            'ac_catalog' => [
                ['id' => 'daikin-15', 'brand' => 'Daikin', 'model' => 'D-Smart Queen 1.5HP', 'type' => 'Split Type', 'hp' => '1.5 HP', 'inverter' => true, 'price' => 38500, 'description' => 'Inverter split type with free bracket'],
            ],
        ];

        $res = $call('PATCH', '/v1/business/storefront', $payload, $adminAuth);
        assertSame(200, $res->status);
        $data = $res->body['data'];
        assertSame('Arctic Pro Cooling', $data['name']);
        assertSame('#0F294A', $data['primary_color']);
        assertSame(2, count($data['coverage_areas']));
        assertSame(1, count($data['service_rates']));
        assertSame(1200.0, (float) $data['service_rates'][0]['price']);
        assertSame(1, count($data['ac_catalog']));
        assertSame(true, $data['ac_catalog'][0]['inverter']);

        // Public storefront endpoint reflects saved settings
        $pub = $call('GET', '/v1/public/businesses/arctic-pro');
        assertSame(200, $pub->status);
        assertSame('Fast residential and commercial aircon servicing across Metro Manila.', $pub->body['data']['tagline']);
        assertSame(1, count($pub->body['data']['service_rates']));
        assertSame(1, count($pub->body['data']['ac_catalog']));

        $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'business.storefront.updated' AND entity_id = {$bizId}")->fetchColumn();
        assertSame(1, $auditCount);
    },

    'storefront validation rejects invalid colors, timezone, and negative prices' => static function () use ($call, $adminAuth): void {
        $res = $call('PATCH', '/v1/business/storefront', [
            'primary_color' => 'blue',
            'timezone' => 'Mars/Olympus',
            'currency' => 'BTC',
            'service_rates' => [['name' => 'Wash', 'price' => -50]],
        ], $adminAuth);
        assertSame(422, $res->status);
        $fields = $res->body['error']['details']['fields'] ?? [];
        assertTrue(isset($fields['primary_color']), 'invalid color rejected');
        assertTrue(isset($fields['timezone']), 'invalid timezone rejected');
        assertTrue(isset($fields['currency']), 'invalid currency rejected');
        assertTrue(isset($fields['service_rates.0.price']), 'negative price rejected');
    },

    'logo upload validates MIME magic bytes, saves valid PNG, and serves it cleanly' => static function () use ($call, $adminAuth, $validPng, &$tempFiles, $pdo, $bizId): void {
        // Fake PNG containing text should be rejected
        $fakeTmp = tempnam(sys_get_temp_dir(), 'fake-logo-');
        assertTrue($fakeTmp !== false, 'tempnam failed');
        $tempFiles[] = $fakeTmp;
        file_put_contents($fakeTmp, '<?php echo "not a png"; ?>');

        $bad = $call('POST', '/v1/business/logo', null, $adminAuth, [
            'logo' => ['name' => 'evil.png', 'type' => 'image/png', 'tmp_name' => $fakeTmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($fakeTmp)],
        ]);
        assertSame(422, $bad->status, 'fake image must be rejected');

        // Valid PNG succeeds
        $pngTmp = tempnam(sys_get_temp_dir(), 'good-logo-');
        assertTrue($pngTmp !== false, 'tempnam failed');
        $tempFiles[] = $pngTmp;
        file_put_contents($pngTmp, $validPng);

        $ok = $call('POST', '/v1/business/logo', null, $adminAuth, [
            'logo' => ['name' => 'logo.png', 'type' => 'image/png', 'tmp_name' => $pngTmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen((string) $validPng)],
        ]);
        assertSame(200, $ok->status, 'valid PNG should upload');
        $logoPath = (string) $ok->body['data']['logo_path'];
        assertTrue(str_starts_with($logoPath, "/v1/public/uploads/{$bizId}/logo-"), 'logo_path format');

        $served = $call('GET', $logoPath);
        assertSame(200, $served->status, 'uploaded logo should be served');
        assertSame('image/png', $served->headers['Content-Type'] ?? null);
        assertSame($validPng, $served->rawContent);

        $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'business.logo.updated' AND entity_id = {$bizId}")->fetchColumn();
        assertSame(1, $auditCount);
    },

    'cleanup storefront test db and temp files' => static function () use ($db, &$tempFiles): void {
        foreach ($tempFiles as $f) {
            @unlink($f);
        }
        dropTestDb($db);
    },
];
