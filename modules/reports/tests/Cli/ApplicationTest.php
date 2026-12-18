<?php

namespace Reports\Tests\Cli;

use PHPUnit\Framework\TestCase;
use Reports\Cli\Application;
use Reports\Config\Config;
use Reports\Settings\SystemZone;
use Reports\Store\Store;
use Reports\Tests\Support\FakeTransport;
use Reports\Tests\Support\Fixtures;

final class ApplicationTest extends TestCase
{
    private string $directory;

    private int $now = Fixtures::NOW;

    /**
     * @var list<int>
     */
    private array $niced = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/reports-cli-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->directory)) {
            array_map(fn (string $file) => unlink($this->directory.'/'.$file), array_diff(scandir($this->directory) ?: [], ['.', '..']));
            rmdir($this->directory);
        }
    }

    /**
     * @param  list<string>  $argv
     * @param  array<string, string>  $env
     * @return array{0: int, 1: string}
     */
    private function run_(array $argv, ?FakeTransport $transport = null, array $env = []): array
    {
        $out = fopen('php://memory', 'w+');
        $this->assertIsResource($out);
        $config = new Config(['CONTEXICO_URL' => 'http://contexico.test', 'CONTEXICO_TOKEN' => 'token-of-the-test', 'REPORTS_DATA_DIR' => $this->directory, ...$env]);
        $application = new Application($config, $out, $transport === null ? null : fn (string $url) => $transport, function (int $increment): void {
            $this->niced[] = $increment;
        }, fn (): int => $this->now, new SystemZone(null, '/nonexistent', '/nonexistent'), 0.0);
        $code = $application->run($argv);
        rewind($out);

        return [$code, (string) stream_get_contents($out)];
    }

    private static function contexico(): FakeTransport
    {
        $expected = Fixtures::expected();
        $dated = $expected['stats']['dated_documents'][0];

        return FakeTransport::paths([
            '/settings' => ['data' => ['values' => Fixtures::settings(), 'secrets' => []]],
            '/catalog/document-types' => Fixtures::catalog(),
            '/stats/dated-documents' => ['data' => $dated['data'], 'next_cursor' => null, 'meta' => ['without_date' => $dated['without_date']]],
            '/stats/documents' => ['data' => $expected['stats']['documents'][0]['data']],
            '/stats/decisions' => ['data' => []],
        ]);
    }

    public function test_help_lists_the_commands(): void
    {
        [$code, $output] = $this->run_(['help']);
        $this->assertSame(0, $code);
        foreach (['serve', 'worker', 'run <report>', 'purge', 'overdue_invoices, documents_created, approvals_by_person'] as $text) {
            $this->assertStringContainsString($text, $output);
        }
        $this->assertSame($output, $this->run_([])[1]);
    }

    public function test_run_prints_what_the_page_shows(): void
    {
        $transport = self::contexico();
        [$code, $output] = $this->run_(['run', 'overdue_invoices'], $transport);
        $this->assertSame(0, $code, $output);
        $printed = json_decode($output, true);
        $expected = Fixtures::expected()['reports']['overdue_invoices']['data'];
        $this->assertSame(['ready', '2026-11-09', '2026-11-09T10:00:00Z', 3], [$printed['state'], $printed['as_of'], $printed['computed_at'], $printed['requests']]);
        $this->assertSame($expected, $printed['data']);
        $this->assertSame(['/settings', '/catalog/document-types', '/stats/dated-documents'], array_column($transport->requests, 'path'));
        $this->assertStringNotContainsString('token-of-the-test', $output);

        $rejected = json_decode($this->run_(['run', 'overdue_invoices', '--group', 'rejected'], self::contexico())[1], true);
        $this->assertSame([[110], 1], [array_column($rejected['data']['rows'], 'document_id'), $rejected['data']['total_rows']]);

        $created = json_decode($this->run_(['run', 'documents_created', '--from', '2026-10-01', '--to', '2026-11-30', '--department', '12'], $transport)[1], true);
        $this->assertSame(['from' => '2026-10-01', 'to' => '2026-11-30', 'bucket' => 'month', 'department_id' => 12], $created['data']['params']);
        $this->assertSame('12', end($transport->requests)['query']['department_id'] ?? null);
        $this->assertNotNull(Store::inDirectory($this->directory)->state('last_contact'));
    }

    public function test_run_reports_errors_as_json(): void
    {
        $this->assertSame(2, $this->run_(['run', 'everything'])[0]);
        $this->assertSame([1, "[error] set CONTEXICO_URL and CONTEXICO_TOKEN\n"], $this->run_(['run', 'documents_created'], null, ['CONTEXICO_TOKEN' => '']));

        [$code, $output] = $this->run_(['run', 'documents_created', '--bucket', 'day'], self::contexico());
        $this->assertSame([1, 'too_many_rows'], [$code, json_decode($output, true)['error'] ?? null]);
        $notConfigured = FakeTransport::paths(['/settings' => ['data' => ['values' => ['approvals_report' => false]]]]);
        $this->assertSame('not_configured', json_decode($this->run_(['run', 'approvals_by_person'], $notConfigured)[1], true)['error'] ?? null);
        $this->assertSame('not_configured', json_decode($this->run_(['run', 'overdue_invoices'], $notConfigured)[1], true)['error'] ?? null);

        $store = Store::inDirectory($this->directory);
        $store->enqueue('report', 'a', 'slot-a', 'documents_created', [], [], '2026-11-09', Fixtures::NOW);
        $job = $store->claim(Fixtures::NOW);
        $this->assertNotNull($job);
        $store->saveResult($job, [], [['group' => '', 'row' => ['document_id' => 1]]], Fixtures::NOW);
        $store->saveCatalog([['id' => 1, 'code' => 'fa']], Fixtures::NOW);
        $unauthorized = json_decode($this->run_(['run', 'documents_created'], new FakeTransport(fn () => [401, ['error' => ['code' => 'unauthenticated']]]))[1], true);
        $this->assertSame(['core_unreachable', '401 unauthenticated'], [$unauthorized['error'] ?? null, $unauthorized['contexico'] ?? null]);
        $this->assertSame([null, null], [$store->result('a'), $store->catalog()], 'A 401 deletes the stored data as in the worker.');
    }

    public function test_one_computation_at_a_time_also_with_run(): void
    {
        $store = Store::inDirectory($this->directory);
        $store->enqueue('report', 'a', 'slot-a', 'documents_created', ['from' => '2026-10-01', 'to' => '2026-11-30', 'bucket' => 'month', 'department_id' => null], ['timezone' => 'Europe/Prague'], '2026-11-09', Fixtures::NOW);
        $lock = fopen($this->directory.'/job.lock', 'c');
        $this->assertIsResource($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        $transport = self::contexico();
        try {
            $this->assertSame([1, "[error] the worker is computing a report now (one job at a time); try again in a moment\n"], $this->run_(['run', 'documents_created'], $transport));
            $this->assertSame([0, ''], $this->run_(['worker', '--once'], $transport), 'The worker leaves the queue alone while run computes.');
            $this->assertSame([[], 'queued'], [$transport->requests, $store->lastJob('a')?->status]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->assertStringContainsString('documents_created done', $this->run_(['worker', '--once'], $transport)[1]);
        $this->assertSame(0, $this->run_(['run', 'documents_created'], $transport)[0], 'Free again after the job.');
    }

    public function test_the_worker_notes_that_it_runs_also_while_it_waits_for_contexico(): void
    {
        $store = Store::inDirectory($this->directory);
        $store->enqueue('report', 'a', 'slot-a', 'approvals_by_person', ['from' => '2026-11-01', 'to' => '2026-11-09', 'department_id' => null], ['timezone' => 'UTC'], '2026-11-09', Fixtures::NOW);
        $store->setState('auth_pause_until', (string) (Fixtures::NOW + 3600));
        $seen = [];
        $transport = new FakeTransport(function () use ($store, &$seen): array {
            $seen[] = (int) $store->state('worker_seen_at');
            if (count($seen) === 1) {
                $this->now += 600;

                return [429, [], ['Retry-After' => '1']];
            }

            return [200, ['data' => []]];
        });

        [$code, $output] = $this->run_(['worker', '--once'], $transport);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('approvals_by_person done', $output, 'A restarted worker (e.g. with a new token) does not keep waiting after a 401.');
        $this->assertSame([Fixtures::NOW, Fixtures::NOW + 600, Fixtures::NOW + 600], $seen, 'Noted during the wait for Retry-After, not only between jobs.');
    }

    public function test_the_worker_computes_the_queue_at_low_priority_and_purge_deletes_it(): void
    {
        $this->assertSame([1, "[error] set CONTEXICO_URL and CONTEXICO_TOKEN\n"], $this->run_(['worker', '--once'], null, ['CONTEXICO_URL' => '']));
        $store = Store::inDirectory($this->directory);
        $store->enqueue('report', 'a', 'slot-a', 'documents_created', ['from' => '2026-10-01', 'to' => '2026-11-30', 'bucket' => 'month', 'department_id' => null], ['timezone' => 'Europe/Prague'], '2026-11-09', Fixtures::NOW);
        $store->enqueue(Store::CATALOG, Store::CATALOG, Store::CATALOG, '', [], [], '', Fixtures::NOW);
        $running = $store->claim(Fixtures::NOW);
        $this->assertNotNull($running);

        [$code, $output] = $this->run_(['worker', '--once', '--sleep', '1'], self::contexico());
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Back in the queue after an interrupted run: 1', $output);
        $this->assertStringContainsString('documents_created done (4 rows)', $output);
        $this->assertStringContainsString('catalog refreshed (2 types)', $output);
        $this->assertSame([10], $this->niced, 'The worker lowers its priority.');
        $this->assertSame((string) Fixtures::NOW, $store->state('worker_seen_at'));
        $this->assertSame(15, $store->result('a')['head']['tiles']['total'] ?? null);

        [$code, $output] = $this->run_(['purge']);
        $this->assertSame([0, "Removed 1 stored result(s), the copy of the catalogue and 2 job(s)\n"], [$code, $output]);
        $this->assertNull($store->catalog());
    }

    public function test_one_worker_at_a_time(): void
    {
        Store::inDirectory($this->directory);
        $lock = fopen($this->directory.'/worker.lock', 'c');
        $this->assertIsResource($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $this->assertSame([1, "[error] another worker is running (one job at a time)\n"], $this->run_(['worker', '--once'], self::contexico()));
            $this->assertSame([], $this->niced);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_serve_needs_the_webhook_secret(): void
    {
        $this->assertSame([1, "[error] set CONTEXICO_WEBHOOK_SECRET (shown once when the module was activated)\n"], $this->run_(['serve']));
    }

    public function test_the_configuration_comes_from_the_env_file_and_the_environment(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory.'/.env', "# comment\nCONTEXICO_URL = \"http://127.0.0.1:8000\"\nREPORTS_DATA_DIR=/var/lib/reports/\nOTHER=1\n");
        $example = (string) file_get_contents(dirname(__DIR__, 2).'/.env.example');
        file_put_contents($this->directory.'/example.env', (string) preg_replace('/^# ([A-Z][A-Z0-9_]*=)/m', '$1', $example));
        $saved = array_filter(getenv(), fn (string $name) => str_starts_with($name, 'REPORTS_') || str_starts_with($name, 'CONTEXICO_'), ARRAY_FILTER_USE_KEY);
        array_map(fn (string $name) => putenv($name), array_keys($saved));
        putenv('CONTEXICO_URL=http://contexico.test:8080');
        try {
            $config = Config::fromEnvironment($this->directory.'/.env');
            $default = Config::fromEnvironment($this->directory.'/none');
            $uncommented = Config::fromEnvironment($this->directory.'/example.env');
        } finally {
            putenv('CONTEXICO_URL');
            foreach ($saved as $name => $value) {
                putenv($name.'='.$value);
            }
        }
        $this->assertSame(['http://contexico.test:8080', '/var/lib/reports', '1', 'x'], [$config->string('CONTEXICO_URL'), $config->dataDirectory(), $config->string('OTHER'), $config->string('CONTEXICO_TOKEN', 'x')]);
        $this->assertSame(dirname(__DIR__, 2).'/storage', $default->dataDirectory());
        $this->assertSame(dirname(__DIR__, 2).'/storage', $uncommented->dataDirectory(), 'An optional line of .env.example uncommented is empty, never its explanation.');
    }
}
