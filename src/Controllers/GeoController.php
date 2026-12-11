<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Security\RateLimiter;
use App\Support\PhAddress;
use App\Support\ReverseGeocoder;

/**
 * "Use my current location" on the sign-up form. The browser sends its position here (never straight to a
 * third party); we look up the address and match it to the PSGC lists. Coordinates are rounded to about
 * 10 metres, used once and never stored or logged.
 */
final class GeoController
{
    public const RATE_PER_MINUTE = 10;

    /** Rough bounding box of the Philippines. */
    private const LAT_MIN = 4.2;
    private const LAT_MAX = 21.3;
    private const LNG_MIN = 116.0;
    private const LNG_MAX = 127.0;

    public function __construct(
        private readonly ReverseGeocoder $geocoder,
        private readonly RateLimiter $limiter,
        private readonly int $globalPerSecond = 1,
    ) {
    }

    /** GET /v1/public/geo/reverse?lat=&lng= */
    public function reverse(Request $request): Response
    {
        $this->limiter->hit('geo:' . $request->ip, self::RATE_PER_MINUTE, 60);
        $lat = self::coordinate($request->query['lat'] ?? null);
        $lng = self::coordinate($request->query['lng'] ?? null);
        if ($lat === null || $lng === null) {
            throw HttpException::validation(['location' => 'Send a valid latitude and longitude.']);
        }
        if ($lat < self::LAT_MIN || $lat > self::LAT_MAX || $lng < self::LNG_MIN || $lng > self::LNG_MAX) {
            throw HttpException::validation(['location' => 'This location is outside the Philippines. Choose your address from the lists.']);
        }
        // Shared budget for the upstream geocoder (Nominatim allows one request per second).
        $this->limiter->hit('geo:upstream', $this->globalPerSecond, 1);

        $address = $this->geocoder->reverse(round($lat, 4), round($lng, 4));
        if ($address === null) {
            return Response::error(503, 'geocoder_unavailable', 'We could not look up your address right now. Choose it from the lists instead.', [], $request->requestId ?: null);
        }
        if (strtolower($address['country_code'] ?? 'ph') !== 'ph') {
            throw HttpException::validation(['location' => 'This location is outside the Philippines. Choose your address from the lists.']);
        }
        return Response::ok(PhAddress::locate($address));
    }

    private static function coordinate(mixed $raw): ?float
    {
        if (!is_string($raw) || !preg_match('/^-?\d{1,3}(\.\d{1,10})?$/', $raw)) {
            return null;
        }
        return (float) $raw;
    }
}
