<?php

namespace Tests\Unit;

use App\Reports\Decimal;
use App\Reports\ReportCatalog;
use App\Reports\ReportCsv;
use App\Reports\ReportResult;
use App\Reports\TimeBuckets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Milestone 20: periods of a time zone as UTC strings, amounts as exact decimal strings, the closed schema of a report
 * result and the protection of CSV cells against formulas.
 */
class ReportValuesTest extends TestCase
{
    public function test_a_local_day_starts_at_the_local_midnight_and_lasts_23_or_25_hours_across_a_change_of_the_clock(): void
    {
        $this->assertSame(['from' => '2026-10-24 22:00:00', 'to' => '2026-10-25 23:00:00'], TimeBuckets::range('2026-10-25', '2026-10-25', 'Europe/Prague'), 'Autumn: 25 hours.');
        $this->assertSame(['from' => '2027-03-27 23:00:00', 'to' => '2027-03-28 22:00:00'], TimeBuckets::range('2027-03-28', '2027-03-28', 'Europe/Prague'), 'Spring: 23 hours.');
        $this->assertSame(['from' => '2026-10-31 23:00:00', 'to' => '2026-11-30 23:00:00'], TimeBuckets::range('2026-11-01', '2026-11-30', 'Europe/Prague'), 'November starts at 23:00 UTC of 31 October.');
        $this->assertSame(['from' => '2026-11-01 00:00:00', 'to' => '2026-12-01 00:00:00'], TimeBuckets::range('2026-11-01', '2026-11-30', 'UTC'));
        $this->assertSame('2026-11-01 04:00:00', TimeBuckets::startOf('2026-11-01', 'America/New_York'), 'Midnight of the day the clock goes back in New York is still summer time.');
    }

    public function test_periods_start_on_monday_and_on_the_first_day_and_are_cut_to_the_range(): void
    {
        $weeks = TimeBuckets::buckets('2026-10-21', '2026-11-03', 'Europe/Prague', 'week');
        $this->assertSame(['2026-10-19', '2026-10-26', '2026-11-02'], array_column($weeks, 'period'));
        $this->assertSame(['2026-10-20 22:00:00', '2026-10-25 23:00:00'], [$weeks[0]['from'], $weeks[0]['to']], 'The first week starts with the range, on Wednesday.');
        $this->assertSame('2026-11-03 23:00:00', $weeks[2]['to'], 'The last week ends with the range.');
        $months = TimeBuckets::buckets('2026-01-31', '2026-03-02', 'Europe/Prague', 'month');
        $this->assertSame(['2026-01-01', '2026-02-01', '2026-03-01'], array_column($months, 'period'));
        $this->assertSame('2026-01-30 23:00:00', $months[0]['from']);
        $this->assertSame(['2026-01-31 23:00:00', '2026-02-28 23:00:00'], [$months[1]['from'], $months[1]['to']]);
        $this->assertCount(92, TimeBuckets::buckets('2026-01-01', '2026-04-02', 'UTC', 'day'));

        $this->assertSame(92, TimeBuckets::count('2026-01-01', '2026-04-02', 'day'));
        $this->assertSame(3, TimeBuckets::count('2026-10-21', '2026-11-03', 'week'));
        $this->assertSame(1, TimeBuckets::count('2026-11-02', '2026-11-08', 'week'));
        $this->assertSame(36, TimeBuckets::count('2024-01-31', '2026-12-01', 'month'));
        $this->assertSame(366, TimeBuckets::days('2025-11-09', '2026-11-09'));
        $this->assertSame(1, TimeBuckets::days('2026-11-09', '2026-11-09'));
        $this->assertSame(['day' => 92, 'week' => 106, 'month' => 36], TimeBuckets::LIMITS);
    }

    public function test_only_real_dates_and_iana_zones_are_accepted(): void
    {
        foreach (['2026-02-28', '2024-02-29', '0001-01-01'] as $date) {
            $this->assertTrue(TimeBuckets::validDate($date), $date);
        }
        foreach (['2026-02-30', '2025-02-29', '2026-13-01', '2026-1-05', '0000-01-01', '2026-11-09T00:00:00', '', null, 20261109] as $date) {
            $this->assertFalse(TimeBuckets::validDate($date), (string) json_encode($date));
        }
        $this->assertTrue(TimeBuckets::validZone('Europe/Prague'));
        $this->assertTrue(TimeBuckets::validZone('UTC'));
        $this->assertTrue(TimeBuckets::validZone('Etc/UTC'), 'The zone of many servers and containers, a link of the IANA database.');
        $this->assertFalse(TimeBuckets::validZone('Europe/Praha'));
        $this->assertFalse(TimeBuckets::validZone('+01:00'));
        $this->assertFalse(TimeBuckets::validZone('europe/prague'));
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function numbers(): array
    {
        return [
            'one place' => ['27866.3', '27866.3000'], 'integer' => ['999', '999.0000'], 'negative' => ['-714.83', '-714.8300'], 'exponent' => ['1e3', '1000.0000'],
            'negative exponent' => ['-1e-3', '-0.0010'], 'rounds half away from zero' => ['1.23455', '1.2346'], 'negative half' => ['-0.00005', '-0.0001'],
            'carry' => ['0.99995', '1.0000'], 'negative zero' => ['-0', '0.0000'], 'trailing zeros kept' => ['12.3400', '12.3400'], 'largest' => ['999999999999999', '999999999999999.0000'],
            'too large' => ['1e15', null], 'text' => ['"12"', null], 'not a number' => ['abc', null], 'upper exponent' => ['1.5E+2', '150.0000'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_amounts_are_exact_decimal_strings_with_four_places(string $json, ?string $expected): void
    {
        $this->assertSame($expected, Decimal::fromJson($json));
        if ($expected !== null) {
            $this->assertMatchesRegularExpression(Decimal::PATTERN, $expected);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function overdue(): array
    {
        $tile = ['count' => 1, 'sums' => [['currency' => 'CZK', 'value' => '10.0000'], ['currency' => null, 'value' => '-1.5000']], 'without_amount' => 0];

        return [
            'state' => 'ready', 'error' => null, 'computed_at' => '2026-11-09T10:00:00Z', 'as_of' => '2026-11-09',
            'data' => [
                'config' => ['document_type_id' => 1, 'date_field' => 'due_date', 'value_field' => null, 'days_ahead' => 7, 'timezone' => 'Europe/Prague'],
                'tiles' => array_fill_keys(ReportCatalog::OVERDUE_TILES, $tile),
                'rows' => [
                    ['document_id' => 5, 'department_id' => 2, 'status' => 'in_approval', 'date' => '2026-11-01', 'days_overdue' => 8, 'value' => ['value' => '10.0000', 'currency' => 'CZK'], 'approval' => ['level_order' => 2, 'levels' => 2, 'activated_at' => '2026-11-02T08:00:00.000000Z', 'approver_ids' => [3, 4]]],
                    ['document_id' => 6, 'department_id' => 2, 'status' => 'rejected', 'date' => '2026-11-01', 'days_overdue' => 8, 'value' => null, 'approval' => ['decided_by_id' => 3, 'decided_at' => '2026-11-03T08:00:00+01:00']],
                ],
                'total_rows' => 2,
            ],
        ];
    }

    public function test_a_result_must_match_the_closed_schema_of_its_report(): void
    {
        $currencies = ['CZK', 'EUR'];
        $valid = self::overdue();
        $this->assertSame($valid['data'], ReportResult::check('overdue_invoices', $valid, $currencies)['data'] ?? null);

        $mutations = [
            'unknown key in a row' => function (array $a) {
                $a['data']['rows'][0]['name'] = 'Faktura';

                return $a;
            },
            'unknown key of the answer' => function (array $a) {
                $a['message'] = '<b>hotovo</b>';

                return $a;
            },
            'id as a string' => function (array $a) {
                $a['data']['rows'][0]['document_id'] = '5';

                return $a;
            },
            'zero id' => function (array $a) {
                $a['data']['rows'][0]['department_id'] = 0;

                return $a;
            },
            'float count' => function (array $a) {
                $a['data']['tiles']['overdue']['count'] = 1.5;

                return $a;
            },
            'amount as a number' => function (array $a) {
                $a['data']['rows'][0]['value']['value'] = 10;

                return $a;
            },
            'amount with two places' => function (array $a) {
                $a['data']['rows'][0]['value']['value'] = '10.00';

                return $a;
            },
            'currency outside the catalogue' => function (array $a) {
                $a['data']['rows'][0]['value']['currency'] = 'XBT';

                return $a;
            },
            'impossible date' => function (array $a) {
                $a['data']['rows'][0]['date'] = '2026-02-30';

                return $a;
            },
            'state of a row outside the enumeration' => function (array $a) {
                $a['data']['rows'][0]['status'] = 'approved';

                return $a;
            },
            'missing tile' => function (array $a) {
                unset($a['data']['tiles']['due_soon']);

                return $a;
            },
            'text in a key' => function (array $a) {
                $a['data']['config']['date_field'] = 'Datum splatnosti';

                return $a;
            },
            'unknown zone' => function (array $a) {
                $a['data']['config']['timezone'] = 'Mars/Olympus';

                return $a;
            },
            'ready without data' => function (array $a) {
                $a['data'] = null;

                return $a;
            },
            'error without a code' => function (array $a) {
                $a['state'] = 'error';

                return $a;
            },
            'unknown state' => function (array $a) {
                $a['state'] = 'done';

                return $a;
            },
            'too many rows' => function (array $a) {
                $a['data']['rows'] = array_fill(0, 101, $a['data']['rows'][0]);

                return $a;
            },
            'time without zone' => function (array $a) {
                $a['computed_at'] = '2026-11-09 10:00:00';

                return $a;
            },
            'approver id as a string' => function (array $a) {
                $a['data']['rows'][0]['approval']['approver_ids'] = ['3'];

                return $a;
            },
            'a list instead of the answer' => fn (array $a) => [$a],
        ];
        foreach ($mutations as $name => $mutate) {
            $this->assertNull(ReportResult::check('overdue_invoices', $mutate($valid), $currencies), $name);
        }

        $this->assertNotNull(ReportResult::check('overdue_invoices', ['state' => 'computing', 'computed_at' => null, 'as_of' => null, 'data' => null], $currencies));
        $this->assertNotNull(ReportResult::check('overdue_invoices', ['state' => 'computing', 'computed_at' => '2026-11-09T09:00:00Z', 'as_of' => '2026-11-09', 'data' => $valid['data']], $currencies), 'Computing may carry the last result.');
        $this->assertSame('not_configured', ReportResult::check('overdue_invoices', ['state' => 'error', 'error' => 'not_configured', 'computed_at' => null, 'as_of' => null, 'data' => null], $currencies)['error'] ?? null);
        $this->assertSame('too_many_rows', ReportResult::check('documents_created', ['state' => 'error', 'error' => 'too_many_rows', 'computed_at' => null, 'as_of' => null, 'data' => null], $currencies)['error'] ?? null);
        $this->assertNull(ReportResult::check('overdue_invoices', ['state' => 'error', 'error' => 'Výpočet selhal', 'data' => null], $currencies));
        $this->assertNull(ReportResult::check('documents_created', $valid, $currencies), 'The schema is the one of the report asked for.');

        $created = ['state' => 'ready', 'computed_at' => '2026-11-09T10:00:00Z', 'as_of' => '2026-11-09', 'data' => ['params' => ['from' => '2026-10-01', 'to' => '2026-11-30', 'bucket' => 'month', 'department_id' => null], 'timezone' => 'Europe/Prague', 'tiles' => ['total' => 3], 'rows' => [['period' => '2026-10-01', 'document_type_id' => 1, 'count' => 3]], 'total_rows' => 1]];
        $this->assertNotNull(ReportResult::check('documents_created', $created, $currencies));
        $persons = ['state' => 'ready', 'computed_at' => '2026-11-09T10:00:00Z', 'as_of' => '2026-11-09', 'data' => ['params' => ['from' => '2026-09-01', 'to' => '2026-11-09', 'department_id' => 2], 'timezone' => 'UTC', 'tiles' => ['decisions' => 2, 'approved' => 1, 'rejected' => 1, 'avg_seconds' => 120.5], 'rows' => [['user_id' => 3, 'approved' => 1, 'rejected' => 1, 'total' => 2, 'avg_seconds' => 120.5, 'max_seconds' => null]], 'total_rows' => 1]];
        $this->assertNotNull(ReportResult::check('approvals_by_person', $persons, $currencies));
        $persons['data']['rows'][0]['avg_seconds'] = '120';
        $this->assertNull(ReportResult::check('approvals_by_person', $persons, $currencies));
    }

    public function test_the_list_of_reports_keeps_known_ones_in_the_order_of_the_catalogue(): void
    {
        $this->assertSame([['key' => 'overdue_invoices', 'configured' => false], ['key' => 'approvals_by_person', 'configured' => true]], ReportResult::offered(['reports' => [
            ['key' => 'approvals_by_person', 'configured' => true], ['key' => 'future_report', 'configured' => true], ['key' => 'overdue_invoices', 'configured' => false],
        ]]));
        $this->assertSame([], ReportResult::offered(['reports' => []]));
        $this->assertNull(ReportResult::offered(['reports' => [['key' => 'overdue_invoices', 'configured' => 'yes']]]));
        $this->assertNull(ReportResult::offered(['reports' => [['key' => 'overdue_invoices', 'configured' => true, 'title' => 'Faktury']]]));
        $this->assertNull(ReportResult::offered(['reports' => 'all']));
        $this->assertNull(ReportResult::offered(['data' => []]));
    }

    public function test_a_text_cell_that_looks_like_a_formula_gets_an_apostrophe(): void
    {
        foreach (['=SUM(A1)', '+420', '-2', '@cmd', "\tx", "\rx", "\nx", '＝1+1', '＋1', '－1', '＠x'] as $text) {
            $this->assertSame("'".$text, ReportCsv::text($text), (string) json_encode($text));
        }
        foreach (['Faktura =1', 'Alena', '', '1 000'] as $text) {
            $this->assertSame($text, ReportCsv::text($text));
        }
    }
}
