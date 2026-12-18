<?php

namespace Reports\Tests\Webhook;

use PHPUnit\Framework\TestCase;
use Reports\Contexico\ContexicoApi;
use Reports\Contexico\Pacer;
use Reports\Report\Computer;
use Reports\Settings\SystemZone;
use Reports\Store\Job;
use Reports\Store\Store;
use Reports\Tests\Support\FakeTransport;
use Reports\Tests\Support\Fixtures;
use Reports\Webhook\ReportsEndpoint;
use Reports\Worker\Worker;

final class ReportsEndpointTest extends TestCase
{
    private const NOW = Fixtures::NOW;

    private Store $store;

    private ReportsEndpoint $endpoint;

    protected function setUp(): void
    {
        $this->store = new Store(':memory:');
        $this->endpoint = new ReportsEndpoint($this->store, new SystemZone(null, '/nonexistent', '/nonexistent'));
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function ask(string $report, int $now, array $params = [], bool $refresh = false, array $settings = [], int $page = 1, int $size = 100): array
    {
        return $this->endpoint->result(['report' => $report, 'params' => $params, 'page' => $page, 'page_size' => $size, 'refresh' => $refresh, 'settings' => [...Fixtures::settings(), ...$settings]], $now);
    }

    /**
     * The worker stores a result for the queued job (rows: overdue invoices with ids 1..n, every third rejected).
     */
    private function compute(int $at, int $rows = 3): Job
    {
        $job = $this->store->claim($at);
        $this->assertNotNull($job, 'A job was queued.');
        $this->store->saveResult($job, ['config' => ['days_ahead' => 7], 'tiles' => ['overdue' => ['count' => $rows]]], array_map(fn (int $id) => ['group' => $id % 3 === 0 ? 'rejected' : 'not_submitted', 'row' => ['document_id' => $id, 'approval' => null]], range(1, $rows)), $at);

        return $job;
    }

    public function test_the_offered_reports_follow_the_settings(): void
    {
        $offered = fn (array $settings) => $this->endpoint->offered(['settings' => $settings]);
        $this->assertSame(['reports' => [['key' => 'overdue_invoices', 'configured' => true], ['key' => 'documents_created', 'configured' => true], ['key' => 'approvals_by_person', 'configured' => true]]], $offered(Fixtures::settings()));
        $this->assertSame(['reports' => [['key' => 'overdue_invoices', 'configured' => false], ['key' => 'documents_created', 'configured' => true]]], $offered(['approvals_report' => false, 'invoice_type' => 'fa']), 'R3 switched off is not offered; R1 needs the due date field.');
        $this->assertSame(['reports' => []], $offered(['reports_enabled' => false]));
        $this->assertSame(['reports' => [['key' => 'overdue_invoices', 'configured' => false], ['key' => 'documents_created', 'configured' => false], ['key' => 'approvals_by_person', 'configured' => false]]], $offered([...Fixtures::settings(), 'timezone' => 'Mars/Olympus']), 'A zone that does not exist: no report computes.');
        $this->assertSame(['reports' => [['key' => 'overdue_invoices', 'configured' => false], ['key' => 'documents_created', 'configured' => true], ['key' => 'approvals_by_person', 'configured' => true]]], $this->endpoint->offered([]));
    }

    public function test_a_report_that_cannot_be_asked_is_an_error_at_once(): void
    {
        $error = fn (array $answer) => [$answer['state'], $answer['error'], $answer['data']];
        $this->assertSame(['error', 'not_configured', null], $error($this->ask('overdue_invoices', self::NOW, [], false, ['due_date_field' => null])));
        $this->assertSame(['error', 'not_configured', null], $error($this->ask('approvals_by_person', self::NOW, [], false, ['approvals_report' => false])));
        $this->assertSame(['error', 'not_configured', null], $error($this->ask('documents_created', self::NOW, [], false, ['timezone' => 'Mars/Olympus'])));
        $this->assertSame(['error', 'failed', null], $error($this->ask('everything', self::NOW)));
        $this->assertSame(['error', 'failed', null], $error($this->ask('documents_created', self::NOW, ['from' => '2026-11-09'])));
        $this->assertSame(['error', 'too_many_rows', null], $error($this->ask('documents_created', self::NOW, ['bucket' => 'day'])));
        $this->assertNull($this->store->claim(self::NOW), 'Nothing was queued.');
        $this->assertSame(['error', 'failed', null], $error($this->endpoint->result([], self::NOW)));
    }

    public function test_computing_then_ready_from_the_stored_result_only(): void
    {
        $this->assertSame(['state' => 'computing', 'error' => null, 'computed_at' => null, 'as_of' => null, 'data' => null], $this->ask('overdue_invoices', self::NOW));
        $this->assertSame('computing', $this->ask('overdue_invoices', self::NOW + 1)['state']);
        $this->assertSame('computing', $this->ask('overdue_invoices', self::NOW + 2, ['group' => 'rejected'])['state'], 'The group only filters: the same job.');
        $job = $this->compute(self::NOW + 3, 7);
        $this->assertNull($this->store->claim(self::NOW + 3), 'Deduplicated: one job for three questions.');
        $this->assertSame('2026-11-09', $job->asOf);

        $ready = $this->ask('overdue_invoices', self::NOW + 4, [], false, [], 2, 3);
        $this->assertSame(['ready', null, '2026-11-09T10:00:03Z', '2026-11-09'], [$ready['state'], $ready['error'], $ready['computed_at'], $ready['as_of']]);
        $this->assertSame(['config', 'tiles', 'rows', 'total_rows'], array_keys($ready['data']));
        $this->assertSame([[4, 5, 6], 7], [array_column($ready['data']['rows'], 'document_id'), $ready['data']['total_rows']]);
        $rejected = $this->ask('overdue_invoices', self::NOW + 4, ['group' => 'rejected']);
        $this->assertSame([[3, 6], 2], [array_column($rejected['data']['rows'], 'document_id'), $rejected['data']['total_rows']]);
        $this->assertSame([[], 7], [$this->ask('overdue_invoices', self::NOW + 4, [], false, [], 9)['data']['rows'], 7]);
        $this->assertCount(7, $this->ask('overdue_invoices', self::NOW + 4, [], false, [], 1, 500)['data']['rows']);
    }

    public function test_results_last_fifteen_minutes(): void
    {
        $this->ask('documents_created', self::NOW);
        $this->compute(self::NOW);
        $this->assertSame('ready', $this->ask('documents_created', self::NOW + 899)['state']);

        $stale = $this->ask('documents_created', self::NOW + 901);
        $this->assertSame(['computing', '2026-11-09T10:00:00Z'], [$stale['state'], $stale['computed_at']], 'Computing again, with the last result.');
        $this->assertSame(3, $stale['data']['total_rows']);
        $this->compute(self::NOW + 905);
        $this->assertSame(['ready', '2026-11-09T10:15:05Z'], [$this->ask('documents_created', self::NOW + 906)['state'], $this->ask('documents_created', self::NOW + 906)['computed_at']]);
    }

    public function test_a_result_from_2355_is_computed_again_after_midnight(): void
    {
        $evening = (int) strtotime('2026-11-09T22:55:00Z');
        $this->ask('overdue_invoices', $evening);
        $this->assertSame('2026-11-09', $this->compute($evening)->asOf, '23:55 in Prague.');
        $this->assertSame('ready', $this->ask('overdue_invoices', $evening + 60)['state']);

        $night = $this->ask('overdue_invoices', $evening + 600);
        $this->assertSame(['computing', '2026-11-09'], [$night['state'], $night['as_of']], 'At 00:05 the as_of of the stored result is yesterday: a new day is a new fingerprint.');
        $this->assertSame('2026-11-10', $this->compute($evening + 610)->asOf);
        $this->assertSame(['ready', '2026-11-10'], [$this->ask('overdue_invoices', $evening + 620)['state'], $this->ask('overdue_invoices', $evening + 620)['as_of']]);

        $utc = $this->ask('overdue_invoices', $evening + 620, [], false, ['timezone' => 'UTC']);
        $this->assertSame('computing', $utc['state'], 'Another zone is another fingerprint.');
    }

    public function test_the_fingerprint_covers_the_settings_and_parameters_of_the_report(): void
    {
        $this->ask('overdue_invoices', self::NOW);
        $this->compute(self::NOW);
        $this->assertSame('computing', $this->ask('overdue_invoices', self::NOW + 1, [], false, ['days_ahead' => 14])['state']);
        $running = $this->store->claim(self::NOW + 1);
        $this->assertNotNull($running, 'Another days ahead, another job.');
        $this->store->finish($running->id, 'done', null, self::NOW + 1);

        $this->ask('documents_created', self::NOW, ['department_id' => 3]);
        $this->compute(self::NOW);
        $this->assertSame('ready', $this->ask('documents_created', self::NOW + 1, ['department_id' => 3], false, ['days_ahead' => 14, 'amount_field' => null])['state'], 'R2 does not depend on the settings of R1.');
        $this->assertSame('computing', $this->ask('documents_created', self::NOW + 1, ['department_id' => 4])['state']);
        $this->assertSame('computing', $this->ask('documents_created', self::NOW + 1, ['department_id' => 3, 'bucket' => 'week'])['state']);
    }

    public function test_refresh_queues_once_and_shows_the_last_result_meanwhile(): void
    {
        $this->ask('approvals_by_person', self::NOW);
        $this->compute(self::NOW);
        $refreshed = $this->ask('approvals_by_person', self::NOW + 10, [], true);
        $this->assertSame(['computing', '2026-11-09T10:00:00Z'], [$refreshed['state'], $refreshed['computed_at']]);
        $this->assertSame('computing', $this->ask('approvals_by_person', self::NOW + 11, [], true)['state']);
        $this->assertSame('computing', $this->ask('approvals_by_person', self::NOW + 12)['state'], 'Polling while the job waits.');
        $this->compute(self::NOW + 13);
        $this->assertNull($this->store->claim(self::NOW + 13), 'Two clicks of Obnovit, one job.');
        $this->assertSame(['ready', '2026-11-09T10:00:13Z'], [$this->ask('approvals_by_person', self::NOW + 14)['state'], $this->ask('approvals_by_person', self::NOW + 14)['computed_at']]);
    }

    public function test_refresh_while_the_job_runs_computes_once_more_after_it(): void
    {
        $this->ask('overdue_invoices', self::NOW);
        $running = $this->store->claim(self::NOW + 1);
        $this->assertNotNull($running);
        $this->assertSame('computing', $this->ask('overdue_invoices', self::NOW + 2, [], true)['state'], 'Obnovit after the running job read Contexico.');
        $this->assertSame('computing', $this->ask('overdue_invoices', self::NOW + 3, [], true)['state']);
        $this->store->saveResult($running, ['config' => [], 'tiles' => []], [], self::NOW + 1, self::NOW + 4);

        $meanwhile = $this->ask('overdue_invoices', self::NOW + 5);
        $this->assertSame(['computing', '2026-11-09T10:00:01Z'], [$meanwhile['state'], $meanwhile['computed_at']], 'The result older than the click is shown while the next job waits.');
        $this->compute(self::NOW + 6);
        $this->assertNull($this->store->claim(self::NOW + 6), 'Two clicks while it ran, one more job.');
        $ready = $this->ask('overdue_invoices', self::NOW + 7);
        $this->assertSame(['ready', '2026-11-09T10:00:06Z'], [$ready['state'], $ready['computed_at']]);
    }

    public function test_after_a_401_every_report_is_core_unreachable_until_the_worker_tries_again(): void
    {
        $this->ask('documents_created', self::NOW);
        $this->compute(self::NOW);
        $this->ask('overdue_invoices', self::NOW + 1);
        $worker = new Worker($this->store, fn () => new Computer(new ContexicoApi(new FakeTransport(fn () => [401, ['error' => ['code' => 'unauthenticated']]]), 'http://contexico.test', 'token', new Pacer(0.0)), $this->store));
        $this->assertStringContainsString('pausing 60 s', (string) $worker->runOnce(self::NOW + 2));

        foreach (['overdue_invoices', 'documents_created', 'approvals_by_person'] as $report) {
            $answer = $this->ask($report, self::NOW + 3);
            $this->assertSame(['error', 'core_unreachable', null], [$answer['state'], $answer['error'], $answer['data']], $report.': the token is refused, not computing.');
        }
        $this->assertSame('core_unreachable', $this->ask('documents_created', self::NOW + 4, [], true)['error'], 'Obnovit too.');
        $this->assertNull($this->store->claim(self::NOW + 4), 'Nothing is queued for the waiting worker.');
        $this->assertSame('not_configured', $this->ask('approvals_by_person', self::NOW + 4, [], false, ['approvals_report' => false])['error']);
        $after = $this->ask('documents_created', self::NOW + 62);
        $this->assertSame(['computing', null], [$after['state'], $after['data']], 'After the pause it computes again; the deleted result is not shown.');
    }

    public function test_a_failure_is_shown_until_refresh_or_fifteen_minutes(): void
    {
        $this->ask('documents_created', self::NOW);
        $job = $this->store->claim(self::NOW);
        $this->assertNotNull($job);
        $this->store->finish($job->id, 'failed', 'core_unreachable', self::NOW + 2);

        $this->assertSame(['error', 'core_unreachable', '2026-11-09'], [$this->ask('documents_created', self::NOW + 3)['state'], $this->ask('documents_created', self::NOW + 3)['error'], $this->ask('documents_created', self::NOW + 3)['as_of']]);
        $this->assertNull($this->store->claim(self::NOW + 3));
        $this->assertSame('computing', $this->ask('documents_created', self::NOW + 4, [], true)['state'], 'Obnovit tries again.');
        $again = $this->store->claim(self::NOW + 5);
        $this->assertNotNull($again);
        $this->store->finish($again->id, 'failed', 'too_many_rows', self::NOW + 6);
        $this->assertSame('too_many_rows', $this->ask('documents_created', self::NOW + 7)['error']);
        $this->assertSame('computing', $this->ask('documents_created', self::NOW + 6 + 901)['state'], 'An old failure is tried again.');
    }

    public function test_a_page_stays_under_64_kb(): void
    {
        $this->ask('overdue_invoices', self::NOW);
        $job = $this->store->claim(self::NOW);
        $this->assertNotNull($job);
        $row = fn (int $id) => ['group' => 'in_approval', 'row' => ['document_id' => 1_000_000 + $id, 'department_id' => 1_000_000, 'status' => 'in_approval', 'date' => '2026-01-01', 'days_overdue' => 312,
            'value' => ['value' => '-922337203685477.5807', 'currency' => 'CZK'], 'approval' => ['level_order' => 10, 'levels' => 10, 'activated_at' => '2026-10-20T07:00:00.000000Z', 'approver_ids' => range(1_000_000, 1_000_049)]]];
        $this->store->saveResult($job, ['config' => [], 'tiles' => []], array_map($row, range(1, 150)), self::NOW);

        $answer = $this->ask('overdue_invoices', self::NOW + 1);
        $this->assertCount(100, $answer['data']['rows']);
        $this->assertCount(100, $this->ask('overdue_invoices', self::NOW + 1, [], false, [], 1, 500)['data']['rows'], 'At most 100 rows a page.');
        $this->assertLessThan(65536, strlen((string) json_encode($answer)));
        $this->assertSame(range(1_000_000, 1_000_009), $answer['data']['rows'][0]['approval']['approver_ids'], 'Only a page too large for the core keeps fewer approvers.');

        $small = $this->ask('overdue_invoices', self::NOW + 1, [], false, [], 1, 10);
        $this->assertCount(50, $small['data']['rows'][0]['approval']['approver_ids']);
    }
}
