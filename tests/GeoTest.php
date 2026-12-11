<?php
declare(strict_types=1);

// "Use my current location": GET /v1/public/geo/reverse matches a map point to the PSGC lists.
use App\App;
use App\Http\Request;
use App\Http\Response;
use App\Support\PhAddress;
use App\Support\ReverseGeocoder;

putenv('GEOCODER_PER_SECOND=1000');

$db = freshTestDb();
$pdo = $db['pdo'];
$db['migrator']->up();

/** Test double: returns a canned address and records the point it was asked about. */
$geo = new class implements ReverseGeocoder {
    /** @var array<string, string>|null */
    public ?array $address = null;
    /** @var list<array{float, float}> */
    public array $calls = [];

    public function reverse(float $lat, float $lng): ?array
    {
        $this->calls[] = [$lat, $lng];
        return $this->address;
    }
};
$app = new App(static fn () => $pdo, dirname(__DIR__), null, $geo);
$ip = 0;
$get = static function (string $lat, string $lng, ?string $fixedIp = null) use ($app, &$ip): Response {
    return $app->handle(new Request('GET', '/v1/public/geo/reverse', [], ['lat' => $lat, 'lng' => $lng], '', $fixedIp ?? '10.7.0.' . (++$ip % 250 + 1)));
};
$body = static fn (Response $r): array => $r->body;

return [
    'matches a Metro Manila point to province, city and barangay' => function () use ($get, $geo, $body): void {
        $geo->address = ['quarter' => 'Tumana', 'city' => 'Marikina', 'region' => 'Metro Manila', 'postcode' => '1805', 'country_code' => 'ph'];
        $r = $get('14.658012345', '121.101');
        assertSame(200, $r->status);
        assertSame(['province' => 'Metro Manila', 'city' => 'City of Marikina', 'barangay' => 'Tumana', 'postal_code' => '1805'], $body($r)['data']);
        assertSame([14.658, 121.101], end($geo->calls), 'coordinates are rounded before the lookup');
    },
    'matches a town by province and a village as the barangay' => function () use ($get, $geo, $body): void {
        $geo->address = ['village' => 'Carmay East', 'town' => 'Rosales', 'state' => 'Pangasinan', 'country_code' => 'ph'];
        assertSame(['province' => 'Pangasinan', 'city' => 'Rosales', 'barangay' => 'Carmay East', 'postal_code' => null], $body($get('15.8947', '120.6328'))['data']);
    },
    'finds the province from a unique city name' => function () use ($get, $geo, $body): void {
        $geo->address = ['quarter' => 'Banawa', 'suburb' => 'Guadalupe', 'city' => 'Cebu City', 'region' => 'Central Visayas', 'country_code' => 'ph'];
        $data = $body($get('10.3157', '123.8854'))['data'];
        assertSame('Cebu', $data['province']);
        assertSame('City of Cebu', $data['city']);
        assertTrue(in_array($data['barangay'], ['Banawa', 'Guadalupe'], true), 'barangay matched');
    },
    'leaves unmatched parts empty' => function () use ($get, $geo, $body): void {
        $geo->address = ['city' => 'Atlantis', 'state' => 'Pangasinan', 'country_code' => 'ph'];
        assertSame(['province' => 'Pangasinan', 'city' => null, 'barangay' => null, 'postal_code' => null], $body($get('15.9', '120.6'))['data']);
    },
    'rejects bad and foreign coordinates' => function () use ($get, $geo): void {
        $before = count($geo->calls);
        assertSame(422, $get('abc', '121')->status);
        assertSame(422, $get('35.68', '139.69')->status);
        $geo->address = ['country' => 'Malaysia', 'country_code' => 'my'];
        assertSame(422, $get('5.0', '117.0')->status);
        assertSame($before + 1, count($geo->calls), 'only the in-box point reached the geocoder');
    },
    'reports a failed lookup as unavailable' => function () use ($get, $geo): void {
        $geo->address = null;
        assertSame(503, $get('14.6', '121.0')->status);
    },
    'is rate limited per visitor' => function () use ($get, $geo): void {
        $geo->address = ['city' => 'Marikina', 'region' => 'Metro Manila', 'country_code' => 'ph'];
        for ($i = 0; $i < 10; $i++) {
            assertSame(200, $get('14.6', '121.1', '10.8.0.9')->status);
        }
        assertSame(429, $get('14.6', '121.1', '10.8.0.9')->status);
    },
    'place keys ignore accents and city wording' => function (): void {
        assertSame(PhAddress::placeKey('City of Las Piñas'), PhAddress::placeKey('Las Pinas City'));
        assertSame(PhAddress::placeKey('Sto. Niño'), PhAddress::placeKey('Santo Nino'));
        assertSame(PhAddress::placeKey('Pamplona Tres'), PhAddress::placeKey('Pamplona III'));
    },
];
