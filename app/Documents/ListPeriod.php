<?php

namespace App\Documents;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The periods of the filters of the Dokumenty list (milestone 23, part A2): one dictionary for the date of creation
 * (created_period) and for the fields of the type date, relative to today in the time zone of the browser. Both ends
 * are local calendar days and both are included.
 */
final class ListPeriod
{
    public const PERIODS = ['this_month', 'last_month', 'this_quarter', 'this_year'];

    /**
     * The last day a range may end on: the day after it must still be a date (dayAfter(), CP-150).
     */
    public const LAST_DAY = '9998-12-31';

    /**
     * The first and the last day of the period (Y-m-d) around today in the zone.
     *
     * @return array{from: string, to: string}
     */
    public static function dates(string $period, string $zone): array
    {
        $today = CarbonImmutable::now($zone)->startOfDay();
        [$from, $to] = match ($period) {
            'this_month' => [$today->startOfMonth(), $today->endOfMonth()],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'this_quarter' => [$today->startOfQuarter(), $today->endOfQuarter()],
            'this_year' => [$today->startOfYear(), $today->endOfYear()],
            default => throw new InvalidArgumentException("Unknown period $period."),
        };

        return ['from' => $from->toDateString(), 'to' => $to->toDateString()];
    }

    /**
     * The day after a day (Y-m-d), the exclusive end of a range.
     */
    public static function dayAfter(string $date): string
    {
        return CarbonImmutable::parse($date)->addDay()->toDateString();
    }
}
