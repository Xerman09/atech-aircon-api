<?php
declare(strict_types=1);

namespace App\Registration;

/**
 * Rules for a tenant's page address ({slug}.aircon.atech.com and /sites/{slug}).
 * 3-40 chars, lowercase letters/digits/single hyphens, no leading/trailing hyphen, not reserved.
 */
final class SlugPolicy
{
    public const MIN = 3;
    public const MAX = 40;

    /** Names used by the platform's own hosts and routes, or easily confused with official pages. */
    private const RESERVED = [
        'admin', 'administrator', 'api', 'app', 'apps', 'assets', 'atech', 'auth', 'billing', 'blog', 'cdn', 'dashboard',
        'dev', 'docs', 'help', 'login', 'logout', 'mail', 'register', 'root', 'signup', 'sites', 'staging', 'static',
        'status', 'super-admin', 'superadmin', 'support', 'system', 'test', 'uploads', 'www', 'aircon', 'official',
    ];

    /** @return string|null error message, or null when the format is acceptable */
    public static function formatError(string $slug): ?string
    {
        $len = strlen($slug);
        if ($len < self::MIN || $len > self::MAX) {
            return 'Use ' . self::MIN . ' to ' . self::MAX . ' characters.';
        }
        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) !== 1) {
            return 'Use lowercase letters, numbers and single hyphens, without a hyphen at the start or end.';
        }
        if (in_array($slug, self::RESERVED, true) || str_starts_with($slug, 'xn--')) {
            return 'This address is reserved. Please choose another.';
        }
        return null;
    }

    /** Suggests a slug from a business name: "Cool Breeze Aircon, Inc." -> "cool-breeze-aircon-inc". */
    public static function suggest(string $name): string
    {
        // Strip accents by decomposing (n + combining tilde) and dropping combining marks. iconv TRANSLIT is
        // platform dependent (Windows turns "ñ" into "~n"), so it is only a fallback.
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($name, \Normalizer::FORM_D);
            $ascii = is_string($decomposed) ? (string) preg_replace('/\p{Mn}+/u', '', $decomposed) : $name;
        } else {
            $ascii = strtr($name, ['ñ' => 'n', 'Ñ' => 'N', 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
        }
        $slug = strtolower($ascii);
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', $slug);
        $slug = trim($slug, '-');
        return rtrim(substr($slug, 0, self::MAX), '-');
    }
}
