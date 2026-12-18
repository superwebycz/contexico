<?php

namespace AiSuggest\Tests\Queue;

use AiSuggest\Queue\JobStore;
use PDO;
use PHPUnit\Framework\TestCase;

final class JobStoreTest extends TestCase
{
    public function test_a_repeated_event_does_not_create_a_second_job_and_jobs_are_taken_in_order(): void
    {
        $store = new JobStore(':memory:');

        $this->assertTrue($store->enqueue('evt_1', 10, 100));
        $this->assertFalse($store->enqueue('evt_1', 10, 101), 'Duplicate delivery.');
        $this->assertTrue($store->enqueue('evt_2', 11, 102));
        $this->assertSame(2, array_sum($store->counts()));

        $first = $store->claim(200);
        $this->assertNotNull($first);
        $this->assertSame([10, 'processing', 1], [$first->itemId, $first->status, $first->attempts]);
        $this->assertSame(11, $store->claim(200)?->itemId);
        $this->assertNull($store->claim(200), 'Nothing else is due.');
        $this->assertNull($store->find(999));
    }

    public function test_retries_wait_limits_do_not_count_as_attempts_and_interrupted_jobs_return(): void
    {
        $store = new JobStore(':memory:');
        $store->enqueue('evt_1', 10, 100);
        $job = $store->claim(100);
        $this->assertNotNull($job);

        $store->later($job->id, 'queued', 'retry:timeout', 160, 100);
        $this->assertNull($store->claim(159), 'Not due before the retry time.');
        $job = $store->claim(160);
        $this->assertSame(2, $job?->attempts);

        $store->later($job->id, 'waiting_limit', 'waiting_limit', 500, 160);
        $this->assertSame(1, $store->counts()['waiting_limit']);
        $job = $store->claim(500);
        $this->assertSame(2, $job?->attempts, 'Waiting for a limit is not an attempt.');

        $this->assertSame(1, $store->recoverInterrupted(600));
        $this->assertSame(['queued', 1], [$store->find($job->id)?->status, $store->find($job->id)?->attempts]);
    }

    public function test_finish_retry_failed_recent_and_purge(): void
    {
        $store = new JobStore(':memory:');
        foreach ([1, 2, 3] as $n) {
            $store->enqueue("evt_$n", $n, 100);
            $job = $store->claim(100);
            $this->assertNotNull($job);
            $store->finish($job->id, $n === 3 ? 'failed' : 'done', $n === 3 ? 'invalid_output' : 'suggested', 100 + $n, 'ollama', 'm', 40, 900);
        }

        $failed = $store->recent('failed');
        $this->assertCount(1, $failed);
        $this->assertSame(['invalid_output', 'ollama', 'm', 40, 900, 103], [$failed[0]->result, $failed[0]->provider, $failed[0]->model, $failed[0]->tokens, $failed[0]->durationMs, $failed[0]->updatedAt]);

        $this->assertSame(1, $store->retryFailed(200));
        $this->assertSame(['queued', 0], [$store->find($failed[0]->id)?->status, $store->find($failed[0]->id)?->attempts]);

        $store->recordCall(100, 10);
        $this->assertSame(['jobs' => 2, 'calls' => 1], $store->purge(100 + 31 * 86400, 30));
        $this->assertSame(1, array_sum($store->counts()), 'The queued job is kept.');
    }

    public function test_usage_counts_calls_and_tokens_in_rolling_windows(): void
    {
        $store = new JobStore(':memory:');
        $this->assertSame(['hour' => 0, 'day' => 0, 'tokens' => 0, 'hour_frees_at' => 100000, 'day_frees_at' => 100000], $store->usage(100000));

        $store->recordCall(100000 - 7200, 500);
        $store->recordCall(100000 - 60, 300);

        $this->assertSame(['hour' => 1, 'day' => 2, 'tokens' => 800, 'hour_frees_at' => 100000 - 60 + 3600, 'day_frees_at' => 100000 - 7200 + 86400], $store->usage(100000));
    }

    public function test_the_database_file_holds_only_job_metadata(): void
    {
        $directory = sys_get_temp_dir().'/ai-suggest-store-'.bin2hex(random_bytes(4));
        JobStore::inDirectory($directory.'/data')->enqueue('evt_1', 1, 1);

        $pdo = new PDO('sqlite:'.$directory.'/data/ai-suggest.sqlite');
        $columns = array_column(($pdo->query('PRAGMA table_info(jobs)') ?: throw new \RuntimeException)->fetchAll(PDO::FETCH_ASSOC), 'name');
        $this->assertSame(['id', 'event_id', 'item_id', 'status', 'attempts', 'next_attempt_at', 'result', 'provider', 'model', 'tokens', 'duration_ms', 'created_at', 'updated_at', 'dropped'], $columns, 'No column for text, prompt or answer; dropped holds reason codes only.');
        $this->assertSame('0700', substr(sprintf('%o', fileperms($directory.'/data')), -4));

        array_map('unlink', glob($directory.'/data/*') ?: []);
        rmdir($directory.'/data');
        rmdir($directory);
    }

    public function test_reason_codes_of_left_out_values_are_kept_with_the_job_and_old_databases_get_the_column(): void
    {
        $file = sys_get_temp_dir().'/ai-suggest-old-'.bin2hex(random_bytes(4)).'.sqlite';
        $old = new PDO('sqlite:'.$file);
        $old->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, event_id TEXT NOT NULL UNIQUE, item_id INTEGER NOT NULL, status TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, next_attempt_at INTEGER NOT NULL, result TEXT, provider TEXT, model TEXT, tokens INTEGER NOT NULL DEFAULT 0, duration_ms INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)');
        $old->exec("INSERT INTO jobs (event_id, item_id, status, next_attempt_at, created_at, updated_at) VALUES ('evt_old', 7, 'done', 1, 1, 1)");
        unset($old);

        $store = new JobStore($file);
        $this->assertSame([], $store->find(1)?->dropped, 'An existing database gets the column; old jobs have no codes.');
        $store->enqueue('evt_1', 8, 100);
        $job = $store->claim(100);
        $this->assertNotNull($job);
        $store->finish($job->id, 'done', 'suggested', 101, 'fake', 'm', 10, 5, ['amount_net' => 'invalid_value', '#2' => 'not_a_field_of_type']);
        $store->finish(1, 'done', 'suggested', 102);

        $this->assertSame(['amount_net' => 'invalid_value', '#2' => 'not_a_field_of_type'], $store->find($job->id)?->dropped);
        $this->assertSame([$job->id], array_map(fn ($j) => $j->id, $store->recentDropped()), 'Only jobs with codes are listed.');
        array_map('unlink', glob($file.'*') ?: []);
    }

    public function test_serve_and_worker_starting_at_the_same_moment_on_a_new_file_both_get_the_queue(): void
    {
        $code = 'require "'.dirname(__DIR__, 2).'/vendor/autoload.php"; new AiSuggest\Queue\JobStore($argv[1]);';
        for ($round = 0; $round < 12; $round++) {
            $file = sys_get_temp_dir().'/ai-suggest-race-'.bin2hex(random_bytes(4)).'.sqlite';
            $processes = [];
            for ($i = 0; $i < 2; $i++) {
                $process = proc_open([PHP_BINARY, '-r', $code, $file], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
                $this->assertIsResource($process);
                $processes[] = [$process, $pipes[2]];
            }
            foreach ($processes as [$process, $errors]) {
                $output = (string) stream_get_contents($errors);
                fclose($errors);
                $this->assertSame(0, proc_close($process), $output);
            }
            $info = (new PDO('sqlite:'.$file))->query('PRAGMA table_info(jobs)');
            $this->assertNotFalse($info);
            $this->assertContains('dropped', array_column($info->fetchAll(PDO::FETCH_ASSOC), 'name'));
            unset($info);
            array_map('unlink', glob($file.'*') ?: []);
        }
    }
}
