<?php

namespace Tests\Feature;

use App\Documents\Thumbnails;
use App\Jobs\GenerateThumbnail;
use App\Jobs\Queues;
use App\Jobs\RecordQueueHeartbeat;
use App\Models\InboxItem;
use App\Storage\DocumentStorage;
use App\Storage\ThumbnailStorage;
use App\System\Heartbeat;
use App\System\QueueHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/**
 * Milestone 28, part C (T8, clarification 7): the waiting and running jobs of both queues, the start of the last
 * attachment job written by the worker that takes it, and the warning "the attachment queue is stuck" only when an
 * attachment job waits longer than 10 minutes and none started for as long.
 */
class QueueHealthTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-11-23 12:00:00';

    private int $retryAfter;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
        $this->retryAfter = (int) config('queue.connections.database.retry_after');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * A row of the jobs table: available $availableAgo seconds ago (negative = later, a delayed next attempt),
     * reserved $reservedAgo seconds ago or not at all.
     */
    private function job(string $queue, int $availableAgo, ?int $reservedAgo = null): void
    {
        $now = Carbon::now()->getTimestamp();
        DB::table('jobs')->insert(['queue' => $queue, 'payload' => '{}', 'attempts' => $reservedAgo === null ? 0 : 1, 'reserved_at' => $reservedAgo === null ? null : $now - $reservedAgo, 'available_at' => $now - $availableAgo, 'created_at' => $now - max(0, $availableAgo)]);
    }

    private function started(int $secondsAgo): void
    {
        Carbon::setTestNow(Carbon::parse(self::NOW)->subSeconds($secondsAgo));
        app(QueueHealth::class)->recordStart();
        Carbon::setTestNow(self::NOW);
    }

    /**
     * @return array{status: 'ok'|'warning', count: int, minutes: int}
     */
    private function stuck(): array
    {
        return app(QueueHealth::class)->stuck();
    }

    public function test_an_empty_queue_has_nothing_waiting_running_or_started(): void
    {
        $this->assertSame([
            'default' => ['waiting' => 0, 'running' => 0, 'oldest_wait_seconds' => null],
            'extraction' => ['waiting' => 0, 'running' => 0, 'oldest_wait_seconds' => null, 'last_started_at' => null],
        ], app(QueueHealth::class)->snapshot());
        $this->assertSame(['status' => 'ok', 'count' => 0, 'minutes' => 10], $this->stuck());
    }

    public function test_waiting_and_running_jobs_per_queue_and_an_expired_reservation_waits_again(): void
    {
        $this->job(Queues::EXTRACTION, 30);
        $this->job(Queues::EXTRACTION, 700);
        $this->job(Queues::EXTRACTION, -60);
        $this->job(Queues::EXTRACTION, 400, 100);
        $this->job(Queues::EXTRACTION, 2000, $this->retryAfter + 50);
        $this->job(Queues::EXTRACTION, 2000, $this->retryAfter);
        $this->job(Queues::DEFAULT, 20);
        $this->job(Queues::DEFAULT, 60, 5);
        $this->job('custom', 5000);
        $this->started(90);

        $this->assertSame([
            'default' => ['waiting' => 1, 'running' => 1, 'oldest_wait_seconds' => 20],
            'extraction' => ['waiting' => 5, 'running' => 1, 'oldest_wait_seconds' => 700, 'last_started_at' => Carbon::parse(self::NOW)->subSeconds(90)->toIso8601String()],
        ], app(QueueHealth::class)->snapshot(), 'Fresh, old, delayed and two expired reservations wait (a crashed worker keeps reserved_at in its row); only the reservation younger than retry_after runs; another queue name is left out.');
    }

    public function test_the_oldest_wait_of_a_crashed_worker_counts_from_the_end_of_its_reservation_and_a_delayed_attempt_has_no_age(): void
    {
        $this->job(Queues::EXTRACTION, 5000, $this->retryAfter + 120);
        $this->job(Queues::EXTRACTION, -300);

        $this->assertSame(['waiting' => 2, 'running' => 0, 'oldest_wait_seconds' => 120], array_diff_key(app(QueueHealth::class)->snapshot()['extraction'], ['last_started_at' => true]));
    }

    public function test_the_queue_is_stuck_only_when_a_job_waits_too_long_and_nothing_started_for_as_long(): void
    {
        $this->job(Queues::EXTRACTION, 11 * 60);
        $this->assertSame(['status' => 'warning', 'count' => 1, 'minutes' => 10], $this->stuck(), 'No attachment job ever started: after an upgrade or on a new installation.');

        $this->started(11 * 60);
        $this->assertSame('warning', $this->stuck()['status'], 'The last one started 11 minutes ago: nobody takes the queue.');

        $this->started(2 * 60);
        $this->assertSame(['status' => 'ok', 'count' => 0, 'minutes' => 10], $this->stuck(), 'A large batch: the last scan waits, but the workers keep starting jobs.');
    }

    public function test_the_limits_are_more_than_ten_minutes_of_waiting_and_of_silence(): void
    {
        $this->job(Queues::EXTRACTION, 600);
        $this->assertSame('ok', $this->stuck()['status'], 'Waiting exactly 10 minutes is not yet too long.');

        DB::table('jobs')->update(['available_at' => Carbon::now()->getTimestamp() - 601]);
        $this->assertSame('warning', $this->stuck()['status']);

        $this->started(600);
        $this->assertSame('ok', $this->stuck()['status'], 'A start exactly 10 minutes ago is within the last 10 minutes.');
        $this->started(601);
        $this->assertSame('warning', $this->stuck()['status']);
    }

    public function test_a_crashed_worker_leaves_a_stuck_queue_and_only_jobs_waiting_too_long_are_counted(): void
    {
        $this->job(Queues::EXTRACTION, 3000, $this->retryAfter + 11 * 60);
        $this->assertSame(['status' => 'warning', 'count' => 1, 'minutes' => 10], $this->stuck(), 'The reservation of a crashed worker expired 11 minutes ago and nobody took the job again.');

        $this->job(Queues::EXTRACTION, 12 * 60);
        $this->job(Queues::EXTRACTION, 30 * 60);
        $this->job(Queues::EXTRACTION, 60);
        $this->job(Queues::EXTRACTION, -3600);
        $this->assertSame(['status' => 'warning', 'count' => 3, 'minutes' => 10], $this->stuck());
    }

    public function test_running_delayed_and_light_jobs_never_make_the_attachment_queue_stuck(): void
    {
        $this->job(Queues::EXTRACTION, 3000, 300);
        $this->job(Queues::EXTRACTION, -3600);
        $this->job(Queues::DEFAULT, 3600);
        $this->job('custom', 3600);

        $this->assertSame(['status' => 'ok', 'count' => 0, 'minutes' => 10], $this->stuck());
    }

    public function test_the_start_is_one_row_written_again_by_every_attachment_job(): void
    {
        $this->started(300);
        $this->started(10);

        $this->assertSame(1, DB::table('settings')->where('key', QueueHealth::LAST_STARTED)->count());
        $this->assertSame(Carbon::parse(self::NOW)->subSeconds(10)->toIso8601String(), app(QueueHealth::class)->snapshot()['extraction']['last_started_at']);
    }

    public function test_the_worker_records_the_start_only_for_jobs_of_the_attachment_queue(): void
    {
        config(['queue.default' => 'database']);
        $work = ['connection' => 'database', '--once' => true, '--stop-when-empty' => true, '--sleep' => 0];

        RecordQueueHeartbeat::dispatch();
        Artisan::call('queue:work', [...$work, '--queue' => Queues::DEFAULT]);
        $this->assertSame('ok', app(Heartbeat::class)->status(Heartbeat::QUEUE)['status'], 'The light job ran.');
        $this->assertNull(app(QueueHealth::class)->snapshot()['extraction']['last_started_at'], 'A light job is no attachment job.');

        config(['queue.default' => 'sync']);
        GenerateThumbnail::dispatch(GenerateThumbnail::FILE, 999998);
        $this->assertNull(app(QueueHealth::class)->snapshot()['extraction']['last_started_at'], 'On the sync connection the queue is always "sync".');

        config(['queue.default' => 'database']);
        GenerateThumbnail::dispatch(GenerateThumbnail::FILE, 999999);
        $this->assertSame(Queues::EXTRACTION, DB::table('jobs')->sole()->queue);
        Artisan::call('queue:work', [...$work, '--queue' => Queues::EXTRACTION]);

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(Carbon::parse(self::NOW)->toIso8601String(), app(QueueHealth::class)->snapshot()['extraction']['last_started_at']);
    }

    public function test_the_start_is_recorded_before_the_job_runs_so_a_failing_or_killed_attachment_job_leaves_it_too(): void
    {
        config(['queue.default' => 'database']);
        Exceptions::fake();
        $item = InboxItem::query()->forceCreate(['status' => 'new', 'original_name' => 'sken.pdf', 'source_name' => 'sken.pdf', 'source_fingerprint' => str_repeat('a', 64), 'mime_type' => 'application/pdf']);
        $thumbnails = new class(app(DocumentStorage::class), app(ThumbnailStorage::class)) extends Thumbnails
        {
            public ?string $startedWhileRunning = null;

            public function forInboxItem(InboxItem $item): bool
            {
                $this->startedWhileRunning = app(QueueHealth::class)->snapshot()['extraction']['last_started_at'];

                throw new RuntimeException('The rendering tool timed out.');
            }
        };
        $this->app->instance(Thumbnails::class, $thumbnails);

        GenerateThumbnail::dispatch(GenerateThumbnail::INBOX, $item->id);
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => Queues::EXTRACTION, '--once' => true, '--stop-when-empty' => true, '--sleep' => 0]);

        $started = Carbon::parse(self::NOW)->toIso8601String();
        $this->assertSame($started, $thumbnails->startedWhileRunning, 'The worker writes the start when it takes the job (JobProcessing), before the job runs: a job killed after its time limit leaves it too.');
        $this->assertSame([0, 1], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()], 'The job failed (one attempt for a thumbnail).');
        Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'The rendering tool timed out.');
        $this->assertSame($started, app(QueueHealth::class)->snapshot()['extraction']['last_started_at'], 'A failed job keeps its start.');

        $this->job(Queues::EXTRACTION, 11 * 60);
        Carbon::setTestNow(Carbon::parse(self::NOW)->addMinutes(9));
        $this->assertSame('ok', $this->stuck()['status'], 'A queue whose jobs start but fail is no stuck queue.');
    }

    public function test_a_failure_to_record_the_start_is_logged_and_never_fails_the_job(): void
    {
        config(['queue.default' => 'database']);
        $this->app->instance(QueueHealth::class, new class extends QueueHealth
        {
            public function recordStart(): void
            {
                throw new RuntimeException('The settings table is not available.');
            }
        });
        $log = Log::spy();
        $processed = 0;
        Event::listen(JobProcessed::class, function () use (&$processed) {
            $processed++;
        });

        GenerateThumbnail::dispatch(GenerateThumbnail::FILE, 999999);
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => Queues::EXTRACTION, '--once' => true, '--stop-when-empty' => true, '--sleep' => 0]);

        $this->assertSame([1, 0, 0], [$processed, DB::table('jobs')->count(), DB::table('failed_jobs')->count()], 'An exception of a JobProcessing listener would fail the job (one attempt for a thumbnail).');
        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $message === 'The start of an attachment job was not recorded.' && $context === ['exception' => RuntimeException::class, 'message' => 'The settings table is not available.']);
    }
}
