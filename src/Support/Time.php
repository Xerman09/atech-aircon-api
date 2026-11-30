<?php
declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/** DB DATETIME values are Asia/Manila wall-clock; the API emits ISO 8601 with offset so clients can convert. */
final class Time
{
    public const ZONE = 'Asia/Manila';

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(self::ZONE));
    }

    public static function db(DateTimeImmutable $dt): string
    {
        return $dt->setTimezone(new DateTimeZone(self::ZONE))->format('Y-m-d H:i:s');
    }

    public static function iso(?string $dbValue): ?string
    {
        if ($dbValue === null || $dbValue === '') {
            return null;
        }
        return (new DateTimeImmutable($dbValue, new DateTimeZone(self::ZONE)))->format(DATE_ATOM);
    }

    public static function isValidZone(string $zone): bool
    {
        return in_array($zone, DateTimeZone::listIdentifiers(), true);
    }
}
