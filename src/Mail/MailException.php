<?php
declare(strict_types=1);

namespace App\Mail;

use RuntimeException;

/** Delivery failure. The message is safe to store and show to a super admin: it never contains credentials. */
final class MailException extends RuntimeException
{
}
