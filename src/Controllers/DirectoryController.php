<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Security\RateLimiter;
use App\Support\StorefrontSettings;
use PDO;

/**
 * Public provider directory for the marketing site. Lists only active, non-deleted businesses and
 * exposes only public storefront fields. A business matches a city/barangay if its own address or
 * any entry in settings.coverage_areas ([{ city, barangays: [] }]) matches.
 */
final class DirectoryController
{
    public const MAX_PER_PAGE = 50;
    public const RATE_PER_MINUTE = 120;

    public function __construct(private readonly PDO $pdo, private readonly RateLimiter $limiter)
    {
    }

    /** GET /v1/public/providers?q=&city=&barangay=&page=1&per_page=12 */
    public function index(Request $request): Response
    {
        $this->limiter->hit('directory:' . $request->ip, self::RATE_PER_MINUTE, 60);
        $q = self::filter($request->query['q'] ?? null, 100);
        $city = self::filter($request->query['city'] ?? null, 100);
        $barangay = self::filter($request->query['barangay'] ?? null, 100);
        $page = self::positiveInt($request->query['page'] ?? '1', 'page', 10000);
        $perPage = self::positiveInt($request->query['per_page'] ?? '12', 'per_page', self::MAX_PER_PAGE);

        $where = ["is_deleted = 0", "status = 'active'"];
        $params = [];
        if ($q !== null) {
            $where[] = "name LIKE :q ESCAPE '!'";
            $params['q'] = '%' . self::escapeLike($q) . '%';
        }
        if ($city !== null) {
            $where[] = "(city = :city OR JSON_SEARCH(settings, 'one', :city_json, NULL, '$.coverage_areas[*].city') IS NOT NULL)";
            $params['city'] = $city;
            $params['city_json'] = self::escapeJsonSearch($city);
        }
        if ($barangay !== null) {
            $where[] = "(barangay = :brgy OR JSON_SEARCH(settings, 'one', :brgy_json, NULL, '$.coverage_areas[*].barangays[*]') IS NOT NULL)";
            $params['brgy'] = $barangay;
            $params['brgy_json'] = self::escapeJsonSearch($barangay);
        }
        $whereSql = implode(' AND ', $where);

        $count = $this->pdo->prepare("SELECT COUNT(*) FROM businesses WHERE {$whereSql}");
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $stmt = $this->pdo->prepare(
            "SELECT slug, name, phone, email, barangay, city, province, logo_path, primary_color, accent_color, settings
             FROM businesses WHERE {$whereSql} ORDER BY name ASC, id ASC LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map(static function (array $row): array {
            $settings = json_decode((string) ($row['settings'] ?? ''), true);
            return [
                'slug' => $row['slug'],
                'name' => $row['name'],
                'phone' => $row['phone'],
                'email' => $row['email'],
                'barangay' => $row['barangay'],
                'city' => $row['city'],
                'province' => $row['province'],
                'logo_path' => $row['logo_path'],
                'primary_color' => $row['primary_color'],
                'accent_color' => $row['accent_color'],
                'coverage_areas' => self::coverage(is_array($settings) ? $settings : []),
            ];
        }, $stmt->fetchAll());

        return Response::ok($items, [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => (int) ceil($total / $perPage),
        ]);
    }

    /**
     * GET /v1/public/businesses/{slug} — public storefront profile. Active and pending (still setting up)
     * businesses resolve; suspended, closed, deleted or unknown slugs return 404.
     */
    public function show(Request $request): Response
    {
        $this->limiter->hit('directory:' . $request->ip, self::RATE_PER_MINUTE, 60);
        $stmt = $this->pdo->prepare(
            "SELECT slug, name, status, phone, email, address_line, barangay, city, province, logo_path, primary_color, accent_color, timezone, currency, settings
             FROM businesses WHERE slug = :slug AND is_deleted = 0 AND status IN ('active', 'pending') LIMIT 1"
        );
        $stmt->execute(['slug' => $request->params['slug'] ?? '']);
        $row = $stmt->fetch();
        if ($row === false) {
            throw HttpException::notFound('Business not found.');
        }
        $storefront = StorefrontSettings::fromJson(is_string($row['settings'] ?? null) ? $row['settings'] : null);
        unset($row['settings']);
        $row['tagline'] = $storefront['tagline'];
        $row['about'] = $storefront['about'];
        $row['business_hours'] = $storefront['business_hours'];
        $row['coverage_areas'] = $storefront['coverage_areas'];
        $row['service_rates'] = $storefront['service_rates'];
        $row['ac_catalog'] = $storefront['ac_catalog'];
        return Response::ok($row);
    }

    /** GET /v1/public/providers/locations — cities with their barangays, for the directory's searchable filters. */
    public function locations(Request $request): Response
    {
        $this->limiter->hit('directory:' . $request->ip, self::RATE_PER_MINUTE, 60);
        // Bounded scan of active tenants; replace with a denormalized coverage table if tenants exceed this cap.
        $rows = $this->pdo->query("SELECT city, barangay, settings FROM businesses WHERE is_deleted = 0 AND status = 'active' ORDER BY id LIMIT 5000")->fetchAll();
        $map = [];
        $add = static function (?string $city, ?string $brgy) use (&$map): void {
            $city = $city === null ? '' : trim($city);
            if ($city === '') {
                return;
            }
            $key = mb_strtolower($city);
            $map[$key] ??= ['city' => $city, 'barangays' => []];
            $brgy = $brgy === null ? '' : trim($brgy);
            if ($brgy !== '') {
                $map[$key]['barangays'][mb_strtolower($brgy)] = $brgy;
            }
        };
        foreach ($rows as $row) {
            $add($row['city'], $row['barangay']);
            $settings = json_decode((string) ($row['settings'] ?? ''), true);
            foreach (self::coverage(is_array($settings) ? $settings : []) as $area) {
                $add($area['city'], null);
                foreach ($area['barangays'] as $b) {
                    $add($area['city'], $b);
                }
            }
        }
        $out = array_values(array_map(static function (array $c): array {
            $b = array_values($c['barangays']);
            sort($b, SORT_NATURAL | SORT_FLAG_CASE);
            return ['city' => $c['city'], 'barangays' => $b];
        }, $map));
        usort($out, static fn (array $a, array $b): int => strnatcasecmp($a['city'], $b['city']));
        return Response::ok($out);
    }

    /** @return list<array{city: string, barangays: list<string>}> */
    private static function coverage(array $settings): array
    {
        $areas = $settings['coverage_areas'] ?? [];
        if (!is_array($areas)) {
            return [];
        }
        $out = [];
        foreach ($areas as $area) {
            if (!is_array($area) || !is_string($area['city'] ?? null) || trim($area['city']) === '') {
                continue;
            }
            $barangays = array_values(array_filter($area['barangays'] ?? [], static fn ($b): bool => is_string($b) && trim($b) !== ''));
            $out[] = ['city' => trim($area['city']), 'barangays' => array_map('trim', $barangays)];
        }
        return $out;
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
            throw HttpException::validation(['filter' => "Filters must be at most {$max} characters."]);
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

    /** JSON_SEARCH treats % and _ as wildcards with \ as the default escape. */
    private static function escapeJsonSearch(string $value): string
    {
        $bs = chr(92);
        return str_replace([$bs, '%', '_'], [$bs . $bs, $bs . '%', $bs . '_'], $value);
    }
}
