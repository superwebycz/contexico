<?php

namespace Reports\Tests\Store;

use PHPUnit\Framework\TestCase;
use Reports\Store\Job;
use Reports\Store\Store;

final class StoreTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private function enqueue(Store $store, string $fingerprint, string $slot = 'slot'): bool
    {
        return $store->enqueue('report', $fingerprint, $slot, 'documents_created', ['from' => '2026-11-01'], ['timezone' => 'UTC'], '2026-11-09', self::NOW);
    }

    public function test_one_queued_job_per_fingerprint_and_one_running_job_at_a_time(): void
    {
        $store = new Store(':memory:');
        $this->assertTrue($this->enqueue($store, 'a'));
        $this->assertFalse($this->enqueue($store, 'a'), 'Deduplicated while queued.');
        $this->assertTrue($this->enqueue($store, 'b'));

        $first = $store->claim(self::NOW);
        $this->assertInstanceOf(Job::class, $first);
        $this->assertSame(['a', 'running', ['from' => '2026-11-01'], ['timezone' => 'UTC'], '2026-11-09'], [$first->fingerprint, $first->status, $first->params, $first->settings, $first->asOf]);
        $this->assertNull($store->claim(self::NOW), 'Never two running jobs.');
        $this->assertTrue($store->pending('b'));

        $store->finish($first->id, 'failed', 'core_unreachable', self::NOW + 5);
        $this->assertSame(['failed', 'core_unreachable', self::NOW + 5], [$store->lastJob('a')?->status, $store->lastJob('a')?->error, $store->lastJob('a')?->finishedAt]);
        $this->assertFalse($store->pending('a'));
        $this->assertTrue($this->enqueue($store, 'a'), 'A finished fingerprint may be queued again.');
        $this->assertSame('b', $store->claim(self::NOW)?->fingerprint);
        $this->assertNull($store->lastJob('none'));
    }

    public function test_a_refresh_while_the_job_runs_queues_one_more_after_it(): void
    {
        $store = new Store(':memory:');
        $this->enqueue($store, 'a');
        $running = $store->claim(self::NOW);
        $this->assertNotNull($running);
        $this->assertTrue($this->enqueue($store, 'a'), 'The running job may have read Contexico before the click.');
        $this->assertFalse($this->enqueue($store, 'a'), 'One more, not two.');
        $this->assertNull($store->claim(self::NOW + 1), 'Never two running jobs.');

        $store->saveResult($running, [], [], self::NOW, self::NOW + 4);
        $this->assertTrue($store->pending('a'));
        $next = $store->claim(self::NOW + 5);
        $this->assertNotNull($next);
        $this->assertSame(['a', 'running'], [$next->fingerprint, $next->status]);
        $this->assertNotSame($running->id, $next->id);
        $this->assertSame(self::NOW, $store->result('a')['computed_at'] ?? null, 'A result counts from the start of its job.');
    }

    public function test_the_file_is_readable_only_by_the_module_also_in_an_open_directory(): void
    {
        $directory = sys_get_temp_dir().'/reports-mode-'.bin2hex(random_bytes(4));
        mkdir($directory, 0755);
        try {
            $store = Store::inDirectory($directory);
            $store->setState('worker_seen_at', '1');
            $files = ['reports.sqlite', 'reports.sqlite-wal', 'reports.sqlite-shm'];
            $this->assertSame(array_fill(0, 3, '0600'), array_map(fn (string $file) => substr(sprintf('%o', fileperms($directory.'/'.$file)), -4), $files));
        } finally {
            array_map('unlink', glob($directory.'/*') ?: []);
            rmdir($directory);
        }
    }

    public function test_an_interrupted_job_goes_back_to_the_queue(): void
    {
        $store = new Store(':memory:');
        $this->enqueue($store, 'a');
        $job = $store->claim(self::NOW);
        $this->assertNotNull($job);
        $store->requeue($job->id);
        $again = $store->claim(self::NOW);
        $this->assertSame($job->id, $again?->id);
        $this->assertSame(1, $store->recoverInterrupted());
        $this->assertSame($job->id, $store->claim(self::NOW)?->id);
    }

    public function test_results_replace_older_ones_of_the_slot_and_are_read_by_page_and_group(): void
    {
        $store = new Store(':memory:');
        $this->enqueue($store, 'day-1');
        $first = $store->claim(self::NOW);
        $this->assertNotNull($first);
        $store->saveResult($first, ['tiles' => ['total' => 1]], [['group' => '', 'row' => ['n' => 1]]], self::NOW, self::NOW + 3);
        $this->assertSame(['done', self::NOW + 3, self::NOW], [$store->lastJob('day-1')?->status, $store->lastJob('day-1')?->finishedAt, $store->result('day-1')['computed_at'] ?? null]);

        $this->enqueue($store, 'day-2');
        $second = $store->claim(self::NOW + 10);
        $this->assertNotNull($second);
        $rows = array_map(fn (int $n) => ['group' => $n % 2 === 0 ? 'even' : 'odd', 'row' => ['n' => $n, 'name' => 'Č']], range(1, 7));
        $store->saveResult($second, ['tiles' => ['total' => 7]], $rows, self::NOW + 20);

        $this->assertNull($store->result('day-1'), 'The older result of the slot is gone.');
        $latest = $store->latest('slot');
        $this->assertSame(['as_of' => '2026-11-09', 'computed_at' => self::NOW + 20, 'head' => ['tiles' => ['total' => 7]]], array_diff_key((array) $latest, ['id' => true]));
        $this->assertSame($latest, $store->result('day-2'));
        $id = (int) ($latest['id'] ?? 0);
        $this->assertSame([3, 4], array_column($store->rows($id, null, 2, 2), 'n'));
        $this->assertSame([3, 5, 7], array_column($store->rows($id, 'odd', 1, 10), 'n'));
        $this->assertSame([7, 3], [$store->countRows($id, null), $store->countRows($id, 'even')]);
        $this->assertSame('Č', $store->rows($id, null, 0, 1)[0]['name']);
    }

    public function test_catalogue_state_and_cleaning(): void
    {
        $directory = sys_get_temp_dir().'/reports-store-'.bin2hex(random_bytes(4));
        $store = Store::inDirectory($directory);
        $this->assertNull($store->catalog());
        $store->saveCatalog([['id' => 1, 'code' => 'fa']], self::NOW);
        $store->saveCatalog([['id' => 2, 'code' => 'fv']], self::NOW + 1);
        $this->assertSame(['types' => [['id' => 2, 'code' => 'fv']], 'fetched_at' => self::NOW + 1], $store->catalog());
        $store->setState('worker_seen_at', '5');
        $store->setState('worker_seen_at', '6');
        $this->assertSame(['6', null], [$store->state('worker_seen_at'), $store->state('none')]);

        $this->enqueue($store, 'old');
        $old = $store->claim(self::NOW - 8 * 86400);
        $this->assertNotNull($old);
        $store->saveResult($old, [], [['group' => '', 'row' => []]], self::NOW - 8 * 86400);
        $this->enqueue($store, 'fresh', 'other');
        $fresh = $store->claim(self::NOW);
        $this->assertNotNull($fresh);
        $store->saveResult($fresh, [], [], self::NOW);
        $store->housekeeping(self::NOW);
        $this->assertNull($store->result('old'));
        $this->assertNull($store->lastJob('old'), 'Finished jobs older than a day are removed.');
        $this->assertNotNull($store->result('fresh'));

        $this->enqueue($store, 'queued');
        $this->assertSame(['results' => 1, 'jobs' => 2], $store->purge());
        $this->assertSame([null, null], [$store->catalog(), $store->result('fresh')]);
        $this->assertSame('0700', substr(sprintf('%o', fileperms($directory)), -4));

        $again = Store::inDirectory($directory);
        $this->assertSame('6', $again->state('worker_seen_at'), 'The schema is created only once.');
        array_map('unlink', glob($directory.'/*') ?: []);
        rmdir($directory);
    }

    public function test_a_401_forgets_results_and_catalogue_but_keeps_jobs(): void
    {
        $store = new Store(':memory:');
        $this->enqueue($store, 'a');
        $job = $store->claim(self::NOW);
        $this->assertNotNull($job);
        $store->saveResult($job, [], [['group' => '', 'row' => []]], self::NOW);
        $store->saveCatalog([], self::NOW);
        $store->forgetData();
        $this->assertSame([null, null, 'done'], [$store->result('a'), $store->catalog(), $store->lastJob('a')?->status]);

        $this->assertNull($store->authPausedUntil(self::NOW));
        $store->setState('auth_pause_until', (string) (self::NOW + 60));
        $this->assertSame([self::NOW + 60, null], [$store->authPausedUntil(self::NOW + 59), $store->authPausedUntil(self::NOW + 60)]);
    }
}
