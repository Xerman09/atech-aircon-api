<?php
declare(strict_types=1);

namespace App\Support;

use App\Http\HttpException;

/**
 * Whitelist-based payload reader. Only declared fields are read (mass-assignment protection);
 * call validate() to throw a 422 with every field error at once.
 */
final class Input
{
    /** @var array<string, string> */
    private array $errors = [];

    /** @param array<string, mixed> $data */
    public function __construct(private readonly array $data)
    {
    }

    public function string(string $field, bool $required = true, int $max = 255, int $min = 0): ?string
    {
        $value = $this->data[$field] ?? null;
        if ($value === null || (is_string($value) && trim($value) === '')) {
            if ($required) {
                $this->errors[$field] = 'This field is required.';
            }
            return null;
        }
        if (!is_string($value)) {
            $this->errors[$field] = 'Must be a string.';
            return null;
        }
        $value = trim($value);
        $length = mb_strlen($value);
        if ($length > $max || $length < $min) {
            $this->errors[$field] = $length > $max ? "Must be at most {$max} characters." : "Must be at least {$min} characters.";
            return null;
        }
        return $value;
    }

    public function email(string $field, bool $required = true): ?string
    {
        $value = $this->string($field, $required, 191);
        if ($value !== null && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $this->errors[$field] = 'Must be a valid email address.';
            return null;
        }
        return $value === null ? null : strtolower($value);
    }

    public function slug(string $field, bool $required = true): ?string
    {
        $value = $this->string($field, $required, 63);
        if ($value !== null && preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $value) !== 1) {
            $this->errors[$field] = 'Use lowercase letters, numbers and hyphens only.';
            return null;
        }
        return $value;
    }

    /** Raw password: not trimmed, length-checked only. */
    public function password(string $field, int $min = 1, int $max = 256): ?string
    {
        $value = $this->data[$field] ?? null;
        if (!is_string($value) || $value === '') {
            $this->errors[$field] = 'This field is required.';
            return null;
        }
        if (strlen($value) > $max || mb_strlen($value) < $min) {
            $this->errors[$field] = "Must be between {$min} and {$max} characters.";
            return null;
        }
        return $value;
    }

    /** Requires the field to be boolean true (e.g. an unticked-by-default consent checkbox). */
    public function accepted(string $field, string $message = 'You must accept to continue.'): bool
    {
        if (($this->data[$field] ?? null) !== true) {
            $this->errors[$field] = $message;
            return false;
        }
        return true;
    }

    /** @param list<string> $allowed */
    public function oneOf(string $field, array $allowed, ?string $default = null): ?string
    {
        $value = $this->data[$field] ?? null;
        if ($value === null || $value === '') {
            if ($default === null) {
                $this->errors[$field] = 'This field is required.';
            }
            return $default;
        }
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            $this->errors[$field] = 'Choose one of: ' . implode(', ', $allowed) . '.';
            return null;
        }
        return $value;
    }

    /** Philippine-friendly phone: digits with optional +, spaces, hyphens or parentheses; 7 to 15 digits. */
    public function phone(string $field, bool $required = true): ?string
    {
        $value = $this->string($field, $required, 30);
        if ($value === null) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $value) ?? '';
        if (preg_match('/^\+?[\d\s()-]+$/', $value) !== 1 || strlen($digits) < 7 || strlen($digits) > 15) {
            $this->errors[$field] = 'Enter a valid phone number, for example 0917 123 4567.';
            return null;
        }
        return $value;
    }

    public function addError(string $field, string $message): void
    {
        $this->errors[$field] = $message;
    }

    public function hasError(string $field): bool
    {
        return isset($this->errors[$field]);
    }

    public function validate(): void
    {
        if ($this->errors !== []) {
            throw HttpException::validation($this->errors);
        }
    }
}
