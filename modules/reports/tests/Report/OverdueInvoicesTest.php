<?php

namespace Reports\Tests\Report;

use PHPUnit\Framework\TestCase;
use Reports\Report\OverdueInvoices;

final class OverdueInvoicesTest extends TestCase
{
    private const AS_OF = '2026-11-09';

    private const CONFIG = ['document_type_id' => 1, 'date_field' => 'due_date', 'value_field' => 'amount_due', 'days_ahead' => 7, 'timezone' => 'Europe/Prague'];

    /**
     * @param  array{value: string, currency: string|null}|null  $value
     * @param  array<string, mixed>|null  $approval
     * @return array<string, mixed>
     */
    private static function document(int $id, string $status, string $date, ?array $value = null, ?array $approval = null): array
    {
        return ['document_id' => $id, 'status' => $status, 'department_id' => 5, 'date' => $date, 'value' => $value, 'approval' => $approval];
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @param  array<string, int>  $withoutDate
     * @param  array{document_type_id: int, date_field: string, value_field: string|null, days_ahead: int, timezone: string}  $config
     * @return array{head: array<string, mixed>, rows: list<array{group: string, row: array<string, mixed>}>}
     */
    private static function compute(array $documents, array $withoutDate = [], array $config = self::CONFIG): array
    {
        return OverdueInvoices::compute($documents, $withoutDate, self::AS_OF, $config);
    }

    public function test_overdue_from_the_day_after_the_due_date(): void
    {
        $result = self::compute([self::document(1, 'draft', '2026-11-08'), self::document(2, 'draft', '2026-11-09'), self::document(3, 'draft', '2026-11-10')]);

        $this->assertSame([1], array_map(fn (array $row) => $row['row']['document_id'], $result['rows']), 'Due yesterday is overdue, due today not yet.');
        $this->assertSame(1, $result['rows'][0]['row']['days_overdue']);
        $this->assertSame(1, $result['head']['tiles']['overdue']['count']);
        $this->assertSame(2, $result['head']['tiles']['due_soon']['count'], 'Today and tomorrow are due soon.');
    }

    public function test_groups_ages_and_order(): void
    {
        $documents = [
            self::document(10, 'draft', '2026-10-10'),
            self::document(11, 'in_approval', '2026-10-09', null, ['level_order' => 2, 'levels' => 2, 'activated_at' => '2026-10-20T07:00:00.000000Z', 'approver_ids' => [7, 8]]),
            self::document(12, 'rejected', '2026-09-10', null, ['decided_by_id' => 8, 'decided_at' => '2026-09-25T10:00:00.000000Z']),
            self::document(13, 'draft', '2026-09-10'),
            self::document(14, 'draft', '2026-08-11'),
            self::document(15, 'in_approval', '2026-08-10', null, ['level_order' => 1, 'levels' => 1, 'activated_at' => null, 'approver_ids' => []]),
            self::document(9, 'draft', '2026-08-10'),
            self::document(16, 'approved', '2026-08-10'),
        ];
        $result = self::compute($documents);
        $tiles = $result['head']['tiles'];

        $this->assertSame([[9, 91], [15, 91], [14, 90], [12, 60], [13, 60], [11, 31], [10, 30]], array_map(fn (array $row) => [$row['row']['document_id'], $row['row']['days_overdue']], $result['rows']), 'By days descending, then id; approved never.');
        $this->assertSame(['not_submitted', 'in_approval', 'not_submitted', 'rejected', 'not_submitted', 'in_approval', 'not_submitted'], array_column($result['rows'], 'group'));
        $this->assertSame([1, 2, 1, 2], [$tiles['age_1_30']['count'], $tiles['age_31_60']['count'], $tiles['age_61_90']['count'], $tiles['age_over_90']['count']], 'Rejected is not in the age bands.');
        $this->assertSame([6, 4, 2, 1], [$tiles['overdue']['count'], $tiles['not_submitted']['count'], $tiles['in_approval']['count'], $tiles['rejected']['count']]);
        $this->assertSame(['decided_by_id' => 8, 'decided_at' => '2026-09-25T10:00:00.000000Z'], $result['rows'][3]['row']['approval']);
        $this->assertSame([7, 8], $result['rows'][5]['row']['approval']['approver_ids']);
        $this->assertNull($result['rows'][0]['row']['approval']);
    }

    public function test_sums_per_currency_with_credit_notes_numbers_and_missing_amounts(): void
    {
        $result = self::compute([
            self::document(1, 'draft', '2026-11-01', ['value' => '1210.5000', 'currency' => 'CZK']),
            self::document(2, 'draft', '2026-11-01', ['value' => '-100.2500', 'currency' => 'CZK']),
            self::document(3, 'in_approval', '2026-11-01', ['value' => '99.9900', 'currency' => null]),
            self::document(4, 'in_approval', '2026-11-01', ['value' => '2000.0000', 'currency' => 'EUR']),
            self::document(5, 'draft', '2026-11-01'),
            self::document(6, 'rejected', '2026-11-01', ['value' => '750.0000', 'currency' => 'CZK']),
            self::document(7, 'draft', '2026-11-01', ['value' => 'nonsense', 'currency' => 'CZK']),
        ]);
        $tiles = $result['head']['tiles'];

        $this->assertSame(['count' => 6, 'sums' => [['currency' => 'CZK', 'value' => '1110.2500'], ['currency' => 'EUR', 'value' => '2000.0000'], ['currency' => null, 'value' => '99.9900']], 'without_amount' => 2], $tiles['overdue']);
        $this->assertSame(['count' => 1, 'sums' => [['currency' => 'CZK', 'value' => '750.0000']], 'without_amount' => 0], $tiles['rejected'], 'Rejected has its own sum, not in the main one.');
        $this->assertSame(['value' => '-100.2500', 'currency' => 'CZK'], $result['rows'][1]['row']['value']);
        $this->assertNull($result['rows'][4]['row']['value']);
    }

    public function test_due_soon_and_without_date(): void
    {
        $result = self::compute([
            self::document(1, 'draft', '2026-11-09', ['value' => '1.0000', 'currency' => 'CZK']),
            self::document(2, 'in_approval', '2026-11-16'),
            self::document(3, 'rejected', '2026-11-12'),
            self::document(4, 'draft', '2026-11-17'),
        ], ['draft' => 3, 'in_approval' => 1, 'rejected' => 2, 'approved' => 9]);
        $tiles = $result['head']['tiles'];

        $this->assertSame(['count' => 2, 'sums' => [['currency' => 'CZK', 'value' => '1.0000']], 'without_amount' => 1], $tiles['due_soon'], 'as_of ≤ due ≤ as_of + 7, draft and in approval.');
        $this->assertSame(['count' => 6, 'sums' => [], 'without_amount' => 0], $tiles['without_date'], 'All three states, never approved.');
        $this->assertSame([], $result['rows']);
        $this->assertSame(self::CONFIG, $result['head']['config']);
        $this->assertSame(['overdue', 'not_submitted', 'in_approval', 'rejected', 'due_soon', 'without_date', 'age_1_30', 'age_31_60', 'age_61_90', 'age_over_90'], array_keys($tiles), 'The order of the core.');

        $three = self::compute([self::document(1, 'draft', '2026-11-12')], [], [...self::CONFIG, 'days_ahead' => 3]);
        $this->assertSame(1, $three['head']['tiles']['due_soon']['count']);
        $two = self::compute([self::document(1, 'draft', '2026-11-12')], [], [...self::CONFIG, 'days_ahead' => 2]);
        $this->assertSame(0, $two['head']['tiles']['due_soon']['count']);
    }

    public function test_rows_the_core_would_refuse_are_left_out_and_approvers_are_capped(): void
    {
        $result = self::compute([
            ['document_id' => '1', 'status' => 'draft', 'department_id' => 5, 'date' => '2026-11-01'],
            self::document(2, 'draft', '2026-02-30'),
            self::document(3, 'in_approval', '2026-11-01', ['value' => '5.0000', 'currency' => 'czk'], ['level_order' => 1, 'levels' => 1, 'activated_at' => null, 'approver_ids' => [...range(1, 60), 0, 'x'], 'name' => 'x']),
        ]);

        $this->assertCount(1, $result['rows']);
        $this->assertSame(['value' => '5.0000', 'currency' => null], $result['rows'][0]['row']['value']);
        $this->assertSame(range(1, 50), $result['rows'][0]['row']['approval']['approver_ids']);
        $this->assertArrayNotHasKey('name', $result['rows'][0]['row']['approval']);
    }
}
