<?php

namespace Tests\Feature;

use App\Jobs\ArchiveCheckBatch;
use App\Jobs\GenerateThumbnail;
use App\Jobs\Queues;
use App\Models\ArchiveCheckFinding;
use App\Models\ArchiveCheckRun;
use App\Models\User;
use App\System\ArchiveCheck;
use App\System\QueueHealth;
use App\System\SystemStatus;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Concerns\BuildsArchive;
use Tests\TestCase;

/**
 * Milestone 29, part C (T7, T8): the archive check in the background runs as short batches in the attachment queue.
 * Each batch carries its run, works for at most batch_seconds and queues one successor, so one chain of batches waits
 * at a time and an attachment queued meanwhile goes between two batches (FIFO); after a crash of a batch only its retry
 * waits next to the successor and repeats nothing; a failed batch put back on the queue never starts a second chain; a
 * batch of a check that is over does nothing; a dead check releases the lock of the batches for the next one; only
 * attachment jobs stamp the start of the attachment queue.
 */
class ArchiveCheckBatchTest extends TestCase
{
    use BuildsArchive, RefreshDatabase;

    private const WORK = ['connection' => 'database', '--queue' => Queues::EXTRACTION, '--once' => true, '--stop-when-empty' => true, '--sleep' => 0];

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.inbox.enabled' => false, 'contexico.thumbnails.enabled' => false]);
    }

    /**
     * The waiting rows of the attachment queue in the order a worker takes them: the name of the job and its attempts.
     *
     * @return list<string>
     */
    private function waiting(): array
    {
        return array_values(DB::table('jobs')->where('queue', Queues::EXTRACTION)->orderBy('id')->get(['payload', 'attempts'])
            ->map(fn (object $row) => class_basename((string) json_decode((string) $row->payload, true)['displayName']).($row->attempts > 0 ? '#'.$row->attempts : ''))->all());
    }

    private function batches(): int
    {
        return count(array_filter($this->waiting(), fn (string $job) => str_starts_with($job, 'ArchiveCheckBatch')));
    }

    /**
     * Batches queued afresh (not the retry of a crashed one): never more than one, so never two chains.
     */
    private function successors(): int
    {
        return count(array_filter($this->waiting(), fn (string $job) => $job === 'ArchiveCheckBatch'));
    }

    private function backgroundCommand(): PendingCommand
    {
        $command = $this->artisan('contexico:archive-check', ['--background' => true]);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function work(): void
    {
        Artisan::call('queue:work', self::WORK);
    }

    /**
     * One batch as a worker runs it: the lock of a batch unique until processing goes when it starts.
     */
    private function runBatch(int $runId): void
    {
        ArchiveCheckBatch::releaseLock();
        (new ArchiveCheckBatch($runId))->handle(app(ArchiveCheck::class));
    }

    /**
     * @param  ArchiveCheckRun::LIGHT|ArchiveCheckRun::FULL  $kind
     */
    private function background(?int $limit = null, string $kind = ArchiveCheckRun::FULL): ArchiveCheckRun
    {
        $run = app(ArchiveCheck::class)->startInBackground($kind, 'admin', $limit);
        $this->assertNotNull($run, 'No other check runs.');

        return $run;
    }

    public function test_a_background_check_waits_queued_and_its_first_batch_goes_to_the_attachment_queue(): void
    {
        Queue::fake();
        $this->attachment('content');

        $run = $this->background();

        $this->assertSame([ArchiveCheckRun::QUEUED, 'admin', ArchiveCheckRun::FULL], [$run->status, $run->source, $run->kind]);
        Queue::assertPushedOn(Queues::EXTRACTION, ArchiveCheckBatch::class, fn (ArchiveCheckBatch $job) => $job->runId === $run->id);
        Queue::assertPushed(ArchiveCheckBatch::class, 1);
    }

    public function test_on_the_database_queue_the_batch_is_a_row_of_the_attachment_queue_and_counts_there(): void
    {
        config(['queue.default' => 'database']);
        $this->attachment('content');

        $run = $this->background();

        $row = DB::table('jobs')->sole();
        $this->assertSame(Queues::EXTRACTION, $row->queue);
        $payload = json_decode((string) $row->payload, true);
        $this->assertSame(ArchiveCheckBatch::class, $payload['displayName']);
        $this->assertSame($run->id, unserialize($payload['data']['command'])->runId);
        $this->assertSame(1, app(QueueHealth::class)->snapshot()['extraction']['waiting'], 'The section Queues counts the rows of the queue, the batch too (T7).');
    }

    public function test_one_chain_of_batches_waits_at_a_time_and_an_attachment_goes_between_two_batches(): void
    {
        config(['queue.default' => 'database', 'contexico.archive_check.batch_seconds' => 0]);
        $this->attachment('first');
        $this->attachment('second', stored: 'SECOND');
        $this->attachment('third');
        $run = $this->background();
        GenerateThumbnail::dispatch(GenerateThumbnail::FILE, 999999);

        $this->assertSame(['ArchiveCheckBatch', 'GenerateThumbnail'], $this->waiting());
        $this->work();
        $this->assertSame(['GenerateThumbnail', 'ArchiveCheckBatch'], $this->waiting(), 'The first batch did one unit and queued its one successor behind the attachment.');
        $this->assertSame(ArchiveCheckRun::RUNNING, $run->refresh()->status);
        $this->work();
        $this->assertSame(['ArchiveCheckBatch'], $this->waiting(), 'The attachment went before the second batch.');

        $batches = 2;
        while ($run->refresh()->isActive()) {
            $this->assertSame(['ArchiveCheckBatch'], $this->waiting(), "Exactly one batch waits while the check runs (batch $batches).");
            $this->work();
            $this->assertLessThan(400, ++$batches, 'The check ends.');
        }

        $this->assertSame([], $this->waiting(), 'The last batch queues no successor.');
        $this->assertSame([ArchiveCheckRun::DONE, 3], [$run->status, $run->files_done]);
        $this->assertSame(['file_hash/error'], ArchiveCheckFinding::query()->where('run_id', $run->id)->get()->map(fn (ArchiveCheckFinding $f) => "$f->kind/$f->severity")->all());
        $this->assertGreaterThan(256, $batches, 'With no time for more, every batch did one unit (256 subdirectories alone).');
    }

    public function test_a_batch_that_crashes_after_queueing_its_successor_leaves_its_retry_and_one_chain_and_doubles_nothing(): void
    {
        config(['queue.default' => 'database', 'contexico.archive_check.batch_seconds' => 0]);
        Exceptions::fake();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->attachment('first');
        $this->attachment('second', stored: 'SECOND');
        $run = $this->background();
        $crash = true;
        Event::listen(JobQueued::class, function (JobQueued $event) use (&$crash) {
            if ($crash && $event->job instanceof ArchiveCheckBatch) {
                $crash = false;

                throw new RuntimeException('The worker died right after queueing the successor.');
            }
        });

        $this->work();

        $this->assertSame(['ArchiveCheckBatch', 'ArchiveCheckBatch#1'], $this->waiting(), 'The successor and the retry of the crashed batch (T7, part 0).');
        $this->assertNotSame('root', $run->refresh()->cursor['step'] ?? 'root', 'The unit of the crashed batch was written before it queued its successor.');

        $steps = 0;
        while ($run->refresh()->isActive() || $this->batches() > 0) {
            $this->assertLessThanOrEqual(1, $this->successors(), 'Never two successors, so never two chains.');
            $this->assertLessThanOrEqual(2, $this->batches());
            Carbon::setTestNow(Carbon::now()->addSeconds(61));
            $this->work();
            $this->assertLessThan(400, ++$steps, 'The check ends.');
        }

        $this->assertSame([ArchiveCheckRun::DONE, 2], [$run->status, $run->files_done], 'Each file verified once.');
        $this->assertSame(1, ArchiveCheckFinding::query()->where('run_id', $run->id)->where('kind', ArchiveCheck::FILE_HASH)->count(), 'The retry wrote nothing twice.');
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_failed_batch_put_back_by_retry_failed_never_starts_a_second_chain(): void
    {
        config(['queue.default' => 'database', 'contexico.archive_check.batch_seconds' => 0]);
        $this->attachment('content');
        $run = app(ArchiveCheck::class)->start(ArchiveCheckRun::FULL, 'admin', null);
        $this->assertNotNull($run);

        ArchiveCheckBatch::dispatch($run->id);
        $failed = DB::table('jobs')->sole();
        $owner = unserialize(json_decode((string) $failed->payload, true)['data']['command'])->uniqueLockOwner;
        $this->assertIsString($owner, 'The batch owns its lock (trait Queueable).');
        Cache::restoreLock(UniqueLock::getKey(new ArchiveCheckBatch(0)), $owner)->release();
        DB::table('jobs')->delete();
        DB::table('failed_jobs')->insert([
            'uuid' => json_decode((string) $failed->payload, true)['uuid'], 'connection' => 'database', 'queue' => $failed->queue, 'payload' => $failed->payload,
            'exception' => 'RuntimeException: The batch failed.', 'failed_at' => Carbon::now(),
        ]);
        ArchiveCheckBatch::dispatch($run->id);
        $this->assertSame(['ArchiveCheckBatch'], $this->waiting(), 'Another chain waits meanwhile.');

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->postJson('/api/admin/system-status/retry-failed')->assertOk()->assertJsonPath('data.retried', 1);
        $this->assertSame(['ArchiveCheckBatch', 'ArchiveCheckBatch'], $this->waiting(), '"Retry failed jobs" returns the batch to the attachment queue it failed in.');

        $this->work();
        $this->work();
        $this->assertSame(['ArchiveCheckBatch'], $this->waiting(), 'The retried batch did not release the lock of the waiting successor, so its own successor was dropped: one chain.');

        $steps = 0;
        while ($run->refresh()->isActive()) {
            $this->assertSame(1, $this->batches());
            $this->work();
            $this->assertLessThan(400, ++$steps);
        }
        $this->assertSame([ArchiveCheckRun::DONE, 1], [$run->status, $run->files_done]);
        $this->assertSame([], $this->waiting());
    }

    public function test_a_batch_ends_by_its_time_also_in_the_middle_of_the_light_phase_and_the_next_one_goes_on(): void
    {
        Queue::fake();
        config(['contexico.archive_check.batch_seconds' => 0]);
        $this->attachment('content');
        $run = $this->background();

        $this->runBatch($run->id);
        $this->assertSame([ArchiveCheckRun::RUNNING, ArchiveCheckRun::PHASE_LIGHT, 'files', 0], [$run->refresh()->status, $run->phase, $run->cursor['step'] ?? null, $run->cursor['prefix'] ?? null]);
        Queue::assertPushed(ArchiveCheckBatch::class, 2);

        $this->runBatch($run->id);
        $this->assertSame(['files', 1], [$run->refresh()->cursor['step'] ?? null, $run->cursor['prefix'] ?? null], 'The next batch goes on from the cursor.');
        Queue::assertPushed(ArchiveCheckBatch::class, 3);

        config(['contexico.archive_check.batch_seconds' => 60]);
        $this->runBatch($run->id);
        $this->assertSame([ArchiveCheckRun::DONE, 1], [$run->refresh()->status, $run->files_done]);
        Queue::assertPushed(ArchiveCheckBatch::class, 3);
    }

    public function test_the_nightly_amount_limits_the_content_verified_by_the_batches(): void
    {
        Queue::fake();
        $ids = [$this->attachment(str_repeat('a', 600)), $this->attachment(str_repeat('b', 600)), $this->attachment(str_repeat('c', 600))];
        $run = $this->background(1024, ArchiveCheckRun::LIGHT);

        (new ArchiveCheckBatch($run->id))->handle(app(ArchiveCheck::class));

        $this->assertSame([ArchiveCheckRun::DONE, 2, 1200, 1024], [$run->refresh()->status, $run->files_done, $run->bytes_done, $run->hash_limit_bytes], 'At most one file beyond the amount.');
        $this->assertSame([false, false, true], array_map(fn (int $id) => DB::table('document_files')->where('id', $id)->value('verified_at') === null, $ids));
    }

    public function test_a_second_batch_of_the_same_check_is_not_queued_while_one_waits(): void
    {
        config(['queue.default' => 'database']);
        $run = app(ArchiveCheck::class)->start(ArchiveCheckRun::FULL, 'admin', null);
        $this->assertNotNull($run);

        ArchiveCheckBatch::dispatch($run->id);
        ArchiveCheckBatch::dispatch($run->id);

        $this->assertSame(['ArchiveCheckBatch'], $this->waiting());
        $this->assertContains(ShouldBeUniqueUntilProcessing::class, class_implements(ArchiveCheckBatch::class), 'Unique only until it starts, so a running batch can queue its successor.');
        $this->assertSame([3600, 'archive-check', 300, 3], [(new ArchiveCheckBatch(1))->uniqueFor, (new ArchiveCheckBatch(1))->uniqueId(), (new ArchiveCheckBatch(1))->timeout, (new ArchiveCheckBatch(1))->tries]);
    }

    public function test_a_batch_queued_in_a_transaction_that_rolls_back_is_not_queued_and_leaves_no_lock(): void
    {
        config(['queue.default' => 'database']);
        $run = app(ArchiveCheck::class)->start(ArchiveCheckRun::FULL, 'admin', null);
        $this->assertNotNull($run);

        $inside = null;
        try {
            DB::transaction(function () use ($run, &$inside) {
                ArchiveCheckBatch::dispatch($run->id);
                $inside = $this->waiting();

                throw new RuntimeException('The unit of work rolled back.');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame([], $inside, 'Queued only after the commit (ShouldQueueAfterCommit).');
        $this->assertSame([], $this->waiting());

        ArchiveCheckBatch::dispatch($run->id);
        $this->assertSame(['ArchiveCheckBatch'], $this->waiting(), 'The rollback released the lock, so the next batch is not dropped.');
    }

    public function test_a_batch_of_a_check_that_is_over_does_nothing_and_queues_nothing(): void
    {
        Queue::fake();
        $this->attachment('content');
        $done = $this->runCheck();
        $failed = $this->background();
        app(ArchiveCheck::class)->fail($failed, 'interrupted');
        $before = DB::table('archive_check_runs')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();
        $findings = DB::table('archive_check_findings')->count();
        $verified = DB::table('document_files')->pluck('verified_at')->all();
        $check = app(ArchiveCheck::class);

        foreach ([$done->id, $failed->id, 999999] as $id) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            (new ArchiveCheckBatch($id))->handle($check);
            DB::disableQueryLog();
            $this->assertCount(1, DB::getQueryLog(), 'The batch reads its run and stops before any unit of work.');
        }

        $this->assertSame($before, DB::table('archive_check_runs')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all());
        $this->assertSame([$findings, $verified], [DB::table('archive_check_findings')->count(), DB::table('document_files')->pluck('verified_at')->all()]);
        Queue::assertPushed(ArchiveCheckBatch::class, 1);
    }

    public function test_a_batch_that_failed_for_good_marks_only_its_own_active_check_failed(): void
    {
        Queue::fake();
        $done = $this->runCheck();
        $active = $this->background();

        (new ArchiveCheckBatch($done->id))->failed(new RuntimeException('late'));
        $this->assertSame(ArchiveCheckRun::DONE, $done->refresh()->status, 'A check that is over stays as it ended.');
        $this->assertSame(ArchiveCheckRun::QUEUED, $active->refresh()->status, 'Another check is not touched.');

        (new ArchiveCheckBatch($active->id))->failed(new RuntimeException('broken'));
        $this->assertSame([ArchiveCheckRun::FAILED, 'exception'], [$active->refresh()->status, $active->error]);
    }

    public function test_a_check_waiting_behind_a_long_queue_is_not_dead_and_a_dead_one_releases_the_lock_for_the_next(): void
    {
        config(['queue.default' => 'database']);
        Sanctum::actingAs(User::factory()->admin()->create());
        $old = app(ArchiveCheck::class)->start(ArchiveCheckRun::LIGHT, 'schedule', 0);
        $this->assertNotNull($old);
        DB::table('archive_check_runs')->where('id', $old->id)->update(['updated_at' => Carbon::now()->subHours(2)]);
        GenerateThumbnail::dispatch(GenerateThumbnail::FILE, 999999);
        DB::table('jobs')->update(['available_at' => Carbon::now()->subHours(2)->getTimestamp()]);

        $this->postJson('/api/admin/archive-check/run')->assertStatus(409)->assertJsonPath('code', 'already_running')->assertJsonPath('data.run.id', $old->id);
        $this->assertSame(ArchiveCheckRun::QUEUED, $old->refresh()->status, 'Something still waits in the attachment queue: its batch may be behind it.');

        DB::table('jobs')->delete();
        $this->assertTrue(Cache::lock(UniqueLock::getKey(new ArchiveCheckBatch(0)), 3600)->get(), 'The lock of a batch whose row was cleared by hand.');
        $new = $this->postJson('/api/admin/archive-check/run')->assertStatus(202)->json('data.run.id');

        $this->assertSame([ArchiveCheckRun::FAILED, 'interrupted'], [$old->refresh()->status, $old->error]);
        $this->assertSame(['ArchiveCheckBatch'], $this->waiting(), 'The first batch of the new check was not dropped.');
        $this->assertSame($new, unserialize(json_decode((string) DB::table('jobs')->sole()->payload, true)['data']['command'])->runId);
    }

    public function test_of_two_starts_at_once_one_starts_the_check(): void
    {
        Queue::fake();
        Sanctum::actingAs(User::factory()->admin()->create());
        $lock = Cache::lock(ArchiveCheck::START_LOCK, 30);
        $this->assertTrue($lock->get());

        $this->postJson('/api/admin/archive-check/run')->assertStatus(409)->assertJsonPath('code', 'already_running');
        $this->backgroundCommand()->assertExitCode(2)->run();
        $this->assertSame(0, ArchiveCheckRun::query()->count());

        $lock->release();
        $this->postJson('/api/admin/archive-check/run')->assertStatus(202);
        $this->postJson('/api/admin/archive-check/run')->assertStatus(409);
        $this->backgroundCommand()->assertExitCode(2)->run();
        $this->assertSame(1, ArchiveCheckRun::query()->count());
        Queue::assertPushed(ArchiveCheckBatch::class, 1);
    }

    public function test_only_attachment_jobs_stamp_the_start_of_the_attachment_queue(): void
    {
        config(['queue.default' => 'database']);
        $done = $this->runCheck();

        ArchiveCheckBatch::dispatch($done->id);
        $this->work();
        $this->assertSame([], $this->waiting());
        $this->assertNull(app(QueueHealth::class)->snapshot()['extraction']['last_started_at'], 'A batch of the archive check is no attachment job (T7).');

        GenerateThumbnail::dispatch(GenerateThumbnail::FILE, 999999);
        $this->work();
        $this->assertNotNull(app(QueueHealth::class)->snapshot()['extraction']['last_started_at']);
    }

    public function test_retry_failed_returns_a_failed_batch_to_the_attachment_queue_and_moves_only_attachment_jobs(): void
    {
        $payload = (string) json_encode(['uuid' => (string) Str::uuid(), 'displayName' => ArchiveCheckBatch::class, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => ['commandName' => ArchiveCheckBatch::class, 'command' => serialize(new ArchiveCheckBatch(999999))]]);
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => Queues::EXTRACTION, 'payload' => $payload, 'exception' => 'RuntimeException: x', 'failed_at' => Carbon::now()]);

        $this->assertSame(1, app(SystemStatus::class)->retryFailed());

        $this->assertSame([Queues::EXTRACTION], DB::table('jobs')->pluck('queue')->all());
        $this->assertNotContains(ArchiveCheckBatch::class, Queues::EXTRACTION_JOBS, 'A batch is no attachment job.');
        $this->assertSame([ArchiveCheckBatch::class], Queues::ARCHIVE_JOBS);
    }
}
