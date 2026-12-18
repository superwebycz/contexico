<?php

namespace Tests\Feature;

use App\Jobs\Queues;
use App\Jobs\RecordQueueHeartbeat;
use App\Providers\AppServiceProvider;
use App\System\Heartbeat;
use ErrorException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Milestone 28, part C (T7, clarification 1): every queue worker lowers its own priority once when it starts, so the
 * web goes first. The test process never lowers its own priority: the call goes through a seam, and the real
 * proc_nice() runs only in a forked child.
 */
class WorkerPriorityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<int>
     */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        AppServiceProvider::$lowerPriority = function (int $increment): bool {
            $this->calls[] = $increment;

            return true;
        };
    }

    protected function tearDown(): void
    {
        AppServiceProvider::$lowerPriority = null;
        parent::tearDown();
    }

    private function workerStarts(): void
    {
        event(new WorkerStarting('database', Queues::EXTRACTION, new WorkerOptions));
    }

    public function test_a_starting_worker_lowers_its_priority_by_the_configured_value(): void
    {
        $this->assertSame(5, config('contexico.queue.nice'), 'A constant without env (clarification 1).');

        $this->workerStarts();
        config(['contexico.queue.nice' => 7]);
        $this->workerStarts();
        config(['contexico.queue.nice' => 0]);
        $this->workerStarts();

        $this->assertSame([5, 7], $this->calls, 'Once per start; 0 changes nothing.');
    }

    public function test_a_failing_proc_nice_never_stops_the_worker(): void
    {
        AppServiceProvider::$lowerPriority = function (int $increment): bool {
            $this->calls[] = $increment;

            throw new ErrorException('proc_nice(): Only a super user may attempt to increase the priority of a process');
        };
        config(['queue.default' => 'database']);
        RecordQueueHeartbeat::dispatch();

        $async = pcntl_async_signals();

        try {
            $exit = Artisan::call('queue:work', ['connection' => 'database', '--queue' => Queues::DEFAULT, '--stop-when-empty' => true, '--sleep' => 0, '--timeout' => 0, '--memory' => 4096]);
        } finally {
            foreach ([SIGQUIT, SIGTERM, SIGINT, SIGUSR2, SIGCONT, SIGALRM] as $signal) {
                pcntl_signal($signal, SIG_DFL);
            }
            pcntl_async_signals($async);
        }

        $this->assertSame([0, [5]], [$exit, $this->calls], 'The worker (a daemon, as under the supervisor) raised WorkerStarting once and went on.');
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame('ok', app(Heartbeat::class)->status(Heartbeat::QUEUE)['status'], 'The job ran.');
    }

    public function test_a_worker_with_once_keeps_its_priority(): void
    {
        config(['queue.default' => 'database']);
        RecordQueueHeartbeat::dispatch();

        Artisan::call('queue:work', ['connection' => 'database', '--queue' => Queues::DEFAULT, '--once' => true, '--sleep' => 0]);

        $this->assertSame([[], 0], [$this->calls, DB::table('jobs')->count()], 'queue:work --once (the children of queue:listen in composer dev) raises no WorkerStarting.');
    }

    public function test_without_the_seam_the_real_proc_nice_lowers_the_priority_of_the_worker_process(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('pcntl_getpriority')) {
            $this->markTestSkipped('pcntl is needed to lower the priority of a child only.');
        }
        AppServiceProvider::$lowerPriority = null;
        $before = (int) pcntl_getpriority();
        $directory = storage_path('framework/testing/worker-priority-'.getmypid().'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($directory);

        try {
            $child = pcntl_fork();
            if ($child === 0) {
                try {
                    $this->workerStarts();
                    file_put_contents($directory.'/priority', (string) pcntl_getpriority());
                } finally {
                    posix_kill(posix_getpid(), SIGKILL);
                }
            }
            $this->assertGreaterThan(0, $child);
            pcntl_waitpid($child, $status);

            $this->assertSame((string) min(19, $before + 5), (string) @file_get_contents($directory.'/priority'), 'proc_nice(5) in the worker (clarification 1).');
            $this->assertSame($before, (int) pcntl_getpriority(), 'The test process keeps its priority.');
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
