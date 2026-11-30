<?php
declare(strict_types=1);

namespace App\Security;

/** Verifies a human-check token (Cloudflare Turnstile) submitted with a public form. */
interface BotVerifier
{
    public function verify(?string $token, string $ip): bool;

    /** True when verification is actually enforced (secret configured). */
    public function enabled(): bool;
}
