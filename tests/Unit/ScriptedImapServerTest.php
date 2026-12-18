<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\ScriptedImapServer;

/**
 * The scripted IMAP server of the socket tests (milestone 30) never outlives the process that started it: an orphaned
 * server would keep its port, its temporary files and any lock descriptor it inherited from the test run.
 */
class ScriptedImapServerTest extends TestCase
{
    public function test_a_server_whose_test_process_dies_ends_and_removes_its_files(): void
    {
        if (! function_exists('posix_getppid') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('The posix extension is needed to see the parent go away.');
        }

        $root = dirname(__DIR__, 2);
        $code = 'require $argv[1]; $s = Tests\Support\ScriptedImapServer::start([]); $r = new ReflectionProperty($s, "dir");'
            .' echo $s->port(), " ", $r->getValue($s), PHP_EOL; flush(); posix_kill(getmypid(), 9);';
        $parent = proc_open([PHP_BINARY, '-r', $code, $root.'/vendor/autoload.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($parent);
        $line = trim((string) fgets($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($parent);

        $this->assertMatchesRegularExpression('/^\d+ \S+$/', $line);
        [$port, $dir] = explode(' ', $line, 2);
        $this->assertStringContainsString('contexico-imap-', $dir);

        $deadline = microtime(true) + 5;
        do {
            $socket = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $errstr, 0.5);
            if ($socket !== false) {
                fclose($socket);
            }
            $gone = $socket === false && ! is_dir($dir);
            if (! $gone) {
                usleep(200_000);
            }
        } while (! $gone && microtime(true) < $deadline);

        $this->assertTrue($gone, 'The orphaned server still listens or left its files.');
    }

    public function test_a_server_lives_at_most_ten_minutes(): void
    {
        $this->assertSame(600, ScriptedImapServer::MAX_LIFETIME_SECONDS);
    }
}
