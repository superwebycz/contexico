<?php

namespace App\Reports;

use Carbon\CarbonImmutable;
use DateTimeZone;

/**
 * Periods of the summary statistics (milestone 20): local calendar days of an IANA time zone turned into UTC strings
 * the database compares with its datetime columns (the application writes UTC). A day runs from the local midnight to
 * the next one, so a day across a change of the clock lasts 23 or 25 hours and a month ends at the local midnight of
 * its last day. A week starts on Monday; the first and the last period are cut to the range asked for.
 */
final class TimeBuckets
{
    /**
     * The most periods one question may ask for, by the length of the period.
     */
    public const LIMITS = ['day' => 92, 'week' => 106, 'month' => 36];

    /**
     * The longest range of the decisions (days).
     */
    public const MAX_DAYS = 366;

    private const FORMAT = 'Y-m-d H:i:s';

    public static function validZone(mixed $zone): bool
    {
        return is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
    }

    public static function validDate(mixed $date): bool
    {
        return is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) $m[1] >= 1;
    }

    /**
     * The UTC string of the local midnight that starts the day.
     */
    public static function startOf(string $date, string $zone): string
    {
        return CarbonImmutable::parse($date.' 00:00:00', $zone)->utc()->format(self::FORMAT);
    }

    /**
     * Number of local days from $from to $to, both included.
     */
    public static function days(string $from, string $to): int
    {
        return (int) self::day($from)->diffInDays(self::day($to), false) + 1;
    }

    /**
     * [start, end) of the whole range as UTC strings.
     *
     * @return array{from: string, to: string}
     */
    public static function range(string $from, string $to, string $zone): array
    {
        return ['from' => self::startOf($from, $zone), 'to' => self::startOf(self::next($to, 'day'), $zone)];
    }

    /**
     * Number of periods of the range.
     */
    public static function count(string $from, string $to, string $bucket): int
    {
        $start = self::periodOf($from, $bucket);
        $last = self::periodOf($to, $bucket);
        $first = self::day($start);
        $end = self::day($last);

        return match ($bucket) {
            'day' => (int) $first->diffInDays($end) + 1,
            'week' => intdiv((int) $first->diffInDays($end), 7) + 1,
            default => ((int) $end->format('Y') - (int) $first->format('Y')) * 12 + (int) $end->format('n') - (int) $first->format('n') + 1,
        };
    }

    /**
     * The periods of the range: the local date that starts each period (the Monday of a week, the first day of a month,
     * also when the range starts later) with its [from, to) as UTC strings, cut to the range.
     *
     * @return list<array{period: string, from: string, to: string}>
     */
    public static function buckets(string $from, string $to, string $zone, string $bucket): array
    {
        $end = self::next($to, 'day');
        $periods = [];
        $period = self::periodOf($from, $bucket);
        $start = $from;
        while ($start < $end) {
            $next = min(self::next($period, $bucket), $end);
            $periods[] = ['period' => $period, 'from' => self::startOf($start, $zone), 'to' => self::startOf($next, $zone)];
            $period = $next;
            $start = $next;
        }

        return $periods;
    }

    /**
     * The local date that starts the period containing the date.
     */
    public static function periodOf(string $date, string $bucket): string
    {
        $day = self::day($date);

        return match ($bucket) {
            'week' => $day->subDays((int) $day->format('N') - 1)->format('Y-m-d'),
            'month' => $day->format('Y-m').'-01',
            default => $date,
        };
    }

    private static function next(string $date, string $bucket): string
    {
        $day = self::day($date);

        return match ($bucket) {
            'week' => $day->addDays(7)->format('Y-m-d'),
            'month' => $day->addMonthNoOverflow()->format('Y-m-d'),
            default => $day->addDay()->format('Y-m-d'),
        };
    }

    private static function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date.' 00:00:00', 'UTC');
    }
}
