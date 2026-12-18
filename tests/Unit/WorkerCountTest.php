<?php

namespace Tests\Unit;

use App\System\WorkerCount;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Automatic attachment workers (milestone 28, T4) on fake /proc and cgroup v2 trees in a temporary directory: half of
 * the processors, one worker per whole GB of available memory, 1 to 4.
 */
class WorkerCountTest extends TestCase
{
    private const GB = 1024 ** 3;

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/contexico-worker-count-'.getmypid().'-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->root);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function write(string $path, string $content): void
    {
        File::ensureDirectoryExists(dirname($this->root.'/'.$path));
        file_put_contents($this->root.'/'.$path, $content);
    }

    /**
     * A fake machine: the processors of Cpus_allowed_list, MemAvailable (MemFree is always small, as on a real
     * server with a page cache), the own group in /proc/self/cgroup and the files of the cgroup tree.
     *
     * @param  array<string, string>  $files  path below the cgroup root => content
     */
    private function machine(string $cpus = '0-3', float $availableGb = 8.0, string $group = '/user.slice/app.slice/app.scope', array $files = []): WorkerCount
    {
        $this->write('proc/self/status', "Name:\tphp\nCpus_allowed:\tf\nCpus_allowed_list:\t$cpus\nMems_allowed_list:\t0\n");
        $this->write('proc/self/cgroup', "12:cpu,cpuacct:/legacy\n0::$group\n");
        $this->write('proc/meminfo', "MemTotal:       65536000 kB\nMemFree:          500000 kB\nMemAvailable:   ".(int) round($availableGb * 1024 * 1024)." kB\n");
        File::ensureDirectoryExists($this->root.'/cgroup/user.slice/app.slice/app.scope');
        foreach ($files as $path => $content) {
            $this->write('cgroup/'.$path, $content);
        }

        return new WorkerCount($this->root.'/proc', $this->root.'/cgroup');
    }

    public function test_without_limits_the_processors_and_the_available_memory_of_the_machine_count(): void
    {
        $count = $this->machine('0-3', 8.0, files: ['cpu.max' => '', 'user.slice/cpu.max' => "max 100000\n", 'user.slice/memory.max' => "max\n", 'user.slice/memory.current' => "123456\n"]);

        $this->assertSame(4, $count->cpus());
        $this->assertSame(8 * self::GB, $count->availableMemory(), 'MemAvailable, not MemFree.');
        $this->assertSame(2, $count->automatic(), 'Half of 4 processors.');
        $this->assertSame(9, $this->machine('0-3,8-11,14')->cpus(), 'Ranges and single processors of Cpus_allowed_list.');
    }

    public function test_a_cpu_quota_of_the_own_group_lowers_the_processors(): void
    {
        $this->assertSame(2, $this->machine('0-7', 16.0, files: ['user.slice/app.slice/app.scope/cpu.max' => "150000 100000\n"])->cpus(), 'CPUQuota=150 % is 2 processors (rounded up).');
        $count = $this->machine('0-7', 16.0, files: ['user.slice/app.slice/app.scope/cpu.max' => "50000 100000\n"]);
        $this->assertSame(1, $count->cpus(), 'CPUQuota=50 % is 1 processor.');
        $this->assertSame(1, $count->automatic(), 'Never fewer than one worker.');
    }

    public function test_a_limit_only_in_a_parent_two_levels_up_counts(): void
    {
        $count = $this->machine('0-15', 32.0, files: ['user.slice/app.slice/cpu.max' => "max 100000\n", 'user.slice/cpu.max' => "600000 100000\n"]);

        $this->assertSame(6, $count->cpus(), 'The own group has no cpu.max, its parent no limit, the grandparent 6 processors.');
        $this->assertSame(3, $count->automatic());
    }

    public function test_an_own_group_that_is_not_visible_here_reads_the_root(): void
    {
        $files = ['cpu.max' => "400000 100000\n", 'memory.max' => (string) (3 * self::GB), 'memory.current' => (string) self::GB, 'user.slice/cpu.max' => "100000 100000\n"];

        $count = $this->machine('0-15', 32.0, '/system.slice/docker-1234.scope', $files);
        $this->assertSame(4, $count->cpus(), 'A container with its own cgroup namespace: only the root counts.');
        $this->assertSame(2 * self::GB, $count->availableMemory());
        $this->assertSame(2, $count->automatic());

        $this->assertSame(4, $this->machine('0-15', 32.0, '/../../user.slice', $files)->cpus(), 'A path outside the namespace reads the root, never a group above it.');
        $this->assertSame(4, $this->machine('0-15', 32.0, '/', $files)->cpus());
    }

    public function test_room_under_a_memory_limit_counts_and_the_page_cache_is_not_used_memory(): void
    {
        $leaf = 'user.slice/app.slice/app.scope/';
        $count = $this->machine('0-15', 16.0, files: [$leaf.'memory.max' => (string) (3 * self::GB), $leaf.'memory.current' => (string) self::GB, $leaf.'memory.stat' => "anon 1000\nfile 2000\n"]);
        $this->assertSame(2 * self::GB, $count->availableMemory(), 'memory.max lower than MemAvailable: the room under the limit.');
        $this->assertSame(2, $count->automatic());

        $count = $this->machine('0-15', 16.0, files: [$leaf.'memory.max' => (string) (4 * self::GB), $leaf.'memory.current' => (string) (3.5 * self::GB), $leaf.'memory.stat' => "anon 1073741824\nfile 2684354560\ninactive_file 2684354560\nactive_file 0\n"]);
        $this->assertSame(3 * self::GB, $count->availableMemory(), 'memory.current includes the inactive page cache the kernel drops.');
        $this->assertSame(3, $count->automatic());

        $count = $this->machine('0-15', 16.0, files: ['user.slice/memory.max' => (string) (2 * self::GB), 'user.slice/memory.current' => (string) (3 * self::GB)]);
        $this->assertSame(0, $count->availableMemory(), 'A parent over its limit leaves no room.');
        $this->assertSame(1, $count->automatic(), 'Still one worker.');
    }

    public function test_unreadable_files_and_unknown_formats_count_as_no_limit(): void
    {
        $leaf = 'user.slice/app.slice/app.scope/';
        $count = $this->machine('0-7', 16.0, files: [$leaf.'cpu.max' => "100000 100000\n", $leaf.'memory.max' => (string) self::GB, $leaf.'memory.current' => '0', 'user.slice/cpu.max' => "a lot\n", 'user.slice/memory.max' => "unlimited\n", 'user.slice/memory.current' => '1', 'cpu.max' => "100000 0\n"]);
        chmod($this->root.'/cgroup/'.$leaf.'cpu.max', 0);
        chmod($this->root.'/cgroup/'.$leaf.'memory.max', 0);

        $this->assertSame(8, $count->cpus());
        $this->assertSame(16 * self::GB, $count->availableMemory());
        $this->assertSame(4, $count->automatic());
    }

    public function test_without_proc_the_answer_is_one_worker(): void
    {
        $count = new WorkerCount($this->root.'/no-proc', $this->root.'/no-cgroup');

        $this->assertSame(1, $count->cpus());
        $this->assertSame(0, $count->availableMemory());
        $this->assertSame(1, $count->automatic());

        $this->write('proc/self/status', "Cpus_allowed_list:\tall of them\n");
        $this->assertSame(1, (new WorkerCount($this->root.'/proc', $this->root.'/no-cgroup'))->cpus(), 'An unknown format of Cpus_allowed_list.');
    }

    /**
     * A PHP whose open_basedir leaves out /sys or /proc (PHP-FPM of a hosting limited to the application and /tmp):
     * the files outside count as unreadable, never as a warning, which the error handler of the web turns into an
     * error of the Settings page. In a PHP of its own with such an error handler, because open_basedir can only be
     * narrowed.
     */
    public function test_files_outside_open_basedir_count_as_unreadable(): void
    {
        $this->machine('0-7', 16.0);
        $script = <<<'PHP'
            require $argv[1].'/vendor/autoload.php';
            set_error_handler(function (int $level, string $message): bool {
                if ((error_reporting() & $level) !== 0) {
                    throw new ErrorException($message, 0, $level);
                }

                return false;
            });
            $limited = new App\System\WorkerCount($argv[2], '/sys/fs/cgroup');
            $none = new App\System\WorkerCount;
            echo json_encode([$limited->cpus(), $limited->availableMemory(), $limited->automatic(), $none->cpus(), $none->availableMemory(), $none->automatic()]);
            PHP;
        $process = new Process([PHP_BINARY, '-d', 'open_basedir='.base_path().PATH_SEPARATOR.sys_get_temp_dir(), '-r', $script, base_path(), $this->root.'/proc']);
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame([8, 16 * self::GB, 4, 1, 0, 1], json_decode($process->getOutput(), true), 'The cgroup tree outside open_basedir is no limit; /proc outside is as without /proc.');
    }

    /**
     * @return array<string, array{0: string, 1: float, 2: int}>
     */
    public static function servers(): array
    {
        return [
            '1 GB VPS' => ['0', 0.8, 1],
            '2 vCPU, 4 GB' => ['0-1', 3.4, 1],
            '4 vCPU, 8 GB' => ['0-3', 7.1, 2],
            'the dev NUC (4 threads, 2.7 GB available)' => ['0-3', 2.7, 2],
            '4 vCPU, 2 GB available' => ['0-3', 1.9, 1],
            '8 vCPU, 16 GB' => ['0-7', 14.8, 4],
            '64 vCPU, 256 GB: at most 4' => ['0-63', 240.0, 4],
        ];
    }

    #[DataProvider('servers')]
    public function test_the_examples_of_the_milestone(string $cpus, float $availableGb, int $expected): void
    {
        $this->assertSame($expected, $this->machine($cpus, $availableGb)->automatic());
    }

    public function test_the_configured_maximum_of_the_queue_is_the_maximum_of_automatic(): void
    {
        $this->assertSame(WorkerCount::MAX, config('contexico.services.list.queue.workers.max'));
        $this->assertSame(4, WorkerCount::MAX);
    }
}
