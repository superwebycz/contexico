<?php

namespace Reports\Tests\Report;

use PHPUnit\Framework\TestCase;
use Reports\Report\Calendar;

final class CalendarTest extends TestCase
{
    public function test_today_is_the_local_date_of_the_zone(): void
    {
        $this->assertSame('2026-10-31', Calendar::today((int) strtotime('2026-10-31T22:59:59Z'), 'Europe/Prague'));
        $this->assertSame('2026-11-01', Calendar::today((int) strtotime('2026-10-31T23:00:00Z'), 'Europe/Prague'), 'Midnight in Prague (winter time, UTC+1).');
        $this->assertSame('2026-10-31', Calendar::today((int) strtotime('2026-10-31T23:00:00Z'), 'UTC'));
        $this->assertSame('2027-03-28', Calendar::today((int) strtotime('2027-03-28T21:59:59Z'), 'Europe/Prague'), 'Summer time from 28 March (UTC+2).');
        $this->assertSame('2027-03-29', Calendar::today((int) strtotime('2027-03-28T22:00:00Z'), 'Europe/Prague'));
    }

    public function test_day_arithmetic_ignores_changes_of_the_clock(): void
    {
        $this->assertSame(1, Calendar::diff('2026-10-24', '2026-10-25'));
        $this->assertSame(1, Calendar::diff('2026-10-25', '2026-10-26'), 'The day of 25 hours is one day.');
        $this->assertSame(1, Calendar::diff('2027-03-28', '2027-03-29'), 'The day of 23 hours is one day.');
        $this->assertSame(-100, Calendar::diff('2026-11-09', '2026-08-01'));
        $this->assertSame('2026-11-17', Calendar::addDays('2026-11-09', 8));
        $this->assertSame('2026-08-12', Calendar::addDays('2026-11-09', -89));
        $this->assertSame('2025-12-01', Calendar::monthsBack('2026-11-30', 11));
        $this->assertSame('2026-02-01', Calendar::monthsBack('2026-03-31', 1));
    }

    public function test_periods_are_counted_like_the_core(): void
    {
        $this->assertSame(92, Calendar::periods('2026-08-10', '2026-11-09', 'day'));
        $this->assertSame(3, Calendar::periods('2026-10-21', '2026-11-03', 'week'), 'Mondays 19 Oct, 26 Oct and 2 Nov.');
        $this->assertSame(1, Calendar::periods('2026-11-02', '2026-11-08', 'week'));
        $this->assertSame(12, Calendar::periods('2025-12-01', '2026-11-09', 'month'));
        $this->assertSame(37, Calendar::periods('2023-11-01', '2026-11-30', 'month'));
    }

    public function test_only_real_dates_are_valid(): void
    {
        $this->assertTrue(Calendar::valid('2028-02-29'));
        foreach (['2026-02-30', '2026-13-01', '0000-01-01', '2026-1-1', 20261109, null] as $date) {
            $this->assertFalse(Calendar::valid($date), var_export($date, true));
        }
    }
}
