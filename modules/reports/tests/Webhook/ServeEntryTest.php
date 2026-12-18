<?php

namespace Reports\Tests\Webhook;

use PHPUnit\Framework\TestCase;
use Reports\Store\Store;
use Reports\Tests\Support\Fixtures;
use Reports\Tests\Support\StubServer;
use Reports\Webhook\Signature;

/**
 * public/index.php as "serve" runs it (php -S) with its own .env: the questions of Contexico are answered from the
 * SQLite file within 2 s, and serve never asks Contexico — the Contexico of this test fails every request and records
 * it, and it gets none.
 */
final class ServeEntryTest extends TestCase
{
    private const SECRET = 'whsec_reports_serve';

    private string $root;

    private string $url;

    private StubServer $contexico;

    /**
     * @var resource
     */
    private $process;

    protected function setUp(): void
    {
        $module = dirname(__DIR__, 2);
        $this->contexico = new StubServer;
        $this->root = sys_get_temp_dir().'/reports-serve-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/public', 0700, true);
        copy($module.'/public/index.php', $this->root.'/public/index.php');
        symlink($module.'/vendor', $this->root.'/vendor');
        $env = ['CONTEXICO_URL' => $this->contexico->url, 'CONTEXICO_TOKEN' => 'token-of-the-test', 'CONTEXICO_WEBHOOK_SECRET' => self::SECRET, 'REPORTS_DATA_DIR' => $this->root.'/data'];
        file_put_contents($this->root.'/.env', implode("\n", array_map(fn (string $name, string $value) => $name.'='.$value, array_keys($env), $env))."\n");

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, $this->root.'/public/index.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $this->root, ['PATH' => (string) getenv('PATH')]);
        $this->assertIsResource($process);
        $this->process = $process;
        $this->url = 'http://127.0.0.1:'.$port;
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100_000);
        }
    }

    protected function tearDown(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        $this->contexico->stop();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($this->root);
    }

    /**
     * @param  array<string, mixed>  $question
     * @return array{0: int, 1: array<mixed>, 2: float}
     */
    private function ask(string $path, array $question, bool $signed = true): array
    {
        $body = (string) json_encode($question);
        $headers = ['Content-Type: application/json', ...($signed ? ['X-Contexico-Signature: '.Signature::sign(self::SECRET, time(), $body)] : [])];
        $context = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'ignore_errors' => true, 'timeout' => 10]]);
        $started = microtime(true);
        $answer = (string) file_get_contents($this->url.$path, false, $context);
        $status = (int) (explode(' ', $http_response_header[0] ?? '')[1] ?? 0);

        return [$status, (array) json_decode($answer, true), microtime(true) - $started];
    }

    public function test_serve_answers_from_its_store_and_never_asks_contexico(): void
    {
        $result = ['report' => 'documents_created', 'params' => ['from' => '2026-11-01', 'to' => '2026-11-09', 'bucket' => 'day'], 'page' => 1, 'page_size' => 100, 'refresh' => false, 'settings' => Fixtures::settings()];
        $answers = [
            $this->ask('/reports', ['settings' => Fixtures::settings()]),
            $this->ask('/reports/result', $result),
            $this->ask('/reports/result', [...$result, 'refresh' => true]),
            $this->ask('/reports/result', [...$result, 'report' => 'overdue_invoices', 'params' => []]),
            $this->ask('/options', ['field' => 'invoice_type', 'settings' => Fixtures::settings()]),
            $this->ask('/check', ['group' => null, 'settings' => Fixtures::settings()]),
        ];

        $this->assertSame([200, 200, 200, 200, 200, 200], array_column($answers, 0));
        $this->assertCount(3, $answers[0][1]['reports']);
        $this->assertSame(['computing', 'computing', 'computing'], [$answers[1][1]['state'], $answers[2][1]['state'], $answers[3][1]['state']]);
        $this->assertSame([], $answers[4][1]['options']);
        $this->assertContains($answers[5][1]['status'], ['connected', 'not_configured']);
        foreach ($answers as [, , $seconds]) {
            $this->assertLessThan(2.0, $seconds);
        }
        $this->assertSame([], $this->contexico->requests(), 'serve never asks Contexico.');

        $store = Store::inDirectory($this->root.'/data');
        $kinds = [];
        while (($job = $store->claim(time())) !== null) {
            $kinds[] = $job->kind.':'.$job->report;
            $store->saveResult($job, ['params' => $job->params, 'timezone' => 'Europe/Prague', 'tiles' => ['total' => 0]], [], time());
        }
        sort($kinds);
        $this->assertSame(['catalog:', 'report:documents_created', 'report:overdue_invoices'], $kinds, 'The questions queued the work for the worker, once each.');

        [$status, $ready] = $this->ask('/reports/result', $result);
        $this->assertSame([200, 'ready', ['from' => '2026-11-01', 'to' => '2026-11-09', 'bucket' => 'day', 'department_id' => null]], [$status, $ready['state'], $ready['data']['params']]);
        $this->assertSame(401, $this->ask('/reports/result', $result, false)[0]);
        $this->assertSame([], $this->contexico->requests());
    }
}
