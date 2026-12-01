<?php
declare(strict_types=1);

namespace App\Http;

/** Immutable view of an HTTP request. Header names are lower-cased. */
final class Request
{
    /** @var array<string, string> route parameters filled by the Router */
    public array $params = [];

    /** @var array<string, mixed> per-request attributes set by middleware (auth context, tenant id) */
    public array $attributes = [];

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     * @param array<string, array<string, mixed>> $files
     * @param array<string, mixed> $post
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $headers = [],
        public readonly array $query = [],
        public readonly string $rawBody = '',
        public readonly string $ip = '0.0.0.0',
        public readonly string $requestId = '',
        public readonly array $files = [],
        public readonly array $post = [],
    ) {
    }

    /**
     * The tenant app calls this API from its server (BFF), so REMOTE_ADDR is the app server, not the visitor.
     * The visitor IP in X-Client-IP is trusted only when X-BFF-Secret matches BFF_SHARED_SECRET.
     *
     * @param array<string, string> $headers lower-cased
     */
    public static function resolveIp(string $remoteAddr, array $headers, string $bffSecret): string
    {
        $sent = $headers['x-bff-secret'] ?? '';
        $client = trim($headers['x-client-ip'] ?? '');
        if ($bffSecret !== '' && strlen($bffSecret) >= 32 && $sent !== '' && hash_equals($bffSecret, $sent) && filter_var($client, FILTER_VALIDATE_IP) !== false) {
            return $client;
        }
        return $remoteAddr;
    }

    public static function fromGlobals(string $bffSecret = ''): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $headers[strtolower(str_replace('_', '-', $key))] = (string) $value;
            }
        }
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            '/' . trim($path, '/'),
            $headers,
            $_GET,
            (string) file_get_contents('php://input'),
            self::resolveIp((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), $headers, $bffSecret),
            self::cleanRequestId($headers['x-request-id'] ?? null),
            $_FILES,
            $_POST,
        );
    }

    /** Accept a client X-Request-ID only if it is short and safe; otherwise generate one. */
    public static function cleanRequestId(?string $id): string
    {
        if ($id !== null && preg_match('/^[A-Za-z0-9._-]{8,64}$/', $id) === 1) {
            return $id;
        }
        return bin2hex(random_bytes(16));
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization');
        if ($auth === null || preg_match('/^Bearer\s+([A-Za-z0-9]{32,128})$/', trim($auth), $m) !== 1) {
            return null;
        }
        return $m[1];
    }

    public function userAgent(): ?string
    {
        $ua = $this->header('user-agent');
        return $ua === null ? null : mb_substr($ua, 0, 255);
    }

    /** @return array<string, mixed> decoded JSON object body */
    public function json(): array
    {
        if (trim($this->rawBody) === '') {
            return [];
        }
        $data = json_decode($this->rawBody, true);
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            throw HttpException::badRequest('Request body must be a JSON object.');
        }
        return $data;
    }

    /** @return array<string, mixed> multipart form fields or JSON object body */
    public function formOrJson(): array
    {
        $contentType = strtolower((string) $this->header('content-type'));
        if ($this->post !== [] || str_contains($contentType, 'multipart/form-data')) {
            return $this->post;
        }
        return $this->json();
    }
}
