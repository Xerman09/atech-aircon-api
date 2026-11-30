<?php
declare(strict_types=1);

namespace App\Http;

use RuntimeException;

/** Thrown anywhere in a request; App turns it into a standard error envelope. */
final class HttpException extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message, $status);
    }

    public static function badRequest(string $message, array $details = []): self
    {
        return new self(400, 'bad_request', $message, $details);
    }

    public static function validation(array $fieldErrors): self
    {
        return new self(422, 'validation_failed', 'The request contains invalid fields.', ['fields' => $fieldErrors]);
    }

    public static function unauthorized(string $message = 'Authentication required.'): self
    {
        return new self(401, 'unauthorized', $message);
    }

    public static function forbidden(string $message = 'You do not have permission to perform this action.'): self
    {
        return new self(403, 'forbidden', $message);
    }

    public static function notFound(string $message = 'Resource not found.'): self
    {
        return new self(404, 'not_found', $message);
    }

    public static function tooManyRequests(int $retryAfter): self
    {
        return new self(429, 'rate_limited', 'Too many requests. Please try again later.', ['retry_after' => $retryAfter]);
    }
}
