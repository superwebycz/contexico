<?php

namespace Tests\Feature;

use App\Jobs\RecordQueueHeartbeat;
use App\System\Heartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class HeartbeatTest extends TestCase
{
    use RefreshDatabase;

    private function beat(): void
    {
        $command = $this->artisan('contexico:heartbeat');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertSuccessful()->run();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_command_stamps_the_scheduler_and_queues_the_queue_stamp(): void
    {
        Queue::fake();
        Carbon::setTestNow('2026-10-15 12:00:00');

        $this->beat();

        $this->assertSame(['status' => 'ok', 'at' => '2026-10-15T12:00:00+00:00', 'age_seconds' => 0], app(Heartbeat::class)->status(Heartbeat::SCHEDULE));
        Queue::assertPushed(RecordQueueHeartbeat::class);
        $this->assertSame('error', app(Heartbeat::class)->status(Heartbeat::QUEUE)['status'], 'Nothing processed the queue yet.');

        (new RecordQueueHeartbeat)->handle(app(Heartbeat::class));
        $this->assertSame('ok', app(Heartbeat::class)->status(Heartbeat::QUEUE)['status']);
    }

    public function test_a_stopped_queue_holds_at_most_one_heartbeat_job_and_processing_allows_the_next(): void
    {
        config(['queue.default' => 'database']);
        Carbon::setTestNow('2026-10-15 12:00:00');

        for ($minute = 0; $minute < 30; $minute++) {
            Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00')->addMinutes($minute));
            $this->beat();
        }

        $this->assertSame(1, DB::table('jobs')->count(), 'The scheduler ran 30 times without a worker.');
        $this->assertSame('ok', app(Heartbeat::class)->status(Heartbeat::SCHEDULE)['status']);
        $this->assertSame('error', app(Heartbeat::class)->status(Heartbeat::QUEUE)['status'], 'Scheduler runs, queue does not.');

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(['status' => 'ok', 'at' => '2026-10-15T12:29:00+00:00', 'age_seconds' => 0], app(Heartbeat::class)->status(Heartbeat::QUEUE));

        Carbon::setTestNow('2026-10-15 12:30:00');
        $this->beat();
        $this->assertSame(1, DB::table('jobs')->count(), 'The next minute queues a new heartbeat.');
    }

    public function test_status_depends_on_the_age_and_a_missing_value_is_an_error(): void
    {
        $heartbeat = app(Heartbeat::class);
        $this->assertSame(['status' => 'error', 'at' => null, 'age_seconds' => null], $heartbeat->status(Heartbeat::SCHEDULE));

        Carbon::setTestNow('2026-10-15 12:00:00');
        $heartbeat->stamp(Heartbeat::SCHEDULE);

        foreach ([180 => 'ok', 181 => 'warning', 600 => 'warning', 601 => 'error', 86400 => 'error'] as $seconds => $expected) {
            Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00')->addSeconds($seconds));
            $status = $heartbeat->status(Heartbeat::SCHEDULE);
            $this->assertSame([$expected, $seconds], [$status['status'], $status['age_seconds']], "after $seconds s");
        }
    }

    public function test_repeated_beats_keep_one_row_and_the_command_is_scheduled_every_minute(): void
    {
        Queue::fake();
        $this->beat();
        $this->beat();

        $this->assertDatabaseCount('settings', 1);
        $this->assertStringContainsString("Schedule::command('contexico:heartbeat')->everyMinute()", (string) file_get_contents(base_path('routes/console.php')));
    }

    public function test_a_database_without_tables_reports_no_record_instead_of_failing(): void
    {
        Schema::shouldReceive('hasTable')->with('settings')->andReturn(false);

        $this->assertSame(['status' => 'error', 'at' => null, 'age_seconds' => null], app(Heartbeat::class)->status(Heartbeat::SCHEDULE));
    }
}
