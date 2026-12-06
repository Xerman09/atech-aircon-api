<?php
declare(strict_types=1);

namespace App\Mail;

use App\Config\Env;

/** Builds the configured mail driver from MAIL_* settings. */
final class MailerFactory
{
    public static function fromEnv(string $basePath): Mailer
    {
        $driver = strtolower((string) Env::get('MAIL_DRIVER', 'log'));
        // The log driver only writes files. In production that would look like a successful send while
        // nobody gets an email, so production without SMTP refuses to send instead.
        if ($driver === 'log' && Env::get('APP_ENV', 'production') === 'production') {
            return new DisabledMailer('Email delivery is not configured on this server (set MAIL_DRIVER=smtp).');
        }
        $fromAddress = (string) Env::get('MAIL_FROM_ADDRESS', 'no-reply@aircon.atech.com');
        $fromName = (string) Env::get('MAIL_FROM_NAME', 'ATech Aircon');

        return match ($driver) {
            'smtp' => new SmtpMailer(
                (string) Env::get('MAIL_HOST', ''),
                (int) Env::get('MAIL_PORT', '465'),
                strtolower((string) Env::get('MAIL_ENCRYPTION', 'ssl')),
                (string) Env::get('MAIL_USERNAME', ''),
                (string) Env::get('MAIL_PASSWORD', ''),
                $fromAddress,
                $fromName,
            ),
            'log' => new LogMailer((string) (Env::get('MAIL_LOG_DIR') ?: $basePath . '/storage/mail'), $fromAddress, $fromName),
            default => throw new MailException('MAIL_DRIVER must be smtp or log.'),
        };
    }
}
