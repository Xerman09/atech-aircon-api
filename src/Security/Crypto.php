<?php
declare(strict_types=1);

namespace App\Security;

use RuntimeException;

/** AES-256-GCM encryption for sensitive fields at rest (e.g. users.mfa_secret_encrypted). Output: iv(12) | tag(16) | ciphertext. */
final class Crypto
{
    private readonly string $key;

    public function __construct(string $base64Key)
    {
        $key = base64_decode(str_starts_with($base64Key, 'base64:') ? substr($base64Key, 7) : $base64Key, true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('APP_KEY must be 32 random bytes, base64-encoded.');
        }
        $this->key = $key;
    }

    public static function generateKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    public function encrypt(string $plaintext): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException('Encryption failed.');
        }
        return $iv . $tag . $cipher;
    }

    public function decrypt(string $payload): string
    {
        if (strlen($payload) < 28) {
            throw new RuntimeException('Ciphertext is malformed.');
        }
        $plain = openssl_decrypt(substr($payload, 28), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, substr($payload, 0, 12), substr($payload, 12, 16));
        if ($plain === false) {
            throw new RuntimeException('Decryption failed (wrong key or tampered data).');
        }
        return $plain;
    }
}
