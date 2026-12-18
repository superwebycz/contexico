<?php

namespace Reports\Tests\Report;

use PHPUnit\Framework\TestCase;
use Reports\Report\Params;

final class ParamsTest extends TestCase
{
    public function test_the_group_only_filters_the_overdue_table(): void
    {
        $this->assertSame(['ok' => true, 'given' => [], 'params' => [], 'group' => 'all'], Params::resolve('overdue_invoices', [], '2026-11-09'));
        $this->assertSame('rejected', Params::resolve('overdue_invoices', ['group' => 'rejected'], '2026-11-09')['group'] ?? null);
        $this->assertSame(['ok' => false, 'error' => 'failed'], Params::resolve('overdue_invoices', ['group' => 'approved'], '2026-11-09'));
    }

    public function test_created_documents_default_to_the_last_twelve_months_by_month(): void
    {
        $resolved = Params::resolve('documents_created', [], '2026-11-09');
        $this->assertSame(['ok' => true, 'given' => ['from' => null, 'to' => null, 'department_id' => null, 'bucket' => 'month'], 'params' => ['from' => '2025-12-01', 'to' => '2026-11-09', 'bucket' => 'month', 'department_id' => null], 'group' => 'all'], $resolved);

        $this->assertSame(['from' => '2026-11-01', 'to' => '2026-11-09', 'bucket' => 'day', 'department_id' => 12], Params::resolve('documents_created', ['from' => '2026-11-01', 'to' => '2026-11-09', 'bucket' => 'day', 'department_id' => '12'], '2026-11-09')['params'] ?? null);
        $this->assertSame(['ok' => false, 'error' => 'too_many_rows'], Params::resolve('documents_created', ['bucket' => 'day'], '2026-11-09'), 'Twelve months by day are more periods than the core answers: a coarser breakdown.');
        $this->assertTrue(Params::resolve('documents_created', ['bucket' => 'week'], '2026-11-09')['ok']);
    }

    public function test_approvals_default_to_ninety_days_and_at_most_a_year(): void
    {
        $this->assertSame(['from' => '2026-08-12', 'to' => '2026-11-09', 'department_id' => null], Params::resolve('approvals_by_person', [], '2026-11-09')['params'] ?? null);
        $this->assertTrue(Params::resolve('approvals_by_person', ['from' => '2025-11-09', 'to' => '2026-11-09'], '2026-11-09')['ok'], '366 days.');
        $this->assertSame(['ok' => false, 'error' => 'failed'], Params::resolve('approvals_by_person', ['from' => '2025-11-08', 'to' => '2026-11-09'], '2026-11-09'));
    }

    public function test_invalid_parameters_fail(): void
    {
        foreach ([['from' => '2026-11-01'], ['from' => '2026-11-10', 'to' => '2026-11-01'], ['from' => '2026-02-30', 'to' => '2026-03-01'], ['department_id' => 0], ['department_id' => 'x'], ['bucket' => 'year']] as $params) {
            $this->assertSame(['ok' => false, 'error' => 'failed'], Params::resolve('documents_created', $params, '2026-11-09'), (string) json_encode($params));
        }
    }
}
