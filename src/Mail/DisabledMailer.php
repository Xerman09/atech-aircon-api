<?php
declare(strict_types=1);

namespace App\Mail;

/** Stand-in used when no real delivery is configured: every send fails loudly with a clear reason. */
final class DisabledMailer implements Mailer
{
    public function __construct(private readonly string $reason)
    {
    }

    public function send(MailMessage $message): void
    {
        throw new MailException($this->reason);
    }

    public function driver(): string
    {
        return 'disabled';
    }
}
