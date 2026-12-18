<?php

namespace AiSuggest\Tests\Cli;

use AiSuggest\Cli\Application;
use AiSuggest\Cli\UserServices;
use AiSuggest\Config\Config;
use PHPUnit\Framework\TestCase;

final class UserServicesTest extends TestCase
{
    private const ENV = ['AI_MODEL' => 'm', 'CONTEXICO_URL' => 'http://127.0.0.1:8000', 'CONTEXICO_TOKEN' => 'ctx_tajny-token-modulu', 'CONTEXICO_WEBHOOK_SECRET' => 'whsec_tajne-tajemstvi', 'AI_API_KEY' => 'sk-tajny-klic'];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ai-suggest-units-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ([UserServices::SERVE, UserServices::WORKER] as $name) {
            @unlink($this->dir.'/'.$name);
        }
        @rmdir($this->dir);
    }

    /**
     * @param  list<string>  $argv
     * @return array{0: int, 1: string}
     */
    private function run_(array $argv): array
    {
        $out = fopen('php://memory', 'w+');
        $this->assertNotFalse($out);
        $code = (new Application(new Config(self::ENV), $out))->run($argv);
        rewind($out);

        return [$code, (string) stream_get_contents($out)];
    }

    public function test_the_units_are_written_with_the_real_paths_without_secrets_and_nothing_is_enabled(): void
    {
        $root = (string) realpath(dirname(__DIR__, 2));
        [$code, $output] = $this->run_(['install-user-services', '--dir', $this->dir]);

        $this->assertSame(0, $code, $output);
        $serve = (string) file_get_contents($this->dir.'/'.UserServices::SERVE);
        $worker = (string) file_get_contents($this->dir.'/'.UserServices::WORKER);
        $this->assertStringContainsString("WorkingDirectory=$root\n", $serve);
        $this->assertStringContainsString('ExecStart='.PHP_BINARY." $root/bin/ai-suggest serve --host 127.0.0.1 --port 9301\n", $serve);
        $this->assertStringContainsString('ExecStart='.PHP_BINARY." $root/bin/ai-suggest worker\n", $worker);
        $this->assertStringContainsString("KillSignal=SIGTERM\n", $worker);
        foreach ([$serve, $worker] as $unit) {
            $this->assertStringContainsString("Restart=always\n", $unit);
            $this->assertStringContainsString("[Install]\nWantedBy=default.target\n", $unit);
            $this->assertStringNotContainsString('User=', $unit, 'A user unit runs as its owner.');
        }
        $this->assertSame('0644', substr(sprintf('%o', (int) fileperms($this->dir.'/'.UserServices::SERVE)), -4));
        foreach (['systemctl --user daemon-reload', 'systemctl --user enable --now ai-suggest-serve.service ai-suggest-worker.service', 'loginctl enable-linger $USER', 'Nothing was enabled or started'] as $expected) {
            $this->assertStringContainsString($expected, $output);
        }
        foreach (self::ENV as $value) {
            if (str_contains($value, 'tajn')) {
                $this->assertStringNotContainsString($value, $output.$serve.$worker);
            }
        }

        [$code, $output] = $this->run_(['install-user-services', '--dir', $this->dir]);
        $this->assertSame(0, $code);
        $this->assertSame(2, substr_count($output, 'is up to date'), 'Running it again changes nothing.');
    }

    public function test_a_changed_unit_is_kept_unless_forced(): void
    {
        $this->run_(['install-user-services', '--dir', $this->dir]);
        file_put_contents($this->dir.'/'.UserServices::WORKER, "# edited by the administrator\n");

        [$code, $output] = $this->run_(['install-user-services', '--dir', $this->dir, '--port', '9400']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('exists with a different content', $output);
        $this->assertSame("# edited by the administrator\n", file_get_contents($this->dir.'/'.UserServices::WORKER));
        $this->assertStringContainsString('--port 9301', (string) file_get_contents($this->dir.'/'.UserServices::SERVE), 'Nothing is written when one unit is refused.');

        [$code] = $this->run_(['install-user-services', '--dir', $this->dir, '--port', '9400', '--force']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('--port 9400', (string) file_get_contents($this->dir.'/'.UserServices::SERVE));
        $this->assertStringContainsString('bin/ai-suggest worker', (string) file_get_contents($this->dir.'/'.UserServices::WORKER));
    }

    public function test_print_only_shows_the_units_and_the_commands(): void
    {
        [$code, $output] = $this->run_(['install-user-services', '--print', '--dir', $this->dir, '--host', '0.0.0.0']);

        $this->assertSame(0, $code, $output);
        $this->assertDirectoryDoesNotExist($this->dir);
        $this->assertStringContainsString('# '.$this->dir.'/'.UserServices::SERVE, $output);
        $this->assertStringContainsString('serve --host 0.0.0.0 --port 9301', $output);
        $this->assertStringContainsString('Printed only, nothing was written', $output);
        $this->assertStringContainsString('systemctl --user daemon-reload', $output);

        [$code, $output] = $this->run_(['install-user-services', '--print', '--port', 'abc']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('[error] Invalid --host or --port.', $output);
        $this->assertStringContainsString('install-user-services', $this->run_(['help'])[1]);
    }

    public function test_paths_are_quoted_for_systemd_and_control_characters_are_refused(): void
    {
        $units = (new UserServices('/opt/moje moduly/ai 100%', '/usr/bin/php', 'localhost', '9301'))->units();

        $this->assertStringContainsString("WorkingDirectory=/opt/moje moduly/ai 100%%\n", $units[UserServices::SERVE]);
        $this->assertStringContainsString('ExecStart=/usr/bin/php "/opt/moje moduly/ai 100%%/bin/ai-suggest" worker', $units[UserServices::WORKER]);
        $this->assertStringContainsString('ExecStart=/usr/bin/php /opt/a$$b/bin/ai-suggest worker', (new UserServices('/opt/a$b', '/usr/bin/php'))->units()[UserServices::WORKER]);

        foreach (["/opt/x\nUser=root", "/opt/x\rExecStartPre=/bin/sh"] as $root) {
            try {
                new UserServices($root, '/usr/bin/php');
                $this->fail('A control character in a path must be refused.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('/home/jana/.config/systemd/user', UserServices::defaultDirectory(['HOME' => '/home/jana/']));
        $this->assertSame('/cfg/systemd/user', UserServices::defaultDirectory(['HOME' => '/home/jana', 'XDG_CONFIG_HOME' => '/cfg']));
        $this->assertSame('/home/jana/.config/systemd/user', UserServices::defaultDirectory(['HOME' => '/home/jana', 'XDG_CONFIG_HOME' => 'relative']));
        $this->assertNull(UserServices::defaultDirectory([]));
    }
}
