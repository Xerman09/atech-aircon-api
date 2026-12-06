<?php
declare(strict_types=1);

namespace App\Mail;

/**
 * Development driver: writes each message as an .eml file under storage/mail instead of sending it.
 * Open the files in any mail client to preview exactly what a recipient would get.
 */
final class LogMailer implements Mailer
{
    public function __construct(
        private readonly string $dir,
        private readonly string $fromAddress,
        private readonly string $fromName,
    ) {
    }

    public function send(MailMessage $message): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new MailException('Mail log directory is not writable.');
        }
        $domain = substr((string) strrchr($this->fromAddress, '@'), 1) ?: 'localhost';
        $file = $this->dir . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.eml';
        if (@file_put_contents($file, $message->toMime($this->fromAddress, $this->fromName, $domain)) === false) {
            throw new MailException('Could not write the mail log file.');
        }
    }

    public function driver(): string
    {
        return 'log';
    }
}
