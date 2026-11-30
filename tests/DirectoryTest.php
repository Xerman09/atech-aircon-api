<?php
declare(strict_types=1);

// Public provider directory tests (GET /v1/public/providers, /v1/public/providers/locations).
use App\App;
use App\Http\Request;
use App\Http\Response;

$db = freshTestDb();
$pdo = $db['pdo'];
$db['migrator']->up();
$app = new App(static fn () => $pdo, dirname(__DIR__));

$biz = static function (array $row) use ($pdo): void {
    $cols = array_keys($row);
    $pdo->prepare(sprintf('INSERT INTO businesses (%s) VALUES (:%s)', implode(', ', $cols), implode(', :', $cols)))->execute($row);
};
$cov = static fn (array $areas): string => (string) json_encode(['coverage_areas' => $areas]);
$biz(['slug' => 'cool-air', 'name' => 'Cool Air Services', 'status' => 'active', 'city' => 'Quezon City', 'barangay' => 'Bagumbayan', 'phone' => '0917 000 0001',
    'settings' => $cov([['city' => 'Marikina', 'barangays' => ['Concepcion Uno', 'Malanday']]])]);
$biz(['slug' => 'frost-co', 'name' => 'Frost Co', 'status' => 'active', 'city' => 'Pasig', 'barangay' => 'Kapitolyo']);
$biz(['slug' => 'polar-100', 'name' => 'Polar 100% Aircon', 'status' => 'active', 'city' => 'Makati', 'barangay' => 'Poblacion']);
$biz(['slug' => 'pending-co', 'name' => 'Pending Cooling', 'status' => 'pending', 'city' => 'Quezon City']);
$biz(['slug' => 'gone-co', 'name' => 'Gone Cooling', 'status' => 'active', 'city' => 'Quezon City', 'is_deleted' => 1]);
for ($i = 1; $i <= 13; $i++) {
    $biz(['slug' => sprintf('bulk-%02d', $i), 'name' => sprintf('Bulk Aircon %02d', $i), 'status' => 'active', 'city' => 'Taguig']);
}

$ip = 0;
$get = static function (string $path, array $query = []) use ($app, &$ip): Response {
    return $app->handle(new Request('GET', $path, [], $query, '', '10.1.0.' . (++$ip % 250 + 1)));
};
$slugs = static fn (Response $r): array => array_column($r->body['data'], 'slug');

return [
    'lists only active, non-deleted businesses with pagination meta' => function () use ($get, $slugs): void {
        $res = $get('/v1/public/providers', ['per_page' => '50']);
        assertSame(200, $res->status);
        $s = $slugs($res);
        assertTrue(in_array('cool-air', $s, true) && !in_array('pending-co', $s, true) && !in_array('gone-co', $s, true), 'wrong visibility');
        assertSame(['page' => 1, 'per_page' => 50, 'total' => 16, 'total_pages' => 1], $res->body['meta']);
    },
    'paginates with a default page size of 12' => function () use ($get, $slugs): void {
        $p1 = $get('/v1/public/providers');
        $p2 = $get('/v1/public/providers', ['page' => '2']);
        assertSame(12, count($p1->body['data']));
        assertSame(4, count($p2->body['data']));
        assertSame([], array_values(array_intersect($slugs($p1), $slugs($p2))), 'pages overlap');
        assertSame(2, $p1->body['meta']['total_pages']);
    },
    'filters by city via address or coverage areas, case-insensitively' => function () use ($get, $slugs): void {
        assertSame(['cool-air'], $slugs($get('/v1/public/providers', ['city' => 'quezon city'])));
        assertSame(['cool-air'], $slugs($get('/v1/public/providers', ['city' => 'Marikina'])));
        assertSame(['frost-co'], $slugs($get('/v1/public/providers', ['city' => 'Pasig'])));
    },
    'filters by barangay including coverage barangays' => function () use ($get, $slugs): void {
        assertSame(['cool-air'], $slugs($get('/v1/public/providers', ['city' => 'Marikina', 'barangay' => 'Malanday'])));
        assertSame(['frost-co'], $slugs($get('/v1/public/providers', ['barangay' => 'Kapitolyo'])));
        assertSame([], $slugs($get('/v1/public/providers', ['city' => 'Pasig', 'barangay' => 'Malanday'])));
    },
    'name search treats % and _ literally' => function () use ($get, $slugs): void {
        assertSame(['polar-100'], $slugs($get('/v1/public/providers', ['q' => '100%'])));
        assertSame(['polar-100'], $slugs($get('/v1/public/providers', ['q' => '%'])), 'literal % should only match names containing %');
        assertSame([], $slugs($get('/v1/public/providers', ['q' => '_'])), 'underscore acted as a wildcard');
        assertSame([], $slugs($get('/v1/public/providers', ['city' => '%'])), 'wildcard city matched');
    },
    'exposes only public fields' => function () use ($get): void {
        $item = $get('/v1/public/providers', ['city' => 'Marikina'])->body['data'][0];
        assertSame(['slug', 'name', 'phone', 'email', 'barangay', 'city', 'province', 'logo_path', 'primary_color', 'accent_color', 'coverage_areas'], array_keys($item));
        assertSame([['city' => 'Marikina', 'barangays' => ['Concepcion Uno', 'Malanday']]], $item['coverage_areas']);
    },
    'rejects invalid pagination and over-long filters with 422' => function () use ($get): void {
        assertSame(422, $get('/v1/public/providers', ['page' => '0'])->status);
        assertSame(422, $get('/v1/public/providers', ['per_page' => '51'])->status);
        assertSame(422, $get('/v1/public/providers', ['page' => 'abc'])->status);
        assertSame(422, $get('/v1/public/providers', ['q' => str_repeat('a', 101)])->status);
        assertSame(200, $get('/v1/public/providers', ['city' => ['array']])->status, 'array filters should be ignored');
    },
    'locations merge address and coverage areas, sorted, active tenants only' => function () use ($get): void {
        $res = $get('/v1/public/providers/locations');
        assertSame(200, $res->status);
        $cities = array_column($res->body['data'], 'city');
        assertSame(['Makati', 'Marikina', 'Pasig', 'Quezon City', 'Taguig'], $cities);
        $byCity = array_column($res->body['data'], 'barangays', 'city');
        assertSame(['Concepcion Uno', 'Malanday'], $byCity['Marikina']);
        assertSame(['Bagumbayan'], $byCity['Quezon City']);
    },
    'public business profile resolves active and pending, hides others' => function () use ($get, $pdo): void {
        $pdo->exec("INSERT INTO businesses (slug, name, status) VALUES ('new-shop', 'New Shop', 'pending'), ('banned-shop', 'Banned Shop', 'suspended')");
        $res = $get('/v1/public/businesses/cool-air');
        assertSame(200, $res->status);
        assertSame('Cool Air Services', $res->body['data']['name']);
        assertSame('active', $res->body['data']['status']);
        assertSame([['city' => 'Marikina', 'barangays' => ['Concepcion Uno', 'Malanday']]], $res->body['data']['coverage_areas']);
        assertTrue(!array_key_exists('settings', $res->body['data']) && !array_key_exists('id', $res->body['data']), 'internal fields leaked');
        assertSame('pending', $get('/v1/public/businesses/new-shop')->body['data']['status']);
        assertSame(404, $get('/v1/public/businesses/banned-shop')->status);
        assertSame(404, $get('/v1/public/businesses/gone-co')->status);
        assertSame(404, $get('/v1/public/businesses/nope')->status);
    },
    'directory is rate limited per IP' => function () use ($app): void {
        $status = 200;
        for ($i = 0; $i <= 120 && $status === 200; $i++) {
            $status = $app->handle(new Request('GET', '/v1/public/providers', [], [], '', '198.51.100.7'))->status;
        }
        assertSame(429, $status);
    },
    'cleanup test database' => function () use ($db): void {
        dropTestDb($db);
    },
];
