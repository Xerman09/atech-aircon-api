<?php
declare(strict_types=1);

namespace App\Mail;

/**
 * Minimal SMTP client (no Composer dependency). Supports implicit TLS ("ssl", port 465),
 * STARTTLS ("tls", port 587) and plain connections ("none", local testing only), with AUTH LOGIN.
 * Certificates are always verified when TLS is used.
 */
final class SmtpMailer implements Mailer
{
    /** @var resource|null */
    private $socket = null;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $encryption,
        private readonly string $username,
        private readonly string $password,
        private readonly string $fromAddress,
        private readonly string $fromName,
        private readonly int $timeoutSeconds = 15,
    ) {
        if (!in_array($encryption, ['ssl', 'tls', 'none'], true)) {
            throw new MailException('MAIL_ENCRYPTION must be ssl, tls or none.');
        }
    }

    public function send(MailMessage $message): void
    {
        $domain = substr((string) strrchr($this->fromAddress, '@'), 1) ?: 'localhost';
        try {
            $this->connect();
            $this->expect(220);
            $this->ehlo($domain);
            if ($this->encryption === 'tls') {
                $this->command('STARTTLS', 220);
                if (stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
                    throw new MailException('Could not start TLS with the mail server.');
                }
                $this->ehlo($domain);
            }
            if ($this->username !== '') {
                $this->command('AUTH LOGIN', 334);
                $this->command(base64_encode($this->username), 334);
                $this->command(base64_encode($this->password), 235, 'Mail server rejected the SMTP username or password.');
            }
            $this->command('MAIL FROM:<' . $this->fromAddress . '>', 250);
            foreach ($message->to as $recipient) {
                $this->command('RCPT TO:<' . $recipient . '>', [250, 251]);
            }
            $this->command('DATA', 354);
            $body = $message->toMime($this->fromAddress, $this->fromName, $domain);
            // Dot-stuffing (RFC 5321 4.5.2), then the terminating "." line.
            $body = preg_replace('/^\./m', '..', $body) ?? $body;
            $this->write($body . "\r\n.\r\n");
            $this->expect(250);
            $this->write("QUIT\r\n");
        } finally {
            if (is_resource($this->socket)) {
                fclose($this->socket);
            }
            $this->socket = null;
        }
    }

    public function driver(): string
    {
        return 'smtp';
    }

    private function connect(): void
    {
        $scheme = $this->encryption === 'ssl' ? 'ssl' : 'tcp';
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $this->host,
        ]]);
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            "{$scheme}://{$this->host}:{$this->port}",
            $errno,
            $errstr,
            $this->timeoutSeconds,
            STREAM_CLIENT_CONNECT,
            $context,
        );
        if ($socket === false) {
            throw new MailException("Could not connect to the mail server ({$this->host}:{$this->port}).");
        }
        stream_set_timeout($socket, $this->timeoutSeconds);
        $this->socket = $socket;
    }

    private function ehlo(string $domain): void
    {
        $this->command('EHLO ' . $domain, 250);
    }

    /** @param int|list<int> $expected */
    private function command(string $line, int|array $expected, ?string $failure = null): void
    {
        $this->write($line . "\r\n");
        $this->expect($expected, $failure);
    }

    private function write(string $data): void
    {
        $remaining = $data;
        while ($remaining !== '') {
            $written = @fwrite($this->socket, $remaining);
            if ($written === false || $written === 0) {
                throw new MailException('Lost the connection to the mail server.');
            }
            $remaining = substr($remaining, $written);
        }
    }

    /** @param int|list<int> $expected */
    private function expect(int|array $expected, ?string $failure = null): void
    {
        $expected = (array) $expected;
        $code = 0;
        $text = '';
        do {
            $line = fgets($this->socket, 1024);
            if ($line === false) {
                throw new MailException('The mail server closed the connection or timed out.');
            }
            $code = (int) substr($line, 0, 3);
            $text = trim(substr($line, 4));
            $more = ($line[3] ?? ' ') === '-';
        } while ($more);

        if (!in_array($code, $expected, true)) {
            // Server text is kept short and stripped of anything but printable ASCII before it is stored or shown.
            $safe = mb_substr(preg_replace('/[^\x20-\x7E]/', '', $text) ?? '', 0, 120);
            throw new MailException($failure ?? "Mail server replied {$code}: {$safe}");
        }
    }
}
