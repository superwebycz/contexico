<?php

namespace Reports\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Reports\Contexico\ContexicoApi;
use Reports\Contexico\Pacer;
use Reports\Report\Computer;
use Reports\Store\Store;
use Reports\Tests\Support\FakeTransport;
use Reports\Tests\Support\Fixtures;
use Reports\Worker\Worker;

final class WorkerTest extends TestCase
{
    private const NOW = Fixtures::NOW;

    private Store $store;

    protected function setUp(): void
    {
        $this->store = new Store(':memory:');
    }

    private function worker(FakeTransport $transport, ?Pacer $pacer = null): Worker
    {
        $pacer ??= new Pacer(0.0);

        return new Worker($this->store, fn () => new Computer(new ContexicoApi($transport, 'http://contexico.test', 'token', $pacer), $this->store));
    }

    private function queue(string $fingerprint, string $report = 'approvals_by_person'): void
    {
        $this->store->enqueue('report', $fingerprint, 'slot-'.$fingerprint, $report, ['from' => '2026-11-01', 'to' => '2026-11-09', 'bucket' => 'month', 'department_id' => null], ['timezone' => 'UTC'], '2026-11-09', self::NOW);
    }

    public function test_jobs_one_after_another_with_a_pause_between_requests(): void
    {
        $transport = FakeTransport::paths(['/catalog/document-types' => Fixtures::catalog(), '/stats/decisions' => ['data' => []], '/stats/documents' => ['data' => [['period' => '2026-11-01', 'document_type_id' => 1, 'count' => 2]]]]);
        $clock = 0.0;
        $slept = [];
        $pacer = new Pacer(1.0, function () use (&$clock): float {
            return $clock;
        }, function (float $seconds) use (&$clock, &$slept): void {
            $slept[] = $seconds;
            $clock += $seconds;
        });
        $worker = $this->worker($transport, $pacer);
        $this->queue('a');
        $this->queue('b', 'documents_created');
        $this->store->enqueue(Store::CATALOG, Store::CATALOG, Store::CATALOG, '', [], [], '', self::NOW);

        $this->assertStringContainsString('approvals_by_person done (0 rows)', (string) $worker->runOnce(self::NOW));
        $this->assertStringContainsString('documents_created done (1 rows)', (string) $worker->runOnce(self::NOW));
        $this->assertStringContainsString('catalog refreshed (2 types)', (string) $worker->runOnce(self::NOW));
        $this->assertNull($worker->runOnce(self::NOW));
        $this->assertSame(['/catalog/document-types', '/stats/decisions', '/catalog/document-types', '/stats/documents', '/catalog/document-types'], array_column($transport->requests, 'path'));
        $this->assertSame([1.0, 1.0, 1.0, 1.0], $slept, 'Five requests, one a second, also across jobs.');
        $this->assertSame(2, (int) ($this->store->result('b')['head']['tiles']['total'] ?? 0));
    }

    public function test_a_result_counts_from_the_start_of_its_job(): void
    {
        $this->queue('a');
        $worker = $this->worker(FakeTransport::paths(['/catalog/document-types' => ['data' => []], '/stats/decisions' => ['data' => []]]));
        $this->assertNotNull($worker->runOnce(self::NOW, fn (): int => self::NOW + 9));
        $this->assertSame([self::NOW, self::NOW + 9], [$this->store->result('a')['computed_at'] ?? null, $this->store->lastJob('a')?->finishedAt], 'Data changed while the job ran may be missing: "Aktualizováno" shows when it started.');
    }

    public function test_a_running_job_blocks_the_next_one(): void
    {
        $this->queue('a');
        $this->queue('b');
        $running = $this->store->claim(self::NOW);
        $this->assertNotNull($running);
        $this->assertNull($this->worker(FakeTransport::paths([]))->runOnce(self::NOW), 'One job at a time.');
    }

    public function test_errors_close_the_job_with_the_error_of_the_page(): void
    {
        $this->queue('a', 'documents_created');
        $worker = $this->worker(new FakeTransport(fn (string $path): array => $path === '/catalog/document-types' ? [200, ['data' => []]] : [422, ['error' => ['code' => 'too_many_rows']]]));
        $this->assertStringContainsString('documents_created failed: too_many_rows (contexico 422 too_many_rows)', (string) $worker->runOnce(self::NOW));
        $this->assertSame(['failed', 'too_many_rows'], [$this->store->lastJob('a')?->status, $this->store->lastJob('a')?->error]);

        $this->store->enqueue(Store::CATALOG, Store::CATALOG, Store::CATALOG, '', [], [], '', self::NOW);
        $this->assertStringContainsString('catalog failed: contexico 500', (string) $this->worker(new FakeTransport(fn () => [500, []]))->runOnce(self::NOW));
        $this->assertSame('core_unreachable', $this->store->lastJob(Store::CATALOG)?->error);
    }

    public function test_401_deletes_the_stored_data_and_pauses_longer_each_time(): void
    {
        $this->store->saveCatalog([['id' => 1]], self::NOW);
        $this->queue('done');
        $done = $this->store->claim(self::NOW);
        $this->assertNotNull($done);
        $this->store->saveResult($done, [], [], self::NOW);
        $worker = $this->worker(new FakeTransport(fn () => [401, ['error' => ['code' => 'unauthenticated']]]));

        $this->queue('a');
        $this->assertStringContainsString('pausing 60 s', (string) $worker->runOnce(self::NOW));
        $this->assertSame([null, null, 'core_unreachable'], [$this->store->catalog(), $this->store->result('done'), $this->store->lastJob('a')?->error]);
        $this->assertSame(self::NOW + 60, $worker->pausedUntil(self::NOW));
        $this->assertNull($worker->pausedUntil(self::NOW + 60));

        $this->queue('b');
        $this->assertStringContainsString('pausing 120 s', (string) $worker->runOnce(self::NOW + 60));
        $this->queue('c');
        $this->assertStringContainsString('pausing 240 s', (string) $worker->runOnce(self::NOW + 200));

        $this->queue('d');
        $this->worker(FakeTransport::paths(['/catalog/document-types' => ['data' => []], '/stats/decisions' => ['data' => []]]))->runOnce(self::NOW + 500);
        $this->queue('e');
        $this->assertStringContainsString('pausing 60 s', (string) $worker->runOnce(self::NOW + 600), 'A success starts the pauses again.');
    }

    public function test_a_stop_while_waiting_puts_the_job_back(): void
    {
        $this->queue('a');
        $worker = $this->worker(new FakeTransport(fn () => [429, [], ['Retry-After' => '30']]), new Pacer(0.0, null, fn () => null, fn () => true));
        $this->assertStringContainsString('interrupted, back in the queue', (string) $worker->runOnce(self::NOW));
        $this->assertSame('queued', $this->store->lastJob('a')?->status);
    }
}
