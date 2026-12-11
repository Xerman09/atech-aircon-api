<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Philippine address lists (PSGC: province -> city or municipality -> barangays) from data/ph-address.json,
 * built by marketing-site/scripts/build-ph-address.py. Used to check that a sign-up address is a real place
 * and that each part sits inside the one above it. Matching ignores case and extra spaces; the canonical
 * spelling is returned so stored addresses are consistent.
 */
final class PhAddress
{
    /** @var array<string, array<string, list<string>>>|null */
    private static ?array $provinces = null;

    public static ?string $path = null;

    /** @return array<string, array<string, list<string>>> */
    private static function provinces(): array
    {
        if (self::$provinces === null) {
            $file = self::$path ?? dirname(__DIR__, 2) . '/data/ph-address.json';
            $raw = is_file($file) ? file_get_contents($file) : false;
            $json = $raw === false ? null : json_decode($raw, true);
            if (!is_array($json) || !is_array($json['provinces'] ?? null)) {
                throw new \RuntimeException('Philippine address data is missing or unreadable: ' . $file);
            }
            self::$provinces = $json['provinces'];
        }
        return self::$provinces;
    }

    private static function key(string $s): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));
    }

    /** @param iterable<string> $names */
    private static function find(string $name, iterable $names): ?string
    {
        $k = self::key($name);
        foreach ($names as $candidate) {
            if (self::key($candidate) === $k) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Loose key for matching map names to PSGC names: no case, accents, brackets or "City of" style words,
     * so "Las Piñas" matches "City of Las Piñas" and "Cebu City" matches "City of Cebu".
     */
    public static function placeKey(string $s): string
    {
        $s = mb_strtolower($s);
        if (class_exists(\Normalizer::class)) {
            $s = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($s, \Normalizer::FORM_D));
        } else {
            $s = strtr($s, ['ñ' => 'n', 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
        }
        $s = (string) preg_replace('/\([^)]*\)/u', ' ', $s);
        $s = (string) preg_replace('/[^a-z0-9]+/', ' ', $s);
        $s = ' ' . trim($s) . ' ';
        $s = (string) preg_replace('/^ (island garden city of|city of|municipality of|province of|barangay|brgy) /', ' ', $s);
        $s = (string) preg_replace('/ city $/', ' ', $s);
        $s = strtr($s, [' sto ' => ' santo ', ' sta ' => ' santa ', ' gen ' => ' general ']);
        foreach (['uno' => '1', 'dos' => '2', 'tres' => '3', 'i' => '1', 'ii' => '2', 'iii' => '3', 'iv' => '4'] as $w => $n) {
            $s = str_replace(" {$w} ", " {$n} ", $s);
        }
        return trim((string) preg_replace('/\s+/', ' ', $s));
    }

    /**
     * Matches OpenStreetMap address parts (state, city/town, quarter/village/suburb, postcode) to the PSGC lists.
     * Parts that cannot be matched come back as null, so the owner picks them from the lists.
     *
     * @param array<string, string> $osm
     * @return array{province: ?string, city: ?string, barangay: ?string, postal_code: ?string}
     */
    public static function locate(array $osm): array
    {
        $all = self::provinces();
        $postcode = trim($osm['postcode'] ?? '');
        $out = ['province' => null, 'city' => null, 'barangay' => null, 'postal_code' => preg_match('/^\d{4}$/', $postcode) ? $postcode : null];

        $provinceNames = array_filter([$osm['state'] ?? null, $osm['province'] ?? null]);
        $region = self::placeKey($osm['region'] ?? '');
        if ($region === 'metro manila' || $region === 'national capital region' || $region === 'ncr') {
            $provinceNames[] = 'Metro Manila';
        }
        foreach ($provinceNames as $name) {
            $k = self::placeKey($name);
            foreach (array_keys($all) as $p) {
                if (self::placeKey($p) === $k) {
                    $out['province'] = $p;
                    break 2;
                }
            }
        }

        $cityNames = array_filter([$osm['city'] ?? null, $osm['town'] ?? null, $osm['municipality'] ?? null]);
        foreach ($cityNames as $name) {
            $k = self::placeKey($name);
            $hits = [];
            foreach ($out['province'] !== null ? [$out['province']] : array_keys($all) as $p) {
                foreach (array_keys($all[$p]) as $c) {
                    if (self::placeKey($c) === $k) {
                        $hits[] = [$p, $c];
                    }
                }
            }
            if (count($hits) === 1) {
                [$out['province'], $out['city']] = $hits[0];
                break;
            }
        }
        if ($out['city'] === null) {
            return $out;
        }

        $barangayNames = array_filter([
            $osm['quarter'] ?? null, $osm['village'] ?? null, $osm['suburb'] ?? null, $osm['neighbourhood'] ?? null,
            $osm['hamlet'] ?? null, $osm['residential'] ?? null, $osm['city_district'] ?? null,
        ]);
        $barangays = $all[$out['province']][$out['city']];
        foreach ($barangayNames as $name) {
            $k = self::placeKey($name);
            foreach ($barangays as $b) {
                if (self::placeKey($b) === $k) {
                    $out['barangay'] = $b;
                    return $out;
                }
            }
        }
        return $out;
    }

    /**
     * @return array{province: ?string, city: ?string, barangay: ?string, errors: array<string, string>}
     *         canonical names for the parts that matched, and an error per field that did not
     */
    public static function check(string $province, string $city, ?string $barangay): array
    {
        $all = self::provinces();
        $out = ['province' => null, 'city' => null, 'barangay' => null, 'errors' => []];
        $p = self::find($province, array_keys($all));
        if ($p === null) {
            $out['errors']['province'] = 'Choose a province from the list.';
            return $out;
        }
        $out['province'] = $p;
        $c = self::find($city, array_keys($all[$p]));
        if ($c === null) {
            $out['errors']['city'] = "Choose a city or municipality in {$p}.";
            return $out;
        }
        $out['city'] = $c;
        if ($barangay !== null) {
            $b = self::find($barangay, $all[$p][$c]);
            if ($b === null) {
                $out['errors']['barangay'] = "Choose a barangay in {$c}.";
            } else {
                $out['barangay'] = $b;
            }
        }
        return $out;
    }
}
