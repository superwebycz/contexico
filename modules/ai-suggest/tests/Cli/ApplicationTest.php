<?php

namespace AiSuggest\Tests\Cli;

use AiSuggest\Cli\Application;
use AiSuggest\Config\Config;
use AiSuggest\Queue\JobStore;
use AiSuggest\Tests\Fixtures;
use AiSuggest\Tests\Support\StubServer;
use AiSuggest\Webhook\Signature;
use PHPUnit\Framework\TestCase;

final class ApplicationTest extends TestCase
{
    /**
     * @param  array<string, string>  $env
     * @param  list<string>  $argv
     * @return array{0: int, 1: string}
     */
    private function run_(array $env, array $argv, bool $sqlite = true): array
    {
        $out = fopen('php://memory', 'w+');
        $this->assertNotFalse($out);
        $code = (new Application(new Config($env), $out, fn (string $extension) => $extension === 'pdo_sqlite' && $sqlite))->run($argv);
        rewind($out);

        return [$code, (string) stream_get_contents($out)];
    }

    public function test_check_passes_against_a_working_model_and_contexico(): void
    {
        $model = new StubServer;
        $contexico = new StubServer;
        try {
            $model->respond([['status' => 200, 'body' => ['model' => 'm', 'message' => ['content' => json_encode(['document_type_code' => 'faktura', 'department' => '', 'fields' => [], 'overall_confidence' => 'low', 'reason' => ''])], 'prompt_eval_count' => 10, 'eval_count' => 5]]]);
            $contexico->respond([['status' => 200, 'body' => ['data' => ['values' => []]]], ['status' => 200, 'body' => ['data' => ['scopes' => ['inbox:read', 'inbox:text', 'inbox:suggest', 'catalog:read', 'usage:write', 'documents:read']]]]]);
            $env = ['AI_MODEL' => 'm', 'AI_BASE_URL' => $model->url, 'CONTEXICO_URL' => $contexico->url, 'CONTEXICO_TOKEN' => 'ctx_secret-token', 'CONTEXICO_WEBHOOK_SECRET' => 'whsec_secret'];

            [$code, $output] = $this->run_($env, ['check']);

            $this->assertSame(0, $code, $output);
            $this->assertStringContainsString('data leave the local network: no', $output);
            $this->assertStringContainsString('[ok]    PHP extension pdo_sqlite', $output);
            $this->assertStringContainsString('[ok]    model answered', $output);
            $this->assertStringContainsString('sample classified as "faktura"', $output);
            $this->assertStringContainsString('[warn]  the token has more scopes than the module needs: documents:read', $output);
            $this->assertStringContainsString('All checks passed.', $output);
            foreach (['ctx_secret-token', 'whsec_secret', 'TEST-0001'] as $secret) {
                $this->assertStringNotContainsString($secret, $output);
            }
            $this->assertStringContainsString('TEST-0001', $model->requests()[0]['body'], 'Only the built-in sample is sent to the model.');
        } finally {
            $model->stop();
            $contexico->stop();
        }
    }

    public function test_check_reports_each_failure(): void
    {
        $contexico = new StubServer;
        try {
            $contexico->respond([['status' => 200, 'body' => ['data' => ['values' => []]]], ['status' => 200, 'body' => ['data' => ['scopes' => ['inbox:read']]]], ['status' => 401, 'body' => []]]);
            $env = ['AI_MODEL' => 'm', 'AI_BASE_URL' => 'http://127.0.0.1:9', 'CONTEXICO_URL' => $contexico->url, 'CONTEXICO_TOKEN' => 't'];

            [$code, $output] = $this->run_($env, ['check'], sqlite: false);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('[error] PHP extension pdo_sqlite is missing', $output);
            $this->assertStringContainsString('sudo apt install php'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'-sqlite3', $output);
            $this->assertStringContainsString('[error] model: connect_failed (temporary', $output);
            $this->assertStringContainsString('lacks scopes catalog:read, inbox:suggest, inbox:text', $output);
            $this->assertStringContainsString('[error] set CONTEXICO_WEBHOOK_SECRET', $output);

            [, $output] = $this->run_($env, ['check']);
            $this->assertStringContainsString('[error] Contexico API: contexico_401', $output);

            [, $output] = $this->run_(['AI_MODEL' => 'm', 'AI_BASE_URL' => 'http://127.0.0.1:9'], ['check']);
            $this->assertStringContainsString('set CONTEXICO_URL and CONTEXICO_TOKEN', $output);
        } finally {
            $contexico->stop();
        }

        $cloud = ['AI_PROVIDER' => 'anthropic', 'AI_MODEL' => 'x', 'AI_API_KEY' => 'k', 'AI_ALLOW_CLOUD' => '1', 'AI_CLOUD_ACK' => Config::CLOUD_ACK, 'AI_BASE_URL' => 'http://127.0.0.1:9', 'AI_DATA_DIR' => sys_get_temp_dir().'/ai-suggest-warn-'.bin2hex(random_bytes(4))];
        foreach (['check', 'status'] as $command) {
            $this->assertStringNotContainsString('a filter before sending', $this->run_($cloud, [$command])[1], 'No exclusion configured, no warning.');
            $output = $this->run_([...$cloud, 'AI_EXCLUDE_DEPARTMENTS' => 'Personální'], [$command])[1];
            $this->assertStringContainsString('[warn]  AI_EXCLUDE_DEPARTMENTS: a filter before sending. The text of an Inbox item that the classification rules file under an excluded department or type, or leave without a department (excluded departments) or unclassified (excluded types), is not given out by Contexico (0.34.0) and not read by the module; such an item gets no AI suggestion and its text never reaches Anthropic.', $output, $command);
            $this->assertStringContainsString('For AI in the document detail (AI_DOCUMENT_ASSISTANT) a document of an excluded department or type is never sent to the model.', $output, $command);
            $this->assertStringContainsString('Contexico sees only the values saved in Administration → Modules → Settings; a value set in .env is invisible to it and the module applies it itself.', $output, $command);
            $this->assertStringNotContainsString('do NOT', $output, $command);
        }
        $this->assertStringContainsString('AI_EXCLUDE_DEPARTMENTS and AI_EXCLUDE_TYPES: a filter before sending', $this->run_([...$cloud, 'AI_EXCLUDE_DEPARTMENTS' => 'A', 'AI_EXCLUDE_TYPES' => 'b'], ['check'])[1]);
        $this->assertStringNotContainsString('a filter before sending', $this->run_(['AI_MODEL' => 'm', 'AI_BASE_URL' => 'http://127.0.0.1:9', 'AI_EXCLUDE_DEPARTMENTS' => 'A'], ['check'])[1], 'A local model keeps the text in the network.');
        array_map('unlink', glob($cloud['AI_DATA_DIR'].'/*') ?: []);
        @rmdir($cloud['AI_DATA_DIR']);

        [$code, $output] = $this->run_(['AI_PROVIDER' => 'anthropic', 'AI_MODEL' => 'x'], ['check']);
        $this->assertSame([2, true], [$code, str_contains($output, 'Configuration error: The cloud provider sends document text to Anthropic')]);
    }

    public function test_check_and_eval_give_the_model_as_much_text_as_the_worker(): void
    {
        $model = new StubServer;
        $fixtures = sys_get_temp_dir().'/ai-suggest-eval-'.bin2hex(random_bytes(4));
        $case = dirname(__DIR__, 2).'/eval/fixtures/104-smlouva-dlouha-hodnoty-uprostred';
        mkdir($fixtures.'/104', 0777, true);
        copy(dirname(__DIR__, 2).'/eval/fixtures/catalog.json', $fixtures.'/catalog.json');
        copy($case.'/document.txt', $fixtures.'/104/document.txt');
        copy($case.'/expected.json', $fixtures.'/104/expected.json');
        $answer = (string) json_encode(['document_type_code' => 'smlouva', 'department' => '', 'fields' => [], 'overall_confidence' => 'low', 'reason' => '']);
        $anthropic = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $answer]], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]];
        $ollama = ['model' => 'm', 'message' => ['content' => $answer], 'prompt_eval_count' => 10, 'eval_count' => 5];
        $cloud = ['AI_PROVIDER' => 'anthropic', 'AI_MODEL' => 'm', 'AI_API_KEY' => 'k', 'AI_ALLOW_CLOUD' => '1', 'AI_CLOUD_ACK' => Config::CLOUD_ACK, 'AI_BASE_URL' => $model->url];
        $local = ['AI_MODEL' => 'm', 'AI_BASE_URL' => $model->url];
        $sent = function (array $env, array $response, string $command) use ($model, $fixtures): string {
            $model->respond([['status' => 200, 'body' => $response]]);
            $before = count($model->requests());
            $this->run_($env, $command === 'eval' ? ['eval', '--fixtures', $fixtures] : [$command]);
            $requests = $model->requests();
            $this->assertCount($before + 1, $requests, $command.': one call of the model');

            return (string) json_encode(json_decode($requests[count($requests) - 1]['body'] ?? '', true), JSON_UNESCAPED_UNICODE);
        };

        try {
            $runs = [
                'Anthropic by default' => [$cloud, $anthropic, true],
                'Anthropic with 12000' => [[...$cloud, 'AI_MAX_INPUT_CHARS' => '12000'], $anthropic, false],
                'Ollama by default' => [$local, $ollama, false],
                'Ollama with 100000' => [[...$local, 'AI_MAX_INPUT_CHARS' => '100000'], $ollama, true],
                'Ollama with 250000' => [[...$local, 'AI_MAX_INPUT_CHARS' => '250000'], $ollama, true],
            ];
            foreach ($runs as $run => [$env, $response, $whole]) {
                $body = $sent($env, $response, 'eval');
                $this->assertStringContainsString('SPB-2026-0418', $body, $run);
                foreach (['1 286 400,00 Kč', '31. 3. 2029'] as $middle) {
                    $this->assertSame($whole, str_contains($body, $middle), "eval, $run: the middle of the contract");
                }
                foreach (['50', '0'] as $set) {
                    $body = $sent([...$env, 'AI_MAX_INPUT_CHARS' => $set], $response, 'check');
                    $this->assertStringContainsString(substr((string) json_encode(Application::SAMPLE, JSON_UNESCAPED_UNICODE), 1, -1), $body, "check, $run, $set: the whole sample, as the worker would send it");
                }
            }
        } finally {
            $model->stop();
            array_map('unlink', [$fixtures.'/104/document.txt', $fixtures.'/104/expected.json', $fixtures.'/catalog.json']);
            rmdir($fixtures.'/104');
            rmdir($fixtures);
        }
    }

    public function test_eval_prints_a_report_as_text_or_json_and_explains_bad_fixtures(): void
    {
        $env = ['AI_PROVIDER' => 'fake', 'AI_ENV' => 'testing', 'AI_FAKE_FIXTURE' => '/nonexistent'];

        [$code, $output] = $this->run_($env, ['eval']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('documents: 105', $output);
        $this->assertStringContainsString('References found:', $output, 'The 76 cases of the linking set (Contexico 0.18 and 0.19) expect references.');

        $file = sys_get_temp_dir().'/ai-suggest-references-'.bin2hex(random_bytes(4)).'.json';
        [$code, $output] = $this->run_($env, ['eval', '--json', '--references', $file]);
        $json = json_decode((string) substr($output, (int) strpos($output, '{')), true);
        $this->assertSame([0, 105, 'fake'], [$code, $json['documents'] ?? null, $json['provider'] ?? null]);
        $written = json_decode((string) file_get_contents($file), true);
        unlink($file);
        $this->assertSame([], $written['39-link-fv-objednavka-smlouva'] ?? null, 'The references that passed the validator, per case, for the measurement in the core.');
        $this->assertSame(0, $json['relation_cases'] ?? null, 'Relations are counted only when asked for.');
        $this->assertStringNotContainsString('Relations found:', $this->run_($env, ['eval'])[1]);

        foreach ([[$env, ['eval', '--json', '--relations']], [[...$env, 'AI_RELATION_HINTS' => '1'], ['eval', '--json']]] as [$with, $argv]) {
            [$code, $output] = $this->run_($with, $argv);
            $json = json_decode((string) substr($output, (int) strpos($output, '{')), true);
            $this->assertSame([0, 76, 12, 0, 12], [$code, $json['relation_cases'] ?? null, $json['relations_expected'] ?? null, $json['relations_found'] ?? null, $json['relations_missing'] ?? null],
                'The 76 cases of the linking set expect their relations (12 mentions); the fake provider without a fixture finds none.');
        }
        $this->assertStringContainsString('Relations found:         0 of 12 expected, wrong: 0, missing: 12', $this->run_($env, ['eval', '--relations'])[1]);

        [$code, $output] = $this->run_($env, ['eval', '--fixtures', '/nonexistent']);
        $this->assertSame([2, true], [$code, str_contains($output, 'Fixture error: /nonexistent/catalog.json is missing')]);

        [$code, $output] = $this->run_([], ['help']);
        $this->assertSame([0, true], [$code, str_contains($output, 'Usage: bin/ai-suggest')]);
    }

    public function test_worker_status_retry_failed_and_purge_work_on_the_queue(): void
    {
        $data = sys_get_temp_dir().'/ai-suggest-cli-'.bin2hex(random_bytes(4));
        mkdir($data);
        file_put_contents("$data/fake.json", (string) json_encode(['default' => ['document_type_code' => 'faktura', 'department' => '', 'overall_confidence' => 'low', 'reason' => '', 'fields' => [
            ['key' => 'invoice_number', 'value' => 'FV-2026-1001', 'evidence' => 'FV-2026-1001', 'confidence' => 'high'],
            ['key' => 'due_date', 'value' => '2030-01-01', 'evidence' => 'Splatnost 1. 1. 2030', 'confidence' => 'high'],
        ]]]));
        $contexico = new StubServer;
        try {
            $store = JobStore::inDirectory($data);
            $store->enqueue('evt_ok', 42, time());
            $store->enqueue('evt_gone', 43, time() + 1);
            $contexico->respond([
                ['status' => 200, 'body' => ['data' => ['values' => []]]],
                ['status' => 200, 'body' => ['data' => ['id' => 42, 'rule_suggestion' => null]]],
                ['status' => 200, 'body' => ['data' => array_map(fn (array $type) => [...$type, 'version' => 1], Fixtures::catalog()->types)]],
                ['status' => 200, 'body' => ['data' => Fixtures::catalog()->departments]],
                ['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]],
                ['status' => 200, 'body' => ['data' => []]],
                ['status' => 403, 'body' => []],
            ]);
            $env = ['AI_PROVIDER' => 'fake', 'AI_ENV' => 'testing', 'AI_FAKE_FIXTURE' => "$data/fake.json", 'AI_DATA_DIR' => $data, 'CONTEXICO_URL' => $contexico->url, 'CONTEXICO_TOKEN' => 'ctx_t', 'AI_DEBUG_LOG_PROMPTS' => '1'];
            $store->claim(time() + 5);
            $store->recoverInterrupted(time());

            sleep(1);
            [$code, $output] = $this->run_($env, ['worker', '--once']);
            $this->assertSame(0, $code, $output);
            $this->assertStringContainsString('AI provider: fake', $output);
            $this->assertStringContainsString('[warn]  AI_DEBUG_LOG_PROMPTS=1', $output);
            $this->assertStringContainsString(' suggested', $output);
            $this->assertStringContainsString(' contexico_403', $output);
            $usage = array_values(array_filter($contexico->requests(), fn (array $r) => $r['method'] === 'PUT' && $r['path'] === '/api/ext/v1/usage'));
            $this->assertCount(1, $usage, 'The worker reported its usage once the queue was empty.');
            $records = json_decode($usage[0]['body'], true)['records'];
            $this->assertSame([['date' => gmdate('Y-m-d'), 'provider' => 'fake', 'model' => 'fake', 'requests' => 1, 'succeeded' => 1, 'failed' => 0]], array_map(fn (array $r) => array_diff_key($r, ['input_tokens' => 1, 'output_tokens' => 1]), $records));
            foreach (['Ukázková dodávka', 'FV-2026-1001', '"42"', 'item'] as $content) {
                $this->assertStringNotContainsString($content, $usage[0]['body'], 'Counts only.');
            }
            foreach (glob("$data/ai-suggest.*") ?: [] as $file) {
                $this->assertStringNotContainsString('Ukázková dodávka', (string) file_get_contents($file), basename($file).' never holds document text.');
            }
            $this->assertStringContainsString('Ukázková dodávka', (string) file_get_contents("$data/debug-prompts.log"), 'Only the debug log, switched on here.');

            $store->enqueue('evt_wait', 44, time());
            $store->later(3, 'waiting_limit', 'waiting_limit', time() + 3600, time());
            [, $output] = $this->run_($env, ['status']);
            $this->assertStringContainsString('Set in .env (the administration cannot change them): AI_PROVIDER, AI_ENV, AI_FAKE_FIXTURE, AI_DATA_DIR, AI_DEBUG_LOG_PROMPTS', $output);
            $this->assertStringContainsString('[warn]  settings from Contexico not available (contexico_403)', $output);
            $this->assertStringContainsString('Administration fields locked by .env: provider', $output);
            $this->assertStringContainsString('[dropped] job 1, item 42: due_date=evidence_not_in_text', $output);
            $put = array_values(array_filter($contexico->requests(), fn (array $r) => $r['method'] === 'PUT' && str_ends_with($r['path'], '/suggestion')));
            $this->assertSame(['due_date' => 'evidence_not_in_text'], json_decode($put[0]['body'], true)['dropped'] ?? null, 'The codes go with the suggestion.');
            $this->assertStringContainsString('"dropped":"{\\"due_date\\":\\"evidence_not_in_text\\"}"', (string) file_get_contents("$data/ai-suggest.log"));
            $this->assertStringContainsString('Jobs: queued 0, processing 0, waiting limit 1, done 1, skipped 0, failed 1', $output);
            $this->assertStringContainsString('[warn]  1 job(s) waiting for a limit', $output);
            $this->assertStringContainsString('Model calls: last hour 1 / no limit', $output);
            $this->assertStringContainsString('[failed] job 2, item 43, contexico_403, 1 attempt(s)', $output);

            $this->assertStringContainsString('Back in the queue: 1', $this->run_($env, ['retry-failed'])[1]);
            $this->assertStringContainsString('Removed 0 finished job(s) and 0 usage record(s) older than 30 days', $this->run_($env, ['purge'])[1]);
        } finally {
            $contexico->stop();
            array_map('unlink', glob("$data/*") ?: []);
            rmdir($data);
        }

        $this->assertSame(1, $this->run_(['AI_PROVIDER' => 'fake', 'AI_ENV' => 'testing', 'AI_DATA_DIR' => $data], ['worker', '--once'])[0], 'Without the Contexico address the worker does not start.');
        [$code, $output] = $this->run_([], ['serve']);
        $this->assertSame([1, true], [$code, str_contains($output, 'set CONTEXICO_WEBHOOK_SECRET')]);
    }

    public function test_the_worker_skips_an_item_by_an_exclusion_contexico_does_not_see_and_by_a_refusal_of_contexico(): void
    {
        $data = sys_get_temp_dir().'/ai-suggest-exclusions-'.bin2hex(random_bytes(4));
        mkdir($data);
        file_put_contents("$data/fake.json", (string) json_encode(['fail' => 'must_not_be_called']));
        $contexico = new StubServer;
        try {
            $store = JobStore::inDirectory($data);
            $catalog = [
                ['status' => 200, 'body' => ['data' => array_map(fn (array $type) => [...$type, 'version' => 1], Fixtures::catalog()->types)]],
                ['status' => 200, 'body' => ['data' => Fixtures::catalog()->departments]],
            ];
            $env = ['AI_PROVIDER' => 'fake', 'AI_ENV' => 'testing', 'AI_FAKE_FIXTURE' => "$data/fake.json", 'AI_DATA_DIR' => $data, 'CONTEXICO_URL' => $contexico->url, 'CONTEXICO_TOKEN' => 'ctx_t'];

            $store->enqueue('evt_env', 42, time());
            $contexico->respond([
                ['status' => 200, 'body' => ['data' => ['values' => ['exclude_departments' => '', 'exclude_types' => '']]]],
                ['status' => 200, 'body' => ['data' => ['id' => 42, 'rule_suggestion' => null]]],
                ...$catalog,
            ]);
            [$code, $output] = $this->run_([...$env, 'AI_EXCLUDE_DEPARTMENTS' => 'Personální'], ['worker', '--once']);
            $this->assertSame(0, $code, $output);
            $this->assertStringContainsString(' unclassified', $output, 'Set only in .env: Contexico does not see it, the module applies it.');
            $this->assertNotContains('/api/ext/v1/inbox/42/text', array_column($contexico->requests(), 'path'));

            $store->enqueue('evt_core', 43, time());
            $contexico->respond([
                ['status' => 200, 'body' => ['data' => ['values' => []]]],
                ['status' => 200, 'body' => ['data' => ['id' => 43, 'rule_suggestion' => null]]],
                ...$catalog,
                ['status' => 403, 'body' => ['error' => ['code' => 'item_unclassified', 'message' => 'Refused.']]],
            ]);
            [$code, $output] = $this->run_($env, ['worker', '--once']);
            $this->assertSame(0, $code, $output);
            $this->assertStringContainsString(' unclassified_by_core', $output, 'The module does not know the exclusion yet, Contexico refuses the text.');

            [, $output] = $this->run_($env, ['status']);
            $this->assertStringContainsString('done 0, skipped 2, failed 0', $output);
            $this->assertStringContainsString('Model calls: last hour 0 / no limit', $output);
            $this->assertNotContains('PUT', array_column($contexico->requests(), 'method'));
        } finally {
            $contexico->stop();
            array_map('unlink', glob("$data/*") ?: []);
            rmdir($data);
        }
    }

    public function test_serve_answers_webhooks_over_http_within_a_second(): void
    {
        $data = sys_get_temp_dir().'/ai-suggest-serve-'.bin2hex(random_bytes(4));
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $env = ['AI_DATA_DIR' => $data, 'CONTEXICO_WEBHOOK_SECRET' => 'whsec_serve', 'AI_PROVIDER' => 'fake', 'AI_ENV' => 'testing', 'PATH' => (string) getenv('PATH')];
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2).'/bin/ai-suggest', 'serve', '--port', (string) $port], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
        $this->assertIsResource($process);
        try {
            for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
                usleep(100_000);
            }
            $post = function (string $body, ?string $signature, string $method = 'POST') use ($port): array {
                $curl = curl_init("http://127.0.0.1:$port/webhook");
                $this->assertNotFalse($curl);
                curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method === 'GET' ? 'GET' : 'POST', CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Contexico-Signature: '.$signature]]);
                $started = microtime(true);
                $answer = (string) curl_exec($curl);

                return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $answer, microtime(true) - $started];
            };
            $body = (string) json_encode(['id' => 'evt_http', 'type' => 'inbox.item_text_ready', 'data' => ['inbox_item_id' => 7]]);

            [$status, $answer, $seconds] = $post($body, Signature::sign('whsec_serve', time(), $body));
            $this->assertSame([202, '{"status":"queued"}'], [$status, $answer]);
            $this->assertLessThan(1.0, $seconds);
            $this->assertSame('{"status":"duplicate"}', $post($body, Signature::sign('whsec_serve', time(), $body))[1]);
            $this->assertSame(401, $post($body, 't=1,v1='.str_repeat('0', 64))[0]);
            $this->assertSame(405, $post('', null, 'GET')[0]);
            $this->assertSame(1, JobStore::inDirectory($data)->counts()['queued']);
        } finally {
            proc_terminate($process);
            proc_close($process);
            exec('pkill -f '.escapeshellarg("127.0.0.1:$port"));
            array_map('unlink', glob("$data/*") ?: []);
            is_dir($data) && rmdir($data);
        }
    }
}
