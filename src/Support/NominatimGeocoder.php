<?php
declare(strict_types=1);

namespace App\Support;

use Throwable;

/**
 * Reverse geocoding through OpenStreetMap Nominatim (https://nominatim.org). The public server allows at most
 * one request per second and needs an identifying User-Agent (https://operations.osmfoundation.org/policies/nominatim/);
 * GeoController enforces the rate. Point NOMINATIM_URL at a self-hosted instance for heavier use.
 */
final class NominatimGeocoder implements ReverseGeocoder
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $userAgent,
        private readonly int $timeoutSeconds = 6,
    ) {
    }

    public function reverse(float $lat, float $lng): ?array
    {
        $url = rtrim($this->baseUrl, '/') . '/reverse?' . http_build_query([
            'format' => 'jsonv2',
            'lat' => sprintf('%.4F', $lat),
            'lon' => sprintf('%.4F', $lng),
            'zoom' => 18,
            'addressdetails' => 1,
            'accept-language' => 'en',
        ]);
        try {
            $context = stream_context_create(['http' => [
                'method' => 'GET',
                'header' => "User-Agent: {$this->userAgent}\r\nAccept: application/json\r\n",
                'timeout' => $this->timeoutSeconds,
                'ignore_errors' => true,
            ]]);
            $raw = @file_get_contents($url, false, $context);
        } catch (Throwable) {
            return null;
        }
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !is_array($data['address'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($data['address'] as $k => $v) {
            if (is_string($k) && (is_string($v) || is_int($v))) {
                $out[$k] = (string) $v;
            }
        }
        return $out;
    }
}
