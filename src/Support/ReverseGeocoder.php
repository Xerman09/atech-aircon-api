<?php
declare(strict_types=1);

namespace App\Support;

/** Turns a map point into an address (OpenStreetMap-style address parts such as state, city, quarter, postcode). */
interface ReverseGeocoder
{
    /** @return array<string, string>|null address parts, or null when the lookup failed */
    public function reverse(float $lat, float $lng): ?array;
}
