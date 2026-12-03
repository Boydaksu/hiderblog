<?php

declare(strict_types=1);

namespace Core\Support;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Parses database timestamps (stored in UTC without an offset suffix) into Unix timestamps
 * and formatted strings regardless of PHP's runtime default timezone.
 */
final class UtcDate
{
    private static ?DateTimeZone $utcZone = null;

    public static function parseTimestamp(mixed $dateStr): ?int
    {
        if (!is_string($dateStr)) {
            return null;
        }

        $trimmed = trim($dateStr);
        if ($trimmed === '') {
            return null;
        }

        try {
            $hasExplicitOffset = preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', $trimmed) === 1;
            $dt = $hasExplicitOffset
                ? new DateTimeImmutable($trimmed)
                : new DateTimeImmutable($trimmed, self::utc());

            return $dt->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    public static function toIso8601(mixed $dateStr, ?int $fallbackTs = null): string
    {
        $ts = self::parseTimestamp($dateStr);

        return gmdate('c', $ts ?? $fallbackTs ?? time());
    }

    public static function toRfc2822(mixed $dateStr, ?int $fallbackTs = null): string
    {
        $ts = self::parseTimestamp($dateStr);

        return gmdate(DATE_RSS, $ts ?? $fallbackTs ?? time());
    }

    private static function utc(): DateTimeZone
    {
        return self::$utcZone ??= new DateTimeZone('UTC');
    }
}
