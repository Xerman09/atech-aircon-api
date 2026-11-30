<?php
declare(strict_types=1);

namespace App\Http;

/** JSON response using the standard envelope: { success, data, meta, error }. */
final class Response
{
    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status,
        public array $body,
        public array $headers = [],
        public ?string $rawContent = null,
    ) {
    }

    public static function ok(mixed $data = null, ?array $meta = null, int $status = 200): self
    {
        return new self($status, ['success' => true, 'data' => $data, 'meta' => $meta, 'error' => null]);
    }

    public static function binary(string $bytes, string $contentType, int $status = 200): self
    {
        return new self($status, [], ['Content-Type' => $contentType, 'Cache-Control' => 'public, max-age=86400'], $bytes);
    }

    public static function noContent(): self
    {
        return new self(204, []);
    }

    public static function error(int $status, string $code, string $message, array $details = [], ?string $requestId = null): self
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }
        return new self($status, [
            'success' => false,
            'data' => null,
            'meta' => $requestId !== null ? ['request_id' => $requestId] : null,
            'error' => $error,
        ]);
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->status !== 204) {
            if ($this->rawContent !== null) {
                echo $this->rawContent;
                return;
            }
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($this->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
    }
}
