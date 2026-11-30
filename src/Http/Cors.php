<?php
declare(strict_types=1);

namespace App\Http;

/** CORS policy: exact origins plus allowed host suffixes (e.g. .vercel.app, .aircon.atech.com). */
final class Cors
{
    /**
     * @param list<string> $origins exact origins, e.g. https://aircon-atech.vercel.app
     * @param list<string> $suffixes host suffixes starting with '.', matched over HTTPS only
     */
    public function __construct(private readonly array $origins, private readonly array $suffixes)
    {
    }

    public static function fromCsv(string $origins, string $suffixes): self
    {
        $split = static fn (string $csv): array => array_values(array_filter(array_map('trim', explode(',', $csv))));
        return new self($split($origins), $split($suffixes));
    }

    public function isAllowed(?string $origin): bool
    {
        if ($origin === null || $origin === '') {
            return false;
        }
        if (in_array($origin, $this->origins, true)) {
            return true;
        }
        $parts = parse_url($origin);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host']) || isset($parts['path']) || isset($parts['user'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        foreach ($this->suffixes as $suffix) {
            $suffix = strtolower($suffix);
            if (str_starts_with($suffix, '.') && str_ends_with($host, $suffix) && strlen($host) > strlen($suffix)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, string> */
    public function headersFor(?string $origin, bool $preflight): array
    {
        if (!$this->isAllowed($origin)) {
            return ['Vary' => 'Origin'];
        }
        $headers = [
            'Access-Control-Allow-Origin' => (string) $origin,
            'Vary' => 'Origin',
            'Access-Control-Expose-Headers' => 'X-Request-ID, Retry-After',
        ];
        if ($preflight) {
            $headers['Access-Control-Allow-Methods'] = 'GET, POST, PUT, PATCH, DELETE, OPTIONS';
            $headers['Access-Control-Allow-Headers'] = 'Authorization, Content-Type, Idempotency-Key, X-Request-ID, X-Business-Id';
            $headers['Access-Control-Max-Age'] = '600';
        }
        return $headers;
    }
}
