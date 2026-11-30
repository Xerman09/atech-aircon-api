<?php
declare(strict_types=1);

namespace App\Security;

use Throwable;

/**
 * Cloudflare Turnstile server-side check. With no secret configured, verification is skipped only outside
 * production (App refuses to boot registration in production without a secret).
 */
final class TurnstileVerifier implements BotVerifier
{
    private const ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function __construct(private readonly string $secret, private readonly int $timeoutSeconds = 5)
    {
    }

    public function enabled(): bool
    {
        return $this->secret !== '';
    }

    public function verify(?string $token, string $ip): bool
    {
        if (!$this->enabled()) {
            return true;
        }
        if ($token === null || $token === '' || strlen($token) > 2048) {
            return false;
        }
        $body = http_build_query(['secret' => $this->secret, 'response' => $token, 'remoteip' => $ip]);
        try {
            $context = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $body,
                'timeout' => $this->timeoutSeconds,
                'ignore_errors' => true,
            ]]);
            $raw = @file_get_contents(self::ENDPOINT, false, $context);
        } catch (Throwable) {
            return false;
        }
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) && ($data['success'] ?? false) === true;
    }
}
