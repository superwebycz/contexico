<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\User;
use App\System\ServiceSupervisor;
use App\System\StartupServices;
use App\System\WorkerCount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Services at startup: the administrator switches fixed services on and off in Settings, contexico:services keeps
 * them running. The tests use a short PHP script in place of the real services and a fake crontab.
 */
class StartupServicesTest extends TestCase
{
    use RefreshDatabase;

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = 'storage/framework/testing/services-'.getmypid();
        File::ensureDirectoryExists(base_path($this->dir));
        file_put_contents(base_path($this->dir.'/sleeper.php'), '<?php echo "ready\n"; sleep(30);');
        file_put_contents(base_path($this->dir.'/quitter.php'), '<?php exit(3);');
        file_put_contents(base_path($this->dir.'/worker.php'), self::WORKER);
        config(['contexico.services.path' => base_path($this->dir.'/no-descriptions'), 'contexico.services.status_file' => base_path($this->dir.'/status.json'), 'contexico.services.lock_file' => base_path($this->dir.'/services.lock')]);
    }

    protected function tearDown(): void
    {
        app(ServiceSupervisor::class)->stopAll();
        File::deleteDirectory(base_path($this->dir));
        parent::tearDown();
    }

    /**
     * An attachment worker: on SIGTERM it finishes its "attachment" for one more second (a loop until the deadline,
     * since SIGTERM cuts a PHP sleep() short), unless a file stubborn-<name> exists; then it ignores SIGTERM. It notes
     * every SIGTERM in term-<name>.log and marks ready-<name> once it listens to signals.
     */
    private const WORKER = <<<'PHP'
        <?php
        pcntl_async_signals(true);
        $name = substr((string) ($argv[1] ?? ''), strlen('--name='));
        $stopAt = null;
        pcntl_signal(SIGTERM, function () use ($name, &$stopAt) {
            file_put_contents(__DIR__.'/term-'.$name.'.log', "term\n", FILE_APPEND);
            if (! file_exists(__DIR__.'/stubborn-'.$name)) {
                $stopAt ??= microtime(true) + 1.0;
            }
        });
        touch(__DIR__.'/ready-'.$name);
        echo "ready\n";
        $end = microtime(true) + 60;
        while (microtime(true) < $end && ($stopAt === null || microtime(true) < $stopAt)) {
            usleep(20000);
        }
        PHP;

    /**
     * @param  array<string, array{0: string, 1: bool}>  $services  key => [script, default]
     */
    private function services(array $services): void
    {
        config(['contexico.services.list' => array_map(fn (array $s) => ['command' => ['{php}', $s[0]], 'cwd' => $this->dir, 'default' => $s[1], 'detect' => '/(^|\x00)'.preg_quote($s[0], '/').'$/'], $services)]);
        $this->app->forgetInstance(ServiceSupervisor::class);
        $this->app->singleton(ServiceSupervisor::class);
    }

    public function test_only_an_administrator_sees_and_switches_the_services_and_a_change_is_audited(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/services')->assertForbidden();
        $this->putJson('/api/admin/services/queue', ['enabled' => false])->assertForbidden();

        Sanctum::actingAs($admin);
        $services = $this->getJson('/api/admin/services')->assertOk()->json('data.services');
        $this->assertSame(['queue', 'scheduler', 'web'], array_column($services, 'key'));
        $this->assertSame([true, true, false], array_column($services, 'enabled'), 'Queue and scheduler are on by default.');
        $this->assertFalse($this->getJson('/api/admin/services')->json('data.supervisor.running'));

        $this->putJson('/api/admin/services/web', ['enabled' => true])->assertOk()->assertJsonPath('data.services.2.enabled', true);
        $this->putJson('/api/admin/services/web', ['enabled' => true])->assertOk();
        $this->putJson('/api/admin/services/web', ['enabled' => 'yes'])->assertUnprocessable();
        $this->putJson('/api/admin/services/rm_rf', ['enabled' => true])->assertNotFound();
        $this->assertSame(1, DB::table('audit_events')->where('event', 'settings.updated')->where('context->key', 'service.web')->count(), 'Only a real change is audited.');
        $this->actingAs($admin, 'web')->get('/settings')->assertOk()->assertSee('id="setting-services"', false)->assertSee(__('dms.settings.services.title'));
    }

    public function test_the_web_service_runs_several_server_processes(): void
    {
        $command = app(StartupServices::class)->command('web', 'php');

        $this->assertSame(['php', 'artisan', 'serve'], array_slice($command['command'], 0, 3));
        $this->assertContains('--no-reload', $command['command'], 'Without --no-reload Laravel ignores PHP_CLI_SERVER_WORKERS.');
        $this->assertSame(['PHP_CLI_SERVER_WORKERS' => '2'], $command['env']);
        $this->assertSame([], app(StartupServices::class)->command('queue', 'php')['env']);
    }

    public function test_other_services_come_from_files_in_the_services_path_and_bad_files_are_reported(): void
    {
        $path = base_path($this->dir.'/described');
        File::ensureDirectoryExists($path);
        config(['contexico.services.path' => $path]);
        file_put_contents($path.'/model_server.json', (string) json_encode(['name' => ['cs' => 'Lokální modely', 'en' => 'Local models'], 'command' => ['{php}', 'sleeper.php'], 'cwd' => base_path($this->dir), 'env' => ['MODEL_HOST' => '127.0.0.1']]));
        file_put_contents($path.'/queue.json', (string) json_encode(['command' => ['{php}', 'x.php'], 'cwd' => '/tmp']));
        file_put_contents($path.'/relative.json', (string) json_encode(['command' => ['{php}', 'x.php'], 'cwd' => 'tmp']));
        file_put_contents($path.'/broken.json', '{');
        file_put_contents($path.'/Bad-Name.json', (string) json_encode(['command' => ['x'], 'cwd' => '/tmp']));
        Sanctum::actingAs(User::factory()->admin()->create());

        $data = $this->getJson('/api/admin/services')->assertOk()->json('data');
        $this->assertSame(['queue', 'scheduler', 'web', 'model_server'], array_column($data['services'], 'key'));
        $this->assertSame('Lokální modely', $data['services'][3]['name']);
        $this->assertFalse($data['services'][3]['enabled'], 'A described service is off until the administrator switches it on.');
        $this->assertTrue($data['services'][3]['available']);
        $this->assertSame(['Bad-Name.json: the file name must be a-z, 0-9 and _ (2 to 40 characters)', 'broken.json: not valid JSON', 'queue.json: the name is taken by a built-in service', 'relative.json: cwd must be an absolute path'], $data['problems']);
        $this->assertSame(['MODEL_HOST' => '127.0.0.1'], app(StartupServices::class)->command('model_server', PHP_BINARY)['env']);
        $this->putJson('/api/admin/services/model_server', ['enabled' => true])->assertOk()->assertJsonPath('data.services.3.enabled', true);
    }

    public function test_the_supervisor_starts_what_is_on_stops_what_is_off_and_leaves_a_hand_started_service_alone(): void
    {
        $this->services(['sleeper' => ['sleeper.php', true], 'off' => ['sleeper.php', false]]);
        $supervisor = app(ServiceSupervisor::class);
        $services = app(StartupServices::class);

        $supervisor->tick(PHP_BINARY);
        $pids = $services->runningPids('sleeper');
        $this->assertCount(1, $pids, 'The switched on service runs once; the switched off one is not started.');
        $overview = $services->overview();
        $this->assertTrue($overview['supervisor']['running']);
        $this->assertTrue($overview['services'][0]['managed']);

        DB::table('settings')->updateOrInsert(['key' => 'service.sleeper'], ['value' => 'false', 'updated_at' => now(), 'created_at' => now()]);
        $supervisor->tick(PHP_BINARY);
        $this->assertSame([], $services->runningPids('sleeper'), 'Switched off: stopped.');

        $manual = new Process([PHP_BINARY, 'sleeper.php'], base_path($this->dir));
        $manual->start();
        usleep(300000);
        DB::table('settings')->where('key', 'service.sleeper')->update(['value' => 'true']);
        $supervisor->tick(PHP_BINARY);
        $this->assertSame([$manual->getPid()], $services->runningPids('sleeper'), 'A service started by hand is not started twice.');
        $this->assertSame('running_outside', $services->supervisorStatus()['services']['sleeper']['error']);
        $manual->stop(1);
    }

    public function test_a_service_that_keeps_exiting_is_started_again_after_a_pause(): void
    {
        $this->services(['quitter' => ['quitter.php', true]]);
        $supervisor = app(ServiceSupervisor::class);
        $supervisor->tick(PHP_BINARY);
        usleep(500000);
        $supervisor->tick(PHP_BINARY);

        $state = app(StartupServices::class)->supervisorStatus()['services']['quitter'];
        $this->assertSame(1, $state['restarts']);
        $this->assertSame('exited_3', $state['error']);
        $this->assertNull($state['pid'], 'Waiting for the pause, not started again at once.');
        $this->assertFileExists(storage_path('logs/service-quitter.log'));
    }

    public function test_the_command_runs_one_pass_and_stops_what_it_started(): void
    {
        $this->services(['sleeper' => ['sleeper.php', true]]);

        $this->assertSame(0, Artisan::call('contexico:services', ['--once' => true]));
        $this->assertSame([], app(StartupServices::class)->runningPids('sleeper'));
        $this->assertNull(app(StartupServices::class)->supervisorStatus()['heartbeat'], 'Stopped supervisor: no heartbeat.');
    }

    public function test_the_supervisor_keeps_running_when_the_database_is_not_up_yet(): void
    {
        $this->app->instance(ServiceSupervisor::class, new class(app(StartupServices::class)) extends ServiceSupervisor
        {
            public function tick(string $php): void
            {
                throw new \RuntimeException('Connection refused');
            }
        });

        $this->assertSame(0, Artisan::call('contexico:services', ['--once' => true]));
        $this->assertStringContainsString('check failed, trying again in the next pass: Connection refused', Artisan::output());
    }

    public function test_install_adds_one_reboot_entry_to_the_crontab_and_uninstall_removes_it(): void
    {
        $bin = base_path($this->dir.'/bin');
        File::ensureDirectoryExists($bin);
        $table = base_path($this->dir.'/crontab.txt');
        file_put_contents($table, "0 3 * * * backup.sh\n");
        file_put_contents($bin.'/crontab', "#!/bin/sh\nif [ \"\$1\" = \"-l\" ]; then cat '$table'; else cat > '$table'; fi\n");
        chmod($bin.'/crontab', 0755);
        $path = (string) getenv('PATH');
        putenv('PATH='.$bin.':'.$path);

        try {
            Artisan::call('contexico:services', ['--install' => true]);
            $this->assertStringContainsString('The supervisor starts at boot', Artisan::output());
            Artisan::call('contexico:services', ['--install' => true]);
            $lines = file($table, FILE_IGNORE_NEW_LINES) ?: [];
            $this->assertSame('0 3 * * * backup.sh', $lines[0], 'Other entries stay.');
            $this->assertCount(2, $lines, 'Installing twice adds one entry.');
            $this->assertStringStartsWith('@reboot cd ', $lines[1]);
            $this->assertStringContainsString('artisan contexico:services', $lines[1]);

            Artisan::call('contexico:services', ['--uninstall' => true]);
            $this->assertStringContainsString('was removed', Artisan::output());
            $this->assertSame(['0 3 * * * backup.sh'], file($table, FILE_IGNORE_NEW_LINES));
        } finally {
            putenv('PATH='.$path);
        }
    }

    /**
     * The queue of these tests: sleeper.php is the light worker, $worker the attachment workers 1 to 4. Automatic is
     * 2 (a fake machine of 4 processors and 8 GB available) and the logs go to a temporary storage, never to the logs
     * of the queue of the dev instance.
     */
    private function queue(string $worker = 'worker.php'): void
    {
        $this->app->useStoragePath(base_path($this->dir.'/storage'));
        File::ensureDirectoryExists(storage_path('logs'));
        $proc = base_path($this->dir.'/proc');
        File::ensureDirectoryExists($proc.'/self');
        file_put_contents($proc.'/self/status', "Cpus_allowed_list:\t0-3\n");
        file_put_contents($proc.'/meminfo', "MemAvailable:    8388608 kB\n");
        $this->app->instance(WorkerCount::class, new WorkerCount($proc, base_path($this->dir.'/cgroup')));
        config(['contexico.services.list' => ['queue' => [
            'command' => ['{php}', 'sleeper.php'], 'cwd' => $this->dir, 'default' => true, 'detect' => '/(^|\x00)sleeper\.php$/',
            'workers' => ['command' => ['{php}', $worker, '--name=extraction-{n}'], 'detect' => '/(^|\x00)'.preg_quote($worker, '/').'\x00--name=extraction-{n}$/', 'max' => 4],
        ]]]);
        $this->app->forgetInstance(ServiceSupervisor::class);
        $this->app->singleton(ServiceSupervisor::class);
    }

    private function fixed(int|string $workers): void
    {
        DB::table('settings')->where('key', StartupServices::EXTRACTION_WORKERS)->delete();
        if (is_int($workers)) {
            DB::table('settings')->insert(['key' => StartupServices::EXTRACTION_WORKERS, 'value' => (string) $workers, 'updated_at' => now(), 'created_at' => now()]);
        }
    }

    private function switchQueue(bool $on): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'service.queue'], ['value' => $on ? 'true' : 'false', 'updated_at' => now(), 'created_at' => now()]);
    }

    /**
     * The numbers of the attachment workers that run now.
     *
     * @return list<int>
     */
    private function workers(): array
    {
        return array_values(array_filter(range(1, 4), fn (int $n) => app(StartupServices::class)->workerPids('queue', $n) !== []));
    }

    private function eventually(callable $condition, string $message = ''): void
    {
        $until = microtime(true) + 5;
        while (! $condition() && microtime(true) < $until) {
            usleep(50000);
        }
        $this->assertTrue($condition(), $message);
    }

    /**
     * @param  list<int>  $numbers
     */
    private function ready(array $numbers): void
    {
        $this->eventually(fn () => array_filter($numbers, fn (int $n) => ! file_exists(base_path($this->dir.'/ready-extraction-'.$n))) === [], 'The workers listen to signals.');
    }

    /**
     * The attachment workers in the overview of the queue, the first service of these tests.
     *
     * @param  array{services: list<array<string, mixed>>}|null  $overview
     * @return array<string, mixed>
     */
    private function extraction(?array $overview = null): array
    {
        $queue = ($overview ?? app(StartupServices::class)->overview())['services'][0];
        $this->assertArrayHasKey('extraction', $queue);

        return $queue['extraction'] ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    private function statusOf(string $key): array
    {
        return app(StartupServices::class)->supervisorStatus()['services'][$key] ?? [];
    }

    public function test_the_queue_runs_one_light_worker_and_the_chosen_number_of_attachment_workers(): void
    {
        $this->queue();
        $supervisor = app(ServiceSupervisor::class);
        $services = app(StartupServices::class);

        $supervisor->tick(PHP_BINARY);
        $this->eventually(fn () => count($services->runningPids('queue')) === 1 && $this->workers() === [1, 2], 'Automatic on 4 processors and 8 GB: one light worker and two attachment workers.');
        $status = $services->supervisorStatus();
        $this->assertSame([ServiceSupervisor::GENERATION, 2], [$status['generation'], $status['automatic']]);
        $this->assertSame(['queue', 'queue-extraction-1', 'queue-extraction-2', 'queue-extraction-3', 'queue-extraction-4'], array_keys($status['services']));
        $this->assertFalse($status['services']['queue-extraction-1']['stopping'] ?? null);
        $overview = $services->overview();
        $this->assertSame(['setting' => 'auto', 'automatic' => 2, 'automatic_source' => 'supervisor', 'effective' => 2, 'max' => 4, 'running' => 2, 'stopping' => 0, 'error' => null], $this->extraction($overview));
        $this->assertSame([true, true, null], [$overview['services'][0]['running'], $overview['services'][0]['managed'], $overview['services'][0]['error']], 'running, managed and error are those of the light worker.');
        $this->assertSame([ServiceSupervisor::GENERATION, false], [$overview['supervisor']['generation'], $overview['supervisor']['outdated']]);

        $this->fixed(3);
        $supervisor->tick(PHP_BINARY);
        $this->eventually(fn () => $this->workers() === [1, 2, 3], 'A higher number runs within one pass.');
        $this->assertSame(['setting' => 3, 'effective' => 3, 'running' => 3], array_intersect_key($this->extraction(), ['setting' => 0, 'effective' => 0, 'running' => 0]));
        $this->assertStringContainsString('--- started by contexico:services', (string) file_get_contents(storage_path('logs/service-queue-extraction-3.log')));
        $this->assertSame([1, 2, 3], $this->workers(), 'A pass with the same number changes nothing.');
    }

    public function test_automatic_is_computed_once_when_the_supervisor_starts(): void
    {
        $this->queue();
        $supervisor = app(ServiceSupervisor::class);
        $supervisor->tick(PHP_BINARY);
        file_put_contents(base_path($this->dir.'/proc/meminfo'), "MemAvailable:    33554432 kB\n");
        file_put_contents(base_path($this->dir.'/proc/self/status'), "Cpus_allowed_list:\t0-15\n");
        $supervisor->tick(PHP_BINARY);

        $this->assertSame(2, app(StartupServices::class)->supervisorStatus()['automatic'], 'More memory later changes nothing until a restart.');
        $this->eventually(fn () => $this->workers() === [1, 2]);
        $this->assertSame(4, app(WorkerCount::class)->automatic(), 'A new supervisor would run 4.');
    }

    public function test_fewer_workers_finish_their_attachment_the_pass_never_waits_and_an_overdue_one_is_killed(): void
    {
        config(['contexico.extraction.timeout' => 300, 'contexico.thumbnails.timeout' => 30]);
        $this->queue();
        $this->fixed(3);
        $supervisor = app(ServiceSupervisor::class);
        $services = app(StartupServices::class);
        $supervisor->tick(PHP_BINARY);
        $this->ready([1, 2, 3]);
        touch(base_path($this->dir.'/stubborn-extraction-3'));

        $this->fixed(1);
        $started = microtime(true);
        $supervisor->tick(PHP_BINARY);
        $this->assertLessThan(1.0, microtime(true) - $started, 'The pass asks the workers to stop and goes on.');
        $this->eventually(fn () => file_exists(base_path($this->dir.'/term-extraction-2.log')) && file_exists(base_path($this->dir.'/term-extraction-3.log')));
        $supervisor->tick(PHP_BINARY);
        usleep(200000);
        $this->assertSame(["term\n"], file(base_path($this->dir.'/term-extraction-2.log')), 'SIGTERM once.');
        $this->assertSame(["term\n"], file(base_path($this->dir.'/term-extraction-3.log')));
        $this->assertFileDoesNotExist(base_path($this->dir.'/term-extraction-1.log'));
        $this->assertSame([false, true, true], [$this->statusOf('queue-extraction-1')['stopping'], $this->statusOf('queue-extraction-2')['stopping'], $this->statusOf('queue-extraction-3')['stopping']]);
        $this->assertSame(['setting' => 1, 'effective' => 1, 'running' => 1, 'stopping' => 2], array_intersect_key($this->extraction(), ['setting' => 0, 'effective' => 0, 'running' => 0, 'stopping' => 0]), 'A stopping worker does not count as running.');

        $this->eventually(fn () => $this->workers() === [1, 3], 'Worker 2 finished its attachment and ended.');
        $supervisor->tick(PHP_BINARY);
        $this->assertSame([null, false], [$this->statusOf('queue-extraction-2')['pid'], $this->statusOf('queue-extraction-2')['stopping']]);
        $this->assertTrue($this->statusOf('queue-extraction-3')['stopping']);

        $this->travel(ServiceSupervisor::retireSeconds() - 5)->seconds();
        $supervisor->tick(PHP_BINARY);
        usleep(300000);
        $this->assertSame([1, 3], $this->workers(), 'Within 340 s the worker may finish a long OCR.');
        $this->assertSame(340, ServiceSupervisor::retireSeconds());

        $this->travel(10)->seconds();
        $supervisor->tick(PHP_BINARY);
        $this->eventually(fn () => $this->workers() === [1], 'Overdue: killed.');
        $supervisor->tick(PHP_BINARY);
        $this->assertSame([null, false], [$this->statusOf('queue-extraction-3')['pid'], $this->statusOf('queue-extraction-3')['stopping']]);
        $this->assertStringContainsString('killed by contexico:services', (string) file_get_contents(storage_path('logs/service-queue-extraction-3.log')));
        $this->assertStringContainsString('asked by contexico:services to stop after its current job', (string) file_get_contents(storage_path('logs/service-queue-extraction-2.log')));
    }

    public function test_a_stopping_worker_keeps_its_number_until_it_ends(): void
    {
        $this->queue();
        $this->fixed(2);
        $supervisor = app(ServiceSupervisor::class);
        $services = app(StartupServices::class);
        $supervisor->tick(PHP_BINARY);
        $this->ready([1, 2]);
        $pid = $services->workerPids('queue', 2);

        $this->fixed(1);
        $supervisor->tick(PHP_BINARY);
        $this->fixed(2);
        $supervisor->tick(PHP_BINARY);
        $this->assertSame($pid, $services->workerPids('queue', 2), 'Needed again while it finishes: not started twice.');
        $this->assertTrue($this->statusOf('queue-extraction-2')['stopping']);

        $this->eventually(fn () => $services->workerPids('queue', 2) === []);
        $supervisor->tick(PHP_BINARY);
        $this->eventually(fn () => $services->workerPids('queue', 2) !== [] && $services->workerPids('queue', 2) !== $pid, 'Ended and still needed: started again.');
        $this->assertFalse($this->statusOf('queue-extraction-2')['stopping']);
    }

    public function test_switching_the_queue_off_stops_all_its_processes_at_once(): void
    {
        $this->queue();
        $this->fixed(3);
        $supervisor = app(ServiceSupervisor::class);
        $services = app(StartupServices::class);
        $supervisor->tick(PHP_BINARY);
        $this->ready([1, 2, 3]);
        $this->assertCount(1, $services->runningPids('queue'));

        $this->switchQueue(false);
        $started = microtime(true);
        $supervisor->tick(PHP_BINARY);
        $elapsed = microtime(true) - $started;

        $this->assertSame([[], []], [$services->runningPids('queue'), $this->workers()]);
        $this->assertGreaterThan(0.9, $elapsed, 'The workers finished their attachment.');
        $this->assertLessThan(2.5, $elapsed, 'One shared wait, not one second per worker.');
        foreach (['queue', 'queue-extraction-1', 'queue-extraction-2', 'queue-extraction-3'] as $key) {
            $this->assertSame([null, false, null], [$this->statusOf($key)['pid'], $this->statusOf($key)['stopping'], $this->statusOf($key)['error']], $key);
        }
        $started = microtime(true);
        $supervisor->tick(PHP_BINARY);
        $this->assertLessThan(0.5, microtime(true) - $started, 'Nothing to stop: no waiting.');
    }

    public function test_stopping_the_supervisor_kills_what_does_not_end_within_the_stop_time(): void
    {
        $this->queue();
        $this->fixed(2);
        touch(base_path($this->dir.'/stubborn-extraction-1'));
        touch(base_path($this->dir.'/stubborn-extraction-2'));
        $supervisor = new class(app(StartupServices::class), app(WorkerCount::class)) extends ServiceSupervisor
        {
            public const STOP_SECONDS = 1;
        };
        $supervisor->tick(PHP_BINARY);
        $this->ready([1, 2]);

        $started = microtime(true);
        $supervisor->stopAll();
        $elapsed = microtime(true) - $started;

        $this->assertSame([[], []], [app(StartupServices::class)->runningPids('queue'), $this->workers()]);
        $this->assertGreaterThan(0.9, $elapsed);
        $this->assertLessThan(3.0, $elapsed, 'All together: one wait, then SIGKILL.');
        $status = app(StartupServices::class)->supervisorStatus();
        $this->assertSame([null, ServiceSupervisor::GENERATION], [$status['heartbeat'], $status['generation']]);
        $this->assertSame(10, ServiceSupervisor::STOP_SECONDS);
    }

    public function test_an_attachment_worker_started_by_hand_is_not_started_twice(): void
    {
        $this->queue();
        $this->fixed(2);
        $manual = new Process([PHP_BINARY, 'worker.php', '--name=extraction-1'], base_path($this->dir));
        $manual->start();
        $this->ready([1]);

        app(ServiceSupervisor::class)->tick(PHP_BINARY);
        $this->eventually(fn () => $this->workers() === [1, 2]);
        $services = app(StartupServices::class);
        $this->assertSame([$manual->getPid()], $services->workerPids('queue', 1), 'Only number 1 runs outside, number 2 is started.');
        $this->assertSame(['running_outside', null], [$this->statusOf('queue-extraction-1')['error'], $this->statusOf('queue-extraction-2')['error']]);
        $this->assertNull($this->statusOf('queue')['error'], 'The light worker is not affected.');
        $this->assertSame(['running' => 2, 'error' => 'running_outside'], array_intersect_key($this->extraction(), ['running' => 0, 'error' => 0]));
        $manual->stop(0);
    }

    public function test_an_attachment_worker_that_keeps_exiting_shows_its_error(): void
    {
        $this->queue('quitter.php');
        $this->fixed(1);
        $supervisor = app(ServiceSupervisor::class);
        $supervisor->tick(PHP_BINARY);
        usleep(500000);
        $this->switchQueue(false);
        $supervisor->tick(PHP_BINARY);
        $this->assertSame([null, null], [$this->statusOf('queue-extraction-1')['pid'], $this->statusOf('queue-extraction-1')['error']], 'An ended worker is forgotten when the queue is switched off.');

        $this->switchQueue(true);
        $supervisor->tick(PHP_BINARY);
        usleep(500000);
        $supervisor->tick(PHP_BINARY);

        $this->assertSame([1, 'exited_3', null], [$this->statusOf('queue-extraction-1')['restarts'], $this->statusOf('queue-extraction-1')['error'], $this->statusOf('queue-extraction-1')['pid']]);
        $extraction = $this->extraction();
        $this->assertSame([0, 'exited_3'], [$extraction['running'], $extraction['error']], 'A broken worker is not just "attachments 0".');
    }

    public function test_without_a_running_supervisor_the_web_server_estimates_automatic_and_an_old_supervisor_is_outdated(): void
    {
        $this->queue();
        $services = app(StartupServices::class);

        $overview = $services->overview();
        $this->assertSame(['setting' => 'auto', 'automatic' => 2, 'automatic_source' => 'estimate', 'effective' => 2, 'max' => 4, 'running' => 0, 'stopping' => 0, 'error' => null], $this->extraction($overview));
        $this->assertSame([false, 1, false], [$overview['supervisor']['running'], $overview['supervisor']['generation'], $overview['supervisor']['outdated']], 'No supervisor: nothing to restart.');

        file_put_contents(StartupServices::statusFile(), (string) json_encode(['heartbeat' => time(), 'services' => ['queue' => ['pid' => null, 'started_at' => null, 'restarts' => 0, 'error' => null], 'queue-extraction-1' => ['pid' => 1, 'started_at' => null, 'restarts' => 0, 'error' => 'start_failed', 'stopping' => true]]]));
        $overview = $services->overview();
        $this->assertSame([true, 1, true], [$overview['supervisor']['running'], $overview['supervisor']['generation'], $overview['supervisor']['outdated']], 'A running supervisor of 0.27 writes no generation.');
        $this->assertSame(['automatic_source' => 'estimate', 'stopping' => 0, 'error' => 'start_failed'], array_intersect_key($this->extraction($overview), ['automatic_source' => 0, 'stopping' => 0, 'error' => 0]), 'No Automatic in the file: estimated; a stopping entry without its process is not stopping.');

        file_put_contents(StartupServices::statusFile(), (string) json_encode(['heartbeat' => time() - 3600, 'generation' => 1, 'automatic' => 3, 'services' => ['queue-extraction-1' => ['pid' => 1, 'started_at' => null, 'restarts' => 0, 'error' => 'start_failed']]]));
        $overview = $services->overview();
        $this->assertSame([false, false], [$overview['supervisor']['running'], $overview['supervisor']['outdated']]);
        $this->assertSame(['automatic' => 2, 'automatic_source' => 'estimate', 'error' => null], array_intersect_key($this->extraction($overview), ['automatic' => 0, 'automatic_source' => 0, 'error' => 0]), 'A stopped supervisor: its numbers and errors are not used.');

        file_put_contents(StartupServices::statusFile(), (string) json_encode(['heartbeat' => time(), 'generation' => ServiceSupervisor::GENERATION, 'automatic' => 9, 'services' => []]));
        $this->assertSame('estimate', $this->extraction()['automatic_source'], 'A number out of range is not trusted.');
    }

    public function test_the_administrator_chooses_the_number_of_attachment_workers_and_a_change_is_audited(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs(User::factory()->create());
        $this->putJson('/api/admin/services/queue', ['extraction_workers' => 2])->assertForbidden();

        Sanctum::actingAs($admin);
        $this->assertSame('auto', $this->getJson('/api/admin/services')->assertOk()->json('data.services.0.extraction.setting'));
        $this->assertArrayNotHasKey('extraction', $this->getJson('/api/admin/services')->json('data.services.1'), 'Only the queue has attachment workers.');
        foreach ([2, 4, 1, 1] as $count) {
            $this->putJson('/api/admin/services/queue', ['extraction_workers' => $count])->assertOk()->assertJsonPath('data.services.0.extraction.setting', $count)->assertJsonPath('data.services.0.extraction.effective', $count)->assertJsonPath('data.services.0.extraction.max', 4);
        }
        $this->assertSame('1', DB::table('settings')->where('key', StartupServices::EXTRACTION_WORKERS)->value('value'));
        $this->putJson('/api/admin/services/queue', ['extraction_workers' => 'auto'])->assertOk()->assertJsonPath('data.services.0.extraction.setting', 'auto');
        $this->putJson('/api/admin/services/queue', ['extraction_workers' => 'auto'])->assertOk();
        $this->assertFalse(DB::table('settings')->where('key', StartupServices::EXTRACTION_WORKERS)->exists(), 'Automatic is no row.');
        $changes = AuditEvent::query()->where('event', 'settings.updated')->where('context->key', StartupServices::EXTRACTION_WORKERS)->orderBy('id')->get()->map(fn (AuditEvent $event) => [$event->context['previous'] ?? null, $event->context['value'] ?? null])->all();
        $this->assertSame([['auto', 2], [2, 4], [4, 1], [1, 'auto']], $changes, 'Only real changes, with the previous value.');

        foreach ([0, 5, '2', 2.5, null, '', 'automatic', true, [2]] as $wrong) {
            $this->putJson('/api/admin/services/queue', ['extraction_workers' => $wrong])->assertUnprocessable()->assertJsonValidationErrors('extraction_workers');
        }
        $this->assertSame('Zvolte Automaticky nebo celé číslo od 1 do 4.', $this->putJson('/api/admin/services/queue', ['extraction_workers' => 5])->json('errors.extraction_workers.0'));
        $this->putJson('/api/admin/services/web', ['extraction_workers' => 2])->assertUnprocessable()->assertJsonValidationErrors('extraction_workers');
        $this->putJson('/api/admin/services/queue', [])->assertUnprocessable()->assertJsonValidationErrors('enabled');
        $this->assertFalse(DB::table('settings')->where('key', StartupServices::EXTRACTION_WORKERS)->exists(), 'Refused values change nothing.');

        $this->putJson('/api/admin/services/queue', ['enabled' => false, 'extraction_workers' => 3])->assertOk()->assertJsonPath('data.services.0.enabled', false)->assertJsonPath('data.services.0.extraction.setting', 3);
        $this->putJson('/api/admin/services/queue', ['enabled' => true])->assertOk()->assertJsonPath('data.services.0.enabled', true)->assertJsonPath('data.services.0.extraction.setting', 3);
        $this->actingAs($admin, 'web')->get('/settings')->assertOk()->assertSee('id="service-queue-workers"', false)->assertSee(__('dms.settings.services.workers.label'))->assertSee('id="services-outdated"', false);
    }

    public function test_the_service_refuses_a_number_out_of_range(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(StartupServices::class)->setExtractionWorkers(Request::create('/'), User::factory()->admin()->create(), 5);
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: int|null}>
     */
    public static function commandLines(): array
    {
        return [
            'without --queue' => ['artisan queue:work --sleep=3 --tries=3', true, null],
            '--queue=default' => ['artisan queue:work --queue=default --name=default --sleep=3', true, null],
            '--queue=default,extraction' => ['artisan queue:work --queue=default,extraction', true, null],
            '--queue=extraction,default' => ['artisan queue:work --queue=extraction,default', true, null],
            '--queue=extraction --name=extraction-1' => ['artisan queue:work --queue=extraction --name=extraction-1 --sleep=3', false, 1],
            '--queue extraction --name extraction-1' => ['artisan queue:work --queue extraction --name extraction-1', false, 1],
            '--name=extraction-4' => ['artisan queue:work --queue=extraction --name=extraction-4', false, 4],
            '--name=extraction-10' => ['artisan queue:work --queue=extraction --name=extraction-10', false, null],
            '--queue=defaults' => ['artisan queue:work --queue=defaults', false, null],
            '--once' => ['artisan queue:work --once', false, null],
            'an attachment worker with --once' => ['artisan queue:work --queue=extraction --name=extraction-2 --once', false, null],
            'queue:listen --queue=default,extraction' => ['artisan queue:listen --queue=default,extraction --timeout=330', true, null],
            'queue:listen of one attachment worker' => ['artisan queue:listen --queue=extraction --name=extraction-1', false, null],
        ];
    }

    #[DataProvider('commandLines')]
    public function test_the_light_worker_and_each_attachment_worker_are_recognised_by_their_command_line(string $line, bool $light, ?int $worker): void
    {
        $cmdline = implode("\0", ['/usr/bin/php8.3', ...explode(' ', $line)]);
        $queue = config('contexico.services.list.queue');

        $this->assertSame($light, preg_match($queue['detect'], $cmdline) === 1, 'light worker');
        foreach (range(1, 4) as $n) {
            $this->assertSame($worker === $n, preg_match(str_replace('{n}', (string) $n, $queue['workers']['detect']), $cmdline) === 1, "attachment worker $n");
        }
    }

    public function test_the_light_worker_reads_only_the_default_queue_and_each_attachment_worker_has_its_name(): void
    {
        $services = app(StartupServices::class);
        $light = $services->command('queue', 'php')['command'];
        $worker = $services->workerCommand('queue', 3, 'php');

        $this->assertSame(['php', 'artisan', 'queue:work', '--queue=default', '--name=default', '--sleep=3', '--timeout=330', '--tries=3', '--max-time=3600'], $light);
        $this->assertSame(['php', 'artisan', 'queue:work', '--queue=extraction', '--name=extraction-3', '--sleep=3', '--timeout=330', '--tries=3', '--max-time=3600'], $worker['command']);
        $this->assertSame([base_path(), []], [$worker['cwd'], $worker['env']]);
        $this->assertSame('queue-extraction-3', StartupServices::workerKey('queue', 3));
        $this->assertSame([], $services->workerCommand('web', 1, 'php')['command'], 'Other services have no workers.');
        $this->assertSame([], $services->workerPids('web', 1));
        $queue = config('contexico.services.list.queue');
        $this->assertSame(1, preg_match($queue['detect'], implode("\0", $light)));
        $this->assertSame(0, preg_match($queue['detect'], implode("\0", $worker['command'])), 'The light worker never counts an attachment worker as its own.');
        $this->assertSame(1, preg_match(str_replace('{n}', '3', $queue['workers']['detect']), implode("\0", $worker['command'])));
        $this->assertSame(0, preg_match(str_replace('{n}', '1', $queue['workers']['detect']), implode("\0", $light)));
    }
}
