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

    public function validate(): void
    {
        if ($this->errors !== []) {
            throw HttpException::validation($this->errors);
        }
    }
}
