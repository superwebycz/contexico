<?php

namespace Reports\Report;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Calendar days as YYYY-MM-DD: today in a time zone and plain day arithmetic (no time of day, so a change of the
 * clock never shifts a day). Periods follow the core's rules (TimeBuckets): a week starts on Monday.
 */
final class Calendar
{
    /**
     * The most periods one question may ask for (the core's limits of /stats/documents).
     */
    public const LIMITS = ['day' => 92, 'week' => 106, 'month' => 36];

    public const MAX_DAYS = 366;

    public static function today(int $now, string $zone): string
    {
        return (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($zone))->format('Y-m-d');
    }

    public static function valid(mixed $date): bool
    {
        return is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) $m[1] >= 1;
    }

    public static function addDays(string $date, int $days): string
    {
        return self::day($date)->modify(($days >= 0 ? '+' : '').$days.' days')->format('Y-m-d');
    }

    /**
     * Whole days from $from to $to (negative when $to is earlier).
     */
    public static function diff(string $from, string $to): int
    {
        return (int) self::day($from)->diff(self::day($to))->format('%r%a');
    }

    /**
     * The first day of the month that lies $months before the month of the date.
     */
    public static function monthsBack(string $date, int $months): string
    {
        return self::day(substr($date, 0, 8).'01')->modify('-'.$months.' months')->format('Y-m-d');
    }

    /**
     * Number of periods of the range, as the core counts them.
     */
    public static function periods(string $from, string $to, string $bucket): int
    {
        return match ($bucket) {
            'day' => self::diff($from, $to) + 1,
            'week' => intdiv(self::diff(self::monday($from), self::monday($to)), 7) + 1,
            default => ((int) substr($to, 0, 4) - (int) substr($from, 0, 4)) * 12 + (int) substr($to, 5, 2) - (int) substr($from, 5, 2) + 1,
        };
    }

    private static function monday(string $date): string
    {
        return self::addDays($date, 1 - (int) self::day($date)->format('N'));
    }

    private static function day(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date.' 00:00:00', new DateTimeZone('UTC'));
    }
}
