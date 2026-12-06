<?php
declare(strict_types=1);

namespace App\Mail;

interface Mailer
{
    /** @throws MailException when the message could not be handed to the mail server */
    public function send(MailMessage $message): void;

    /** Short name for logs and the health page, e.g. "smtp" or "log". */
    public function driver(): string;
}
