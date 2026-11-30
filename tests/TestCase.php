<?php
declare(strict_types=1);

final class AssertionFailed extends RuntimeException
{
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new AssertionFailed($message);
    }
}

function assertSame(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new AssertionFailed(trim($message . ' expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)));
    }
}

/** Asserts that $fn throws a PDOException (constraint violation). */
function assertDbRejects(callable $fn, string $message): void
{
    try {
        $fn();
    } catch (PDOException) {
        return;
    }
    throw new AssertionFailed($message);
}
