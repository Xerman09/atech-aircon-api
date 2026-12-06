<?php
declare(strict_types=1);

namespace App\Mail;

use InvalidArgumentException;

/** One outgoing email with a plain-text and an HTML body. Addresses are validated; header values cannot carry line breaks. */
final class MailMessage
{
    /** @var list<string> */
    public readonly array $to;

    /** @param list<string> $to */
    public function __construct(
        array $to,
        public readonly string $subject,
        public readonly string $text,
        public readonly string $html,
        public readonly ?string $replyTo = null,
    ) {
        $clean = [];
        foreach ($to as $address) {
            $address = strtolower(trim($address));
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException('Invalid recipient address.');
            }
            $clean[$address] = true;
        }
        if ($clean === []) {
            throw new InvalidArgumentException('A message needs at least one recipient.');
        }
        if ($replyTo !== null && filter_var($replyTo, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Invalid reply-to address.');
        }
        if (preg_match('/[\r\n]/', $subject) === 1) {
            throw new InvalidArgumentException('Subject cannot contain line breaks.');
        }
        $this->to = array_keys($clean);
    }

    /**
     * RFC 5322 message (headers + MIME multipart/alternative body) with CRLF line endings.
     * Bodies are base64 so any UTF-8 text (for example the peso sign) survives 7-bit transports.
     */
    public function toMime(string $fromAddress, string $fromName, string $messageIdDomain): string
    {
        $boundary = 'b_' . bin2hex(random_bytes(12));
        $headers = [
            'Date: ' . date(DATE_RFC2822),
            'From: ' . self::encodeHeader($fromName) . ' <' . $fromAddress . '>',
            'To: ' . implode(', ', $this->to),
            'Subject: ' . self::encodeHeader($this->subject),
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $messageIdDomain . '>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            'Auto-Submitted: auto-generated',
        ];
        if ($this->replyTo !== null) {
            $headers[] = 'Reply-To: ' . $this->replyTo;
        }
        $part = static fn (string $type, string $body): string => "--{$boundary}\r\n"
            . "Content-Type: {$type}; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . rtrim(chunk_split(base64_encode($body), 76, "\r\n")) . "\r\n";

        return implode("\r\n", $headers) . "\r\n\r\n"
            . $part('text/plain', $this->text)
            . $part('text/html', $this->html)
            . "--{$boundary}--\r\n";
    }

    private static function encodeHeader(string $value): string
    {
        $value = str_replace(["\r", "\n"], '', $value);
        return preg_match('/^[\x20-\x7E]*$/', $value) === 1 ? $value : '=?UTF-8?B?' . base64_encode($value) . '?=';
    }
}
