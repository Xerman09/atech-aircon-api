<?php
declare(strict_types=1);

namespace App\Auth;

/** Argon2id when the PHP build supports it, bcrypt (cost 12) otherwise. */
final class PasswordHasher
{
    public static function algorithm(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    /** @return array<string, int> */
    private static function options(): array
    {
        return self::algorithm() === PASSWORD_BCRYPT
            ? ['cost' => 12]
            : ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1];
    }

    public static function hash(string $password): string
    {
        return password_hash($password, self::algorithm(), self::options());
    }

    public static function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algorithm(), self::options());
    }

    /** Minimum policy for new passwords: 10+ chars with a letter and a digit. Returns an error message or null. */
    public const MIN_LENGTH = 12;

    /**
     * Sign-up password policy, mirrored by marketing-site PASSWORD_RULES: at least 12 characters with an
     * uppercase letter, a lowercase letter, a number and a symbol, and none of the owner's own words.
     *
     * @param list<?string> $personal the owner's name parts and email; words of 3+ letters may not appear in the password
     */
    public static function policyError(string $password, array $personal = []): ?string
    {
        if (mb_strlen($password) < self::MIN_LENGTH) {
            return 'Password must be at least ' . self::MIN_LENGTH . ' characters.';
        }
        foreach (['/\p{Lu}/u', '/\p{Ll}/u', '/\p{N}/u', '/[^\p{L}\p{N}\s]/u'] as $pattern) {
            if (preg_match($pattern, $password) !== 1) {
                return 'Password must include an uppercase letter, a lowercase letter, a number and a symbol.';
            }
        }
        $lower = mb_strtolower($password);
        foreach ($personal as $value) {
            if ($value === null) {
                continue;
            }
            $value = str_contains($value, '@') ? strstr($value, '@', true) : $value;
            foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($value)) ?: [] as $word) {
                if (mb_strlen($word) >= 3 && str_contains($lower, $word)) {
                    return 'Password must not contain your name or email.';
                }
            }
        }
        return null;
    }
}
