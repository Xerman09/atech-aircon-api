<?php
declare(strict_types=1);

// Business registration & slug availability (POST /v1/public/register, GET /v1/public/slugs/{slug}).
use App\App;
use App\Audit\AuditLogger;
use App\Http\Request;
use App\Http\Response;
use App\Registration\SlugPolicy;
use App\Security\BotVerifier;

// Pin the production default regardless of a developer's local .env (real env vars win over .env).
putenv('RATE_LIMIT_REGISTER_PER_HOUR=5');

$db = freshTestDb();
$pdo = $db['pdo'];
$db['migrator']->up();

/** Test double: accepts only the token "human". */
$bot = new class implements BotVerifier {
    public bool $on = true;

    public function verify(?string $token, string $ip): bool
    {
        return !$this->on || $token === 'human';
    }

    public function enabled(): bool
    {
        return $this->on;
    }
};
$app = new App(static fn () => $pdo, dirname(__DIR__), $bot);
$pdo->exec("INSERT INTO businesses (slug, name, status) VALUES ('taken-co', 'Taken Co', 'active')");
$pdo->exec("INSERT INTO businesses (slug, name, status, is_deleted) VALUES ('ghost-co', 'Ghost Co', 'closed', 1)");

$ip = 0;
$post = static function (array $body, ?string $fixedIp = null) use ($app, &$ip): Response {
    return $app->handle(new Request('POST', '/v1/public/register', ['content-type' => 'application/json'], [], (string) json_encode($body), $fixedIp ?? '10.2.0.' . (++$ip % 250 + 1)));
};
$get = static fn (string $slug): Response => $app->handle(new Request('GET', '/v1/public/slugs/' . $slug, [], [], '', '10.3.0.1'));
$valid = static fn (array $over = []): array => $over + [
    'business_name' => 'Cool Breeze Aircon Services',
    'slug' => 'cool-breeze',
    'owner_name' => 'Maria Santos',
    'email' => 'Maria@CoolBreeze.test',
    'phone' => '0917 123 4567',
    'password' => 'Aircon#2026Pass',
    'city' => 'Marikina',
    'barangay' => 'Malanday',
    'plan' => 'starter',
    'accept_terms' => true,
    'bot_token' => 'human',
];

return [
    'slug policy enforces format and reserved names' => function (): void {
        assertSame(null, SlugPolicy::formatError('cool-breeze-2'));
        foreach (['ab', 'Cool', '-cool', 'cool-', 'cool--air', 'cool_air', str_repeat('a', 41), 'admin', 'www', 'super-admin', 'xn--abc'] as $bad) {
            assertTrue(SlugPolicy::formatError($bad) !== null, "accepted {$bad}");
        }
        assertSame('cool-breeze-aircon-inc', SlugPolicy::suggest('Cool Breeze Aircon, Inc.'));
        assertSame('pinas-aircon', SlugPolicy::suggest('  Piñas  Aircon!! '));
    },
    'slug check reports available, taken, reserved and soft-deleted' => function () use ($get): void {
        assertSame(['slug' => 'fresh-air', 'available' => true, 'reason' => null], $get('fresh-air')->body['data']);
        assertSame(false, $get('taken-co')->body['data']['available']);
        assertSame(false, $get('ghost-co')->body['data']['available'], 'soft-deleted slug must stay reserved');
        assertSame(false, $get('admin')->body['data']['available']);
        assertSame(false, $get('Bad_Slug')->body['data']['available']);
    },
    'registers a pending business with its first admin' => function () use ($post, $valid, $pdo): void {
        $res = $post($valid());
        assertSame(201, $res->status);
        $d = $res->body['data'];
        assertSame('cool-breeze', $d['business']['slug']);
        assertSame('pending', $d['business']['status']);
        assertSame('/sites/cool-breeze/admin/login', $d['login_path']);
        assertSame('maria@coolbreeze.test', $d['owner']['email'], 'email should be normalised');
        $row = $pdo->query("SELECT b.status, b.subscription_plan, b.city, u.role, u.password_hash, u.terms_version, u.terms_accepted_at, u.created_by, u.id FROM businesses b JOIN users u ON u.business_id = b.id WHERE b.slug = 'cool-breeze'")->fetch();
        assertSame('pending', $row['status']);
        assertSame('starter', $row['subscription_plan']);
        assertSame('business_admin', $row['role']);
        assertTrue(str_starts_with((string) $row['password_hash'], '$argon2id$') || str_starts_with((string) $row['password_hash'], '$2y$'), 'password not hashed');
        assertSame('2026-11-30', $row['terms_version']);
        assertTrue($row['terms_accepted_at'] !== null, 'consent time not recorded');
        assertSame($row['id'], $row['created_by']);
    },
    'new owner can sign in to the pending workspace' => function () use ($app): void {
        $res = $app->handle(new Request('POST', '/v1/auth/login', [], [], (string) json_encode(['email' => 'maria@coolbreeze.test', 'password' => 'Aircon#2026Pass', 'business_slug' => 'cool-breeze']), '10.4.0.1'));
        assertSame(200, $res->status);
        assertSame('business_admin', $res->body['data']['user']['role']);
        assertSame('pending', $res->body['data']['user']['business']['status']);
    },
    'pending businesses stay out of the public directory' => function () use ($app): void {
        $res = $app->handle(new Request('GET', '/v1/public/providers', [], ['q' => 'Cool Breeze'], '', '10.5.0.1'));
        assertSame(0, $res->body['meta']['total']);
    },
    'rejects a taken slug with 409 and a field error' => function () use ($post, $valid): void {
        $res = $post($valid(['slug' => 'taken-co', 'email' => 'other@x.test']));
        assertSame(409, $res->status);
        assertSame('slug_taken', $res->body['error']['code']);
        assertTrue(isset($res->body['error']['details']['fields']['slug']), 'missing slug field error');
    },
    'saves the full business address' => function () use ($post, $valid, $pdo): void {
        $res = $post($valid(['slug' => 'rosales-cool', 'email' => 'addr@x.test', 'address_line' => '  12 Rizal St., Purok 3 ', 'barangay' => 'Carmen West', 'city' => 'Rosales', 'province' => '  pangasinan ', 'postal_code' => '2441']));
        assertSame(201, $res->status, json_encode($res->body));
        $row = $pdo->query("SELECT address_line, barangay, city, province, postal_code FROM businesses WHERE slug = 'rosales-cool'")->fetch();
        assertSame(['address_line' => '12 Rizal St., Purok 3', 'barangay' => 'Carmen West', 'city' => 'Rosales', 'province' => 'Pangasinan', 'postal_code' => '2441'], $row);
    },
    'rejects an unknown province and a bad postal code' => function () use ($post, $valid): void {
        $res = $post($valid(['slug' => 'bad-addr', 'email' => 'bad-addr@x.test', 'province' => 'Atlantis', 'postal_code' => '24A1']));
        assertSame(422, $res->status);
        $fields = $res->body['error']['details']['fields'];
        assertSame('Choose a province from the list.', $fields['province']);
        assertSame('Enter the 4-digit postal code.', $fields['postal_code']);
    },
    'rejects a city outside the province and a barangay outside the city' => function () use ($post, $valid): void {
        $res = $post($valid(['slug' => 'wrong-town', 'email' => 'wrong-town@x.test', 'province' => 'Pangasinan', 'city' => 'City of Marikina', 'barangay' => 'Malanday']));
        assertSame(422, $res->status);
        assertSame('Choose a city or municipality in Pangasinan.', $res->body['error']['details']['fields']['city']);
        $res = $post($valid(['slug' => 'wrong-brgy', 'email' => 'wrong-brgy@x.test', 'province' => 'Pangasinan', 'city' => 'Rosales', 'barangay' => 'Malanday']));
        assertSame(422, $res->status);
        assertSame('Choose a barangay in Rosales.', $res->body['error']['details']['fields']['barangay']);
    },
    'stores the official spelling of a matched place' => function () use ($post, $valid, $pdo): void {
        $res = $post($valid(['slug' => 'cebu-cool', 'email' => 'cebu@x.test', 'province' => 'cebu', 'city' => 'city of  cebu', 'barangay' => 'LAHUG']));
        assertSame(201, $res->status, json_encode($res->body));
        $row = $pdo->query("SELECT barangay, city, province FROM businesses WHERE slug = 'cebu-cool'")->fetch();
        assertSame(['barangay' => 'Lahug', 'city' => 'City of Cebu', 'province' => 'Cebu'], $row);
    },
    'address data covers every province, Manila districts and big cities' => function (): void {
        $json = json_decode((string) file_get_contents(dirname(__DIR__) . '/data/ph-address.json'), true);
        $names = array_keys($json['provinces']);
        sort($names);
        $all = \App\Support\PhProvinces::ALL;
        sort($all);
        assertSame($all, $names);
        assertSame([], \App\Support\PhAddress::check('Metro Manila', 'City of Manila', 'Barangay 1')['errors']);
        assertSame([], \App\Support\PhAddress::check('Benguet', 'City of Baguio', null)['errors']);
        assertSame([], \App\Support\PhAddress::check('Davao del Sur', 'City of Davao', null)['errors']);
        assertSame('City of Las Piñas', \App\Support\PhAddress::check('Metro Manila', 'city of las piñas', null)['city']);
        assertSame(false, str_contains((string) file_get_contents(dirname(__DIR__) . '/data/ph-address.json'), 'Ã'), 'garbled ñ in place names');
    },
    'saves the owner name in parts and builds the full name' => function () use ($post, $valid, $pdo): void {
        $body = $valid(['slug' => 'name-parts', 'email' => 'parts@x.test', 'owner_first_name' => ' Juan ', 'owner_middle_name' => 'Santos', 'owner_last_name' => 'Dela Cruz', 'owner_suffix' => 'Jr.']);
        unset($body['owner_name']);
        $res = $post($body);
        assertSame(201, $res->status, json_encode($res->body));
        $row = $pdo->query("SELECT full_name, first_name, middle_name, last_name, name_suffix FROM users WHERE email = 'parts@x.test'")->fetch();
        assertSame(['full_name' => 'Juan Santos Dela Cruz Jr.', 'first_name' => 'Juan', 'middle_name' => 'Santos', 'last_name' => 'Dela Cruz', 'name_suffix' => 'Jr.'], $row);
    },
    'rejects a password with the owner name or email in it' => function () use ($post, $valid): void {
        foreach (['Santos#2026Pass', 'xMARIA#2026Pass'] as $pw) {
            $res = $post($valid(['slug' => 'mine-pw', 'email' => 'maria@coolbreeze.test', 'password' => $pw]));
            assertSame(422, $res->status, $pw);
            assertSame('Password must not contain your name or email.', $res->body['error']['details']['fields']['password'], $pw);
        }
        $res = $post($valid(['slug' => 'weak-pw', 'password' => 'aircon2026pass']));
        assertSame('Password must include an uppercase letter, a lowercase letter, a number and a symbol.', $res->body['error']['details']['fields']['password']);
    },
    'rejects missing or invalid name parts' => function () use ($post, $valid): void {
        $body = $valid(['slug' => 'bad-parts', 'email' => 'bad-parts@x.test', 'owner_first_name' => 'Juan2', 'owner_last_name' => '', 'owner_suffix' => 'Esq.']);
        unset($body['owner_name']);
        $res = $post($body);
        assertSame(422, $res->status);
        $fields = $res->body['error']['details']['fields'];
        assertSame('Use letters, spaces, hyphens, apostrophes and periods only.', $fields['owner_first_name']);
        assertSame('This field is required.', $fields['owner_last_name']);
        assertSame('Choose a suffix from the list.', $fields['owner_suffix']);
    },
    'province list has 82 provinces plus Metro Manila' => function (): void {
        assertSame(83, count(\App\Support\PhProvinces::ALL));
        assertSame(83, count(array_unique(\App\Support\PhProvinces::ALL)));
        assertSame('Metro Manila', \App\Support\PhProvinces::canonical('metro  manila'));
        assertSame(null, \App\Support\PhProvinces::canonical('Manila'));
    },
    'validates every field and reports all errors at once' => function () use ($post): void {
        $res = $post(['business_name' => 'X', 'slug' => 'Bad Slug', 'email' => 'nope', 'phone' => '12', 'password' => 'short', 'plan' => 'platinum', 'accept_terms' => 'yes']);
        assertSame(422, $res->status);
        $fields = array_keys($res->body['error']['details']['fields']);
        sort($fields);
        assertSame(['accept_terms', 'business_name', 'city', 'email', 'owner_name', 'password', 'phone', 'plan', 'slug'], $fields);
    },
    'consent must be an explicit true' => function () use ($post, $valid): void {
        foreach ([false, 'true', 1, null] as $v) {
            $res = $post($valid(['slug' => 'consent-test', 'accept_terms' => $v]));
            assertSame(422, $res->status, 'accepted ' . var_export($v, true));
        }
    },
    'ignores client attempts to set status, role or business id' => function () use ($post, $valid, $pdo): void {
        $res = $post($valid(['slug' => 'sneaky-air', 'email' => 'sneaky@x.test', 'status' => 'active', 'role' => 'super_admin', 'business_id' => 1, 'subscription_status' => 'active']));
        assertSame(201, $res->status);
        $row = $pdo->query("SELECT b.status, b.subscription_status, u.role FROM businesses b JOIN users u ON u.business_id = b.id WHERE b.slug = 'sneaky-air'")->fetch();
        assertSame(['status' => 'pending', 'subscription_status' => 'trialing', 'role' => 'business_admin'], $row);
    },
    'rejects requests that fail the bot check' => function () use ($post, $valid, $pdo): void {
        $res = $post($valid(['slug' => 'robot-air', 'bot_token' => 'robot']));
        assertSame(400, $res->status);
        assertSame('bot_check_failed', $res->body['error']['code']);
        assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM businesses WHERE slug = 'robot-air'")->fetchColumn());
    },
    'registration is rate limited to 5 per hour per IP' => function () use ($post): void {
        $statuses = [];
        for ($i = 0; $i < 6; $i++) {
            $statuses[] = $post(['business_name' => 'X'], '203.0.113.50')->status;
        }
        assertSame([422, 422, 422, 422, 422, 429], $statuses);
    },
    'registration is audited and the chain stays valid' => function () use ($pdo): void {
        $count = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'business.registered'")->fetchColumn();
        assertSame(5, $count, 'one entry per successful sign-up above (cool-breeze, rosales-cool, cebu-cool, name-parts, the logo sign-up)');
        assertSame(null, (new AuditLogger($pdo))->verifyChain());
    },
    'production refuses registration without a bot secret' => function () use ($pdo, $valid): void {
        putenv('APP_ENV=production');
        $off = new class implements BotVerifier {
            public function verify(?string $token, string $ip): bool
            {
                return true;
            }

            public function enabled(): bool
            {
                return false;
            }
        };
        try {
            $res = (new App(static fn () => $pdo, dirname(__DIR__), $off))->handle(new Request('POST', '/v1/public/register', [], [], (string) json_encode($valid(['slug' => 'prod-air'])), '10.6.0.1'));
        } finally {
            putenv('APP_ENV');
        }
        assertSame(503, $res->status);
    },
    'registers a business with a valid PNG logo via multipart form and rejects fake logos' => function () use ($app, $pdo, $valid): void {
        $fakeTmp = tempnam(sys_get_temp_dir(), 'reg-fake-');
        $pngTmp = tempnam(sys_get_temp_dir(), 'reg-png-');
        assertTrue($fakeTmp !== false && $pngTmp !== false, 'tempnam failed');
        file_put_contents($fakeTmp, '<?php echo "evil"; ?>');
        $pngBytes = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        file_put_contents($pngTmp, $pngBytes);

        try {
            $postFields = $valid(['slug' => 'logo-bad', 'email' => 'badlogo@x.test', 'accept_terms' => 'true']);
            $badRes = $app->handle(new Request(
                'POST',
                '/v1/public/register',
                ['content-type' => 'multipart/form-data; boundary=---test'],
                [],
                '',
                '10.7.0.1',
                'req-logo-bad-01',
                ['logo' => ['name' => 'evil.png', 'type' => 'image/png', 'tmp_name' => $fakeTmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($fakeTmp)]],
                $postFields,
            ));
            assertSame(422, $badRes->status);
            assertTrue(isset($badRes->body['error']['details']['fields']['logo']), 'fake logo must fail validation');
            assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM businesses WHERE slug = 'logo-bad'")->fetchColumn());

            $okFields = $valid(['slug' => 'logo-ok-co', 'email' => 'oklogo@x.test', 'accept_terms' => 'true']);
            $okRes = $app->handle(new Request(
                'POST',
                '/v1/public/register',
                ['content-type' => 'multipart/form-data; boundary=---test'],
                [],
                '',
                '10.7.0.2',
                'req-logo-ok-01',
                ['logo' => ['name' => 'shop.png', 'type' => 'image/png', 'tmp_name' => $pngTmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($pngBytes)]],
                $okFields,
            ));
            assertSame(201, $okRes->status);
            $logoPath = $okRes->body['data']['business']['logo_path'] ?? null;
            assertTrue(is_string($logoPath) && str_starts_with($logoPath, '/v1/public/uploads/'), 'logo_path returned');
            $serveRes = $app->handle(new Request('GET', (string) $logoPath, [], [], '', '10.7.0.3'));
            assertSame(200, $serveRes->status);
            assertSame($pngBytes, $serveRes->rawContent);
            $savedFile = dirname(__DIR__) . '/storage/uploads/' . (int) $okRes->body['data']['business']['id'] . '/' . basename((string) $logoPath);
            if (is_file($savedFile)) {
                @unlink($savedFile);
            }
        } finally {
            @unlink($fakeTmp);
            @unlink($pngTmp);
        }
    },
    'migration 003 rolls back cleanly' => function () use ($db): void {
        assertSame(['007', '006', '005', '004', '003'], $db['migrator']->down(5));
        $cols = $db['pdo']->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME LIKE 'terms_%'")->fetchColumn();
        assertSame(0, (int) $cols);
        assertSame(['003', '004', '005', '006', '007'], $db['migrator']->up());
    },
    'cleanup test database' => function () use ($db): void {
        dropTestDb($db);
    },
];
