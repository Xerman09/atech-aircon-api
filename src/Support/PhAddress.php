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
