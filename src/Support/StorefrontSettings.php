<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Normalizes and validates the `businesses.settings` JSON payload for tenant storefronts:
 * tagline, about, business_hours, coverage_areas, service_rates, and ac_catalog.
 */
final class StorefrontSettings
{
    public const MAX_COVERAGE_AREAS = 30;
    public const MAX_BARANGAYS_PER_CITY = 50;
    public const MAX_SERVICE_RATES = 50;
    public const MAX_AC_CATALOG = 100;
    public const ALLOWED_UNIT_TYPES = ['Split Type', 'Window Type', 'Floor Mounted', 'Cassette', 'Ducted', 'Portable'];

    /**
     * Read and normalize stored JSON settings into a consistent public structure.
     *
     * @return array{
     *   tagline: string|null,
     *   about: string|null,
     *   business_hours: string|null,
     *   coverage_areas: list<array{city: string, barangays: list<string>}>,
     *   service_rates: list<array{id: string, name: string, price: float, unit: string|null, description: string|null}>,
     *   ac_catalog: list<array{id: string, brand: string, model: string, type: string, hp: string, inverter: bool, price: float, description: string|null}>
     * }
     */
    public static function fromJson(?string $raw): array
    {
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $data = is_array($decoded) ? $decoded : [];

        return [
            'tagline' => self::cleanString($data['tagline'] ?? null, 160),
            'about' => self::cleanString($data['about'] ?? null, 2000),
            'business_hours' => self::cleanString($data['business_hours'] ?? null, 200),
            'coverage_areas' => self::normalizeCoverage($data['coverage_areas'] ?? []),
            'service_rates' => self::normalizeRates($data['service_rates'] ?? []),
            'ac_catalog' => self::normalizeCatalog($data['ac_catalog'] ?? []),
        ];
    }

    /**
     * Validate incoming storefront settings from a PATCH payload, recording errors on $input.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function validatePayload(array $body, Input $input, array $existing): array
    {
        $out = $existing;

        if (array_key_exists('tagline', $body)) {
            $out['tagline'] = $input->string('tagline', false, 160);
        }
        if (array_key_exists('about', $body)) {
            $out['about'] = $input->string('about', false, 2000);
        }
        if (array_key_exists('business_hours', $body)) {
            $out['business_hours'] = $input->string('business_hours', false, 200);
        }

        if (array_key_exists('coverage_areas', $body)) {
            $areas = $body['coverage_areas'];
            if (!is_array($areas) || !array_is_list($areas)) {
                $input->addError('coverage_areas', 'Must be a list of coverage areas.');
            } elseif (count($areas) > self::MAX_COVERAGE_AREAS) {
                $input->addError('coverage_areas', 'At most ' . self::MAX_COVERAGE_AREAS . ' cities are allowed.');
            } else {
                $clean = [];
                foreach ($areas as $i => $area) {
                    if (!is_array($area)) {
                        $input->addError("coverage_areas.{$i}", 'Invalid coverage area entry.');
                        continue;
                    }
                    $city = self::cleanString($area['city'] ?? null, 100);
                    if ($city === null) {
                        $input->addError("coverage_areas.{$i}.city", 'City name is required.');
                        continue;
                    }
                    $rawBrgys = $area['barangays'] ?? [];
                    if (!is_array($rawBrgys)) {
                        $input->addError("coverage_areas.{$i}.barangays", 'Barangays must be a list.');
                        continue;
                    }
                    $brgys = [];
                    foreach ($rawBrgys as $b) {
                        $cb = self::cleanString($b, 100);
                        if ($cb !== null && !in_array($cb, $brgys, true)) {
                            $brgys[] = $cb;
                        }
                        if (count($brgys) >= self::MAX_BARANGAYS_PER_CITY) {
                            break;
                        }
                    }
                    $clean[] = ['city' => $city, 'barangays' => $brgys];
                }
                $out['coverage_areas'] = $clean;
            }
        }

        if (array_key_exists('service_rates', $body)) {
            $rates = $body['service_rates'];
            if (!is_array($rates) || !array_is_list($rates)) {
                $input->addError('service_rates', 'Must be a list of service rates.');
            } elseif (count($rates) > self::MAX_SERVICE_RATES) {
                $input->addError('service_rates', 'At most ' . self::MAX_SERVICE_RATES . ' service rates are allowed.');
            } else {
                $clean = [];
                foreach ($rates as $i => $rate) {
                    if (!is_array($rate)) {
                        $input->addError("service_rates.{$i}", 'Invalid service rate entry.');
                        continue;
                    }
                    $name = self::cleanString($rate['name'] ?? null, 120);
                    if ($name === null) {
                        $input->addError("service_rates.{$i}.name", 'Service name is required.');
                        continue;
                    }
                    $price = self::parsePrice($rate['price'] ?? null);
                    if ($price === null) {
                        $input->addError("service_rates.{$i}.price", 'Price must be a non-negative number.');
                        continue;
                    }
                    $clean[] = [
                        'id' => self::cleanId($rate['id'] ?? null, 'rate-' . ($i + 1)),
                        'name' => $name,
                        'price' => $price,
                        'unit' => self::cleanString($rate['unit'] ?? null, 60),
                        'description' => self::cleanString($rate['description'] ?? null, 300),
                    ];
                }
                $out['service_rates'] = $clean;
            }
        }

        if (array_key_exists('ac_catalog', $body)) {
            $catalog = $body['ac_catalog'];
            if (!is_array($catalog) || !array_is_list($catalog)) {
                $input->addError('ac_catalog', 'Must be a list of AC units.');
            } elseif (count($catalog) > self::MAX_AC_CATALOG) {
                $input->addError('ac_catalog', 'At most ' . self::MAX_AC_CATALOG . ' AC units are allowed.');
            } else {
                $clean = [];
                foreach ($catalog as $i => $item) {
                    if (!is_array($item)) {
                        $input->addError("ac_catalog.{$i}", 'Invalid AC catalog entry.');
                        continue;
                    }
                    $brand = self::cleanString($item['brand'] ?? null, 80);
                    $model = self::cleanString($item['model'] ?? null, 120);
                    $type = self::cleanString($item['type'] ?? null, 40) ?? 'Split Type';
                    $hp = self::cleanString($item['hp'] ?? null, 30);
                    $price = self::parsePrice($item['price'] ?? null);

                    if ($brand === null) {
                        $input->addError("ac_catalog.{$i}.brand", 'Brand is required.');
                    }
                    if ($model === null) {
                        $input->addError("ac_catalog.{$i}.model", 'Model is required.');
                    }
                    if (!in_array($type, self::ALLOWED_UNIT_TYPES, true)) {
                        $input->addError("ac_catalog.{$i}.type", 'Invalid AC unit type.');
                    }
                    if ($hp === null) {
                        $input->addError("ac_catalog.{$i}.hp", 'Horsepower (HP) is required.');
                    }
                    if ($price === null) {
                        $input->addError("ac_catalog.{$i}.price", 'Price must be a non-negative number.');
                    }
                    if ($brand === null || $model === null || $hp === null || $price === null || !in_array($type, self::ALLOWED_UNIT_TYPES, true)) {
                        continue;
                    }
                    $clean[] = [
                        'id' => self::cleanId($item['id'] ?? null, 'unit-' . ($i + 1)),
                        'brand' => $brand,
                        'model' => $model,
                        'type' => $type,
                        'hp' => $hp,
                        'inverter' => (bool) ($item['inverter'] ?? false),
                        'price' => $price,
                        'description' => self::cleanString($item['description'] ?? null, 300),
                    ];
                }
                $out['ac_catalog'] = $clean;
            }
        }

        return $out;
    }

    /** @return list<array{city: string, barangays: list<string>}> */
    public static function normalizeCoverage(mixed $areas): array
    {
        if (!is_array($areas)) {
            return [];
        }
        $out = [];
        foreach ($areas as $area) {
            if (!is_array($area)) {
                continue;
            }
            $city = self::cleanString($area['city'] ?? null, 100);
            if ($city === null) {
                continue;
            }
            $barangays = [];
            foreach ((is_array($area['barangays'] ?? null) ? $area['barangays'] : []) as $b) {
                $cb = self::cleanString($b, 100);
                if ($cb !== null) {
                    $barangays[] = $cb;
                }
            }
            $out[] = ['city' => $city, 'barangays' => $barangays];
        }
        return $out;
    }

    /** @return list<array{id: string, name: string, price: float, unit: string|null, description: string|null}> */
    private static function normalizeRates(mixed $rates): array
    {
        if (!is_array($rates)) {
            return [];
        }
        $out = [];
        foreach ($rates as $i => $rate) {
            if (!is_array($rate)) {
                continue;
            }
            $name = self::cleanString($rate['name'] ?? null, 120);
            $price = self::parsePrice($rate['price'] ?? null);
            if ($name === null || $price === null) {
                continue;
            }
            $out[] = [
                'id' => self::cleanId($rate['id'] ?? null, 'rate-' . ($i + 1)),
                'name' => $name,
                'price' => $price,
                'unit' => self::cleanString($rate['unit'] ?? null, 60),
                'description' => self::cleanString($rate['description'] ?? null, 300),
            ];
        }
        return $out;
    }

    /** @return list<array{id: string, brand: string, model: string, type: string, hp: string, inverter: bool, price: float, description: string|null}> */
    private static function normalizeCatalog(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $i => $item) {
            if (!is_array($item)) {
                continue;
            }
            $brand = self::cleanString($item['brand'] ?? null, 80);
            $model = self::cleanString($item['model'] ?? null, 120);
            $hp = self::cleanString($item['hp'] ?? null, 30);
            $price = self::parsePrice($item['price'] ?? null);
            $type = self::cleanString($item['type'] ?? null, 40) ?? 'Split Type';
            if ($brand === null || $model === null || $hp === null || $price === null) {
                continue;
            }
            $out[] = [
                'id' => self::cleanId($item['id'] ?? null, 'unit-' . ($i + 1)),
                'brand' => $brand,
                'model' => $model,
                'type' => in_array($type, self::ALLOWED_UNIT_TYPES, true) ? $type : 'Split Type',
                'hp' => $hp,
                'inverter' => (bool) ($item['inverter'] ?? false),
                'price' => $price,
                'description' => self::cleanString($item['description'] ?? null, 300),
            ];
        }
        return $out;
    }

    private static function cleanString(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        return mb_substr($trimmed, 0, $max);
    }

    private static function cleanId(mixed $value, string $fallback): string
    {
        if (is_string($value) && preg_match('/^[a-zA-Z0-9_-]{1,40}$/', $value) === 1) {
            return $value;
        }
        return $fallback;
    }

    private static function parsePrice(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $num = (float) $value;
        } elseif (is_string($value) && is_numeric(trim($value))) {
            $num = (float) trim($value);
        } else {
            return null;
        }
        if (!is_finite($num) || $num < 0 || $num > 99_999_999.99) {
            return null;
        }
        return round($num, 2);
    }
}
