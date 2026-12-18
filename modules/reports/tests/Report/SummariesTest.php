<?php

namespace Reports\Tests\Report;

use PHPUnit\Framework\TestCase;
use Reports\Report\ApprovalsByPerson;
use Reports\Report\DocumentsCreated;

final class SummariesTest extends TestCase
{
    public function test_two_levels_are_two_decisions_and_untimed_steps_count_without_a_time(): void
    {
        $params = ['from' => '2026-09-01', 'to' => '2026-11-09', 'department_id' => null];
        $result = ApprovalsByPerson::compute([
            ['user_id' => 3, 'outcome' => 'approved', 'count' => 2, 'timed' => 1, 'avg_seconds' => 5400.0, 'max_seconds' => 5400],
            ['user_id' => 3, 'outcome' => 'rejected', 'count' => 1, 'timed' => 1, 'avg_seconds' => 3600, 'max_seconds' => 3600],
            ['user_id' => 2, 'outcome' => 'approved', 'count' => 1, 'timed' => 0, 'avg_seconds' => null, 'max_seconds' => null],
            ['user_id' => 1, 'outcome' => 'approved', 'count' => 1, 'timed' => 1, 'avg_seconds' => 10.5, 'max_seconds' => 11],
            ['user_id' => 4, 'outcome' => 'cancelled', 'count' => 9],
            'nonsense',
        ], $params, 'Europe/Prague');

        $this->assertSame([
            ['user_id' => 3, 'approved' => 2, 'rejected' => 1, 'total' => 3, 'avg_seconds' => 4500, 'max_seconds' => 5400],
            ['user_id' => 1, 'approved' => 1, 'rejected' => 0, 'total' => 1, 'avg_seconds' => 11, 'max_seconds' => 11],
            ['user_id' => 2, 'approved' => 1, 'rejected' => 0, 'total' => 1, 'avg_seconds' => null, 'max_seconds' => null],
        ], array_column($result['rows'], 'row'));
        $this->assertSame(['params' => $params, 'timezone' => 'Europe/Prague', 'tiles' => ['decisions' => 5, 'approved' => 4, 'rejected' => 1, 'avg_seconds' => 3004]], $result['head']);
        $this->assertNull(ApprovalsByPerson::compute([], $params, 'UTC')['head']['tiles']['avg_seconds']);
    }

    public function test_created_documents_by_period_then_type(): void
    {
        $params = ['from' => '2026-10-01', 'to' => '2026-11-30', 'bucket' => 'month', 'department_id' => 4];
        $result = DocumentsCreated::compute([
            ['period' => '2026-11-01', 'document_type_id' => 1, 'count' => 2],
            ['period' => '2026-10-01', 'document_type_id' => 2, 'count' => 3],
            ['period' => '2026-10-01', 'document_type_id' => 1, 'count' => 4],
            ['period' => 'later', 'document_type_id' => 1, 'count' => 4],
        ], $params, 'UTC');

        $this->assertSame([['2026-10-01', 1], ['2026-10-01', 2], ['2026-11-01', 1]], array_map(fn (array $row) => [$row['row']['period'], $row['row']['document_type_id']], $result['rows']));
        $this->assertSame(['params' => $params, 'timezone' => 'UTC', 'tiles' => ['total' => 9]], $result['head']);
    }
}
