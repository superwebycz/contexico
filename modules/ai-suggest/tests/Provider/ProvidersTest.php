<?php

namespace AiSuggest\Tests\Provider;

use AiSuggest\Config\Config;
use AiSuggest\Config\ConfigException;
use AiSuggest\Http\CurlTransport;
use AiSuggest\Http\TransportException;
use AiSuggest\Provider\AnthropicProvider;
use AiSuggest\Provider\FakeProvider;
use AiSuggest\Provider\JsonOutput;
use AiSuggest\Provider\OllamaProvider;
use AiSuggest\Provider\OpenAiCompatibleProvider;
use AiSuggest\Provider\ProviderException;
use AiSuggest\Provider\ProviderFactory;
use AiSuggest\Settings\DocumentAssistant;
use AiSuggest\Suggestion\OutputSchema;
use AiSuggest\Suggestion\Prompt;
use AiSuggest\Tests\Support\StubServer;
use AiSuggest\Webhook\Receiver;
use Http\Discovery\Psr18ClientDiscovery;
use Nyholm\Psr7\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class ProvidersTest extends TestCase
{
    private const ANSWER = ['document_type_code' => 'faktura', 'department' => 'Finanční', 'fields' => [], 'overall_confidence' => 'high', 'reason' => 'Faktura.'];

    private StubServer $stub;

    protected function setUp(): void
    {
        $this->stub = new StubServer;
    }

    protected function tearDown(): void
    {
        $this->stub->stop();
    }

    private function prompt(): Prompt
    {
        return new Prompt('system instructions', 'user part with the document', 'the document', false);
    }

    private function transport(int $timeout = 5): CurlTransport
    {
        return new CurlTransport([$this->stub->url], $timeout);
    }

    private function ollama(int $timeout = 5): OllamaProvider
    {
        return new OllamaProvider($this->transport($timeout), $this->stub->url, 'local-model');
    }

    public function test_ollama_sends_the_schema_and_reads_the_answer_and_tokens(): void
    {
        $this->stub->respond([['status' => 200, 'body' => ['model' => 'local-model:7b', 'message' => ['role' => 'assistant', 'content' => json_encode(self::ANSWER)], 'done' => true, 'prompt_eval_count' => 321, 'eval_count' => 45]]]);

        $result = $this->ollama()->suggest($this->prompt(), OutputSchema::schema());

        $this->assertSame([self::ANSWER, 321, 45, 'local-model:7b'], [$result->output, $result->inputTokens, $result->outputTokens, $result->model]);
        $request = $this->stub->requests()[0];
        $body = json_decode($request['body'], true);
        $this->assertSame(['POST', '/api/chat'], [$request['method'], $request['path']]);
        $this->assertSame([false, OutputSchema::schema(), 0, 'local-model'], [$body['stream'], $body['format'], $body['options']['temperature'], $body['model']]);
        $this->assertSame(['system', 'user'], array_column($body['messages'], 'role'));
        $this->assertFalse($this->ollama()->isCloud());
        $this->assertSame('ollama', $this->ollama()->name());
    }

    public function test_openai_compatible_server_with_key_usage_and_a_fenced_answer(): void
    {
        $this->stub->respond([['status' => 200, 'body' => ['model' => 'qwen', 'choices' => [['message' => ['content' => "Zde je výsledek:\n```json\n".json_encode(self::ANSWER)."\n```"]]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20]]]]);
        $provider = new OpenAiCompatibleProvider($this->transport(), $this->stub->url.'/v1', 'qwen', 'local-secret-key');

        $result = $provider->suggest($this->prompt(), OutputSchema::schema());

        $this->assertSame([self::ANSWER, 100, 20], [$result->output, $result->inputTokens, $result->outputTokens]);
        $request = $this->stub->requests()[0];
        $this->assertSame('/v1/chat/completions', $request['path']);
        $this->assertSame('Bearer local-secret-key', $request['headers']['authorization']);
        $this->assertSame('json_schema', json_decode($request['body'], true)['response_format']['type']);
        $this->assertSame('openai-compatible', $provider->name());

        $this->stub->respond([['status' => 200, 'body' => ['choices' => [['message' => ['content' => json_encode(self::ANSWER)]]]]]]);
        (new OpenAiCompatibleProvider($this->transport(), $this->stub->url, 'qwen'))->suggest($this->prompt(), OutputSchema::schema());
        $this->assertSame('/v1/chat/completions', $this->stub->requests()[1]['path']);
        $this->assertArrayNotHasKey('authorization', $this->stub->requests()[1]['headers']);
    }

    /**
     * @return array<string, array{0: array{status: int, body: mixed, delay?: int}, 1: string, 2: bool}>
     */
    public static function failures(): array
    {
        return [
            'invalid json' => [['status' => 200, 'body' => ['message' => ['content' => 'Faktura, myslím.']]], 'invalid_json', false],
            'empty output' => [['status' => 200, 'body' => ['message' => ['content' => '']]], 'empty_output', false],
            'list instead of object' => [['status' => 200, 'body' => ['message' => ['content' => '[1, 2]']]], 'invalid_json', false],
            'not json at all' => [['status' => 200, 'body' => '<html>'], 'invalid_response', false],
            'unauthorized' => [['status' => 401, 'body' => ['error' => 'no']], 'http_401', false],
            'rate limited' => [['status' => 429, 'body' => []], 'http_429', true],
            'server error' => [['status' => 500, 'body' => []], 'http_500', true],
            'redirect elsewhere' => [['status' => 302, 'body' => [], 'headers' => ['Location' => 'https://example.org/']], 'http_302', false],
            'timeout' => [['status' => 200, 'body' => [], 'delay' => 3], 'timeout', true],
        ];
    }

    /**
     * @param  array{status: int, body: mixed, delay?: int}  $response
     */
    #[DataProvider('failures')]
    public function test_failures_are_temporary_or_permanent(array $response, string $code, bool $temporary): void
    {
        $this->stub->respond([$response]);

        try {
            $this->ollama(1)->suggest($this->prompt(), OutputSchema::schema());
            $this->fail('Expected a provider failure.');
        } catch (ProviderException $e) {
            $this->assertSame([$code, $temporary], [$e->code_, $e->temporary]);
        }
        $this->assertCount(1, $this->stub->requests(), 'One attempt; the worker decides about retries, redirects are not followed.');
    }

    public function test_requests_outside_the_allowed_addresses_never_leave_the_module(): void
    {
        $transport = $this->transport();

        foreach (['http://127.0.0.2:9/api/chat', 'https://example.org/v1/messages', str_replace('127.0.0.1', 'localhost', $this->stub->url).'/x', 'ftp://127.0.0.1/x'] as $url) {
            try {
                $transport->sendRequest(new Request('POST', $url));
                $this->fail("$url should be blocked");
            } catch (TransportException $e) {
                $this->assertSame('blocked_target', $e->kind);
                $this->assertSame($url, (string) $e->getRequest()->getUri());
            }
        }
        $this->assertSame([], $this->stub->requests());

        $elsewhere = new OllamaProvider($transport, 'http://127.0.0.2:11434', 'm');
        try {
            $elsewhere->suggest($this->prompt(), []);
            $this->fail('blocked');
        } catch (ProviderException $e) {
            $this->assertSame(['blocked_target', false], [$e->code_, $e->temporary]);
        }

        $this->assertNull(CurlTransport::origin('mailto:x@example.test'));
        $this->assertSame('https://example.org:443', CurlTransport::origin('HTTPS://Example.org/v1'));
        $this->stub->respond([['status' => 200, 'body' => ['ok' => true]]]);
        $this->assertSame(200, $transport->sendRequest(new Request('GET', $this->stub->url.'/health'))->getStatusCode());
        $this->assertSame('GET', $this->stub->requests()[0]['method']);
    }

    private function anthropic(bool $fallbacks = true, ?string $effort = 'low'): AnthropicProvider
    {
        return new AnthropicProvider($this->transport(), $this->stub->url, 'anthropic-test-key-never-logged', 'claude-model-from-config', $effort, $fallbacks);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function message(array $overrides = []): array
    {
        return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-model-from-config', 'content' => [['type' => 'text', 'text' => json_encode(self::ANSWER)]], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1200, 'output_tokens' => 80], ...$overrides];
    }

    public function test_anthropic_uses_structured_output_through_the_sdk_and_the_module_transport(): void
    {
        $this->stub->respond([['status' => 200, 'body' => self::message()]]);

        $result = $this->anthropic()->suggest($this->prompt(), OutputSchema::schema());

        $this->assertSame([self::ANSWER, 1200, 80, 'claude-model-from-config'], [$result->output, $result->inputTokens, $result->outputTokens, $result->model]);
        $request = $this->stub->requests()[0];
        $body = json_decode($request['body'], true);
        $this->assertSame('/v1/messages', parse_url($request['path'], PHP_URL_PATH));
        $this->assertSame('anthropic-test-key-never-logged', $request['headers']['x-api-key']);
        $this->assertSame('2023-06-01', $request['headers']['anthropic-version']);
        $this->assertStringContainsString('server-side-fallback-2026-07-01', $request['headers']['anthropic-beta']);
        $this->assertSame(['type' => 'json_schema', 'schema' => OutputSchema::schema()], $body['output_config']['format']);
        $this->assertSame(['low', 'default', 'system instructions', 'claude-model-from-config'], [$body['output_config']['effort'], $body['fallbacks'], $body['system'], $body['model']]);
        $this->assertArrayNotHasKey('traceparent', $request['headers'], 'No OpenTelemetry propagation.');
        $this->assertTrue($this->anthropic()->isCloud());
        $this->assertSame('anthropic', $this->anthropic()->name());

        $this->stub->respond([['status' => 200, 'body' => self::message()]]);
        $this->anthropic(false, null)->suggest($this->prompt(), OutputSchema::schema());
        $plain = json_decode($this->stub->requests()[1]['body'], true);
        $this->assertArrayNotHasKey('fallbacks', $plain);
        $this->assertArrayNotHasKey('effort', $plain['output_config']);
    }

    /**
     * @return array<string, array{0: array{status: int, body: mixed}, 1: string, 2: bool}>
     */
    public static function anthropicFailures(): array
    {
        return [
            'refusal' => [['status' => 200, 'body' => self::message(['stop_reason' => 'refusal'])], 'refusal', false],
            'cut off' => [['status' => 200, 'body' => self::message(['stop_reason' => 'max_tokens'])], 'output_truncated', false],
            'no text' => [['status' => 200, 'body' => self::message(['content' => []])], 'empty_output', false],
            'invalid key' => [['status' => 401, 'body' => ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']]], 'http_401', false],
            'bad request' => [['status' => 400, 'body' => ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'x']]], 'http_400', false],
            'rate limited' => [['status' => 429, 'body' => ['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'x']]], 'http_429', true],
            'overloaded' => [['status' => 529, 'body' => ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'x']]], 'http_529', true],
        ];
    }

    /**
     * @param  array{status: int, body: mixed}  $response
     */
    #[DataProvider('anthropicFailures')]
    public function test_anthropic_failures_are_classified_without_exposing_the_key(array $response, string $code, bool $temporary): void
    {
        $this->stub->respond([$response]);

        try {
            $this->anthropic()->suggest($this->prompt(), OutputSchema::schema());
            $this->fail('Expected a failure.');
        } catch (ProviderException $e) {
            $this->assertSame([$code, $temporary], [$e->code_, $e->temporary]);
            $this->assertStringNotContainsString('anthropic-test-key', $e->getMessage());
        }
        $this->assertCount(1, $this->stub->requests(), 'The SDK does not retry on its own.');
    }

    public function test_the_sdk_sends_every_request_through_the_module_transport_and_only_to_the_base_url(): void
    {
        $recording = new class($this->transport()) implements ClientInterface
        {
            /** @var list<string> */
            public array $urls = [];

            public function __construct(private readonly ClientInterface $inner) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->urls[] = (string) $request->getUri();

                return $this->inner->sendRequest($request);
            }
        };
        $this->stub->respond([['status' => 200, 'body' => self::message()]]);

        (new AnthropicProvider($recording, $this->stub->url, 'k', 'm'))->suggest($this->prompt(), OutputSchema::schema());

        $this->assertCount(1, $recording->urls, 'Exactly the one request the stub received went through the given transport.');
        $this->assertCount(1, $this->stub->requests());
        $this->assertStringStartsWith($this->stub->url.'/v1/messages', $recording->urls[0]);

        $discovered = Psr18ClientDiscovery::find();
        $this->assertInstanceOf(CurlTransport::class, $discovered, 'Whatever the SDK finds by discovery is a transport that allows no address.');
        try {
            $discovered->sendRequest(new Request('POST', $this->stub->url.'/v1/messages'));
            $this->fail('A discovered client must not send.');
        } catch (TransportException $e) {
            $this->assertSame('blocked_target', $e->kind);
        }
        $this->assertCount(1, $this->stub->requests(), 'Nothing more reached the stub.');
    }

    public function test_the_factory_wires_the_cloud_provider_to_the_configured_base_url_only(): void
    {
        $config = new Config(['AI_PROVIDER' => 'anthropic', 'AI_BASE_URL' => $this->stub->url, 'AI_MODEL' => 'm', 'AI_API_KEY' => 'k', 'AI_ALLOW_CLOUD' => '1', 'AI_CLOUD_ACK' => Config::CLOUD_ACK]);
        $this->stub->respond([['status' => 200, 'body' => self::message()]]);

        (new ProviderFactory($config))->create(new CurlTransport([$config->baseUrl()], 5))->suggest($this->prompt(), OutputSchema::schema());

        $this->assertSame(['POST /v1/messages'], array_map(fn (array $r) => $r['method'].' '.parse_url($r['path'], PHP_URL_PATH), $this->stub->requests()));
    }

    public function test_anthropic_without_a_server_is_temporary_and_elsewhere_is_blocked(): void
    {
        $down = new AnthropicProvider(new CurlTransport(['http://127.0.0.1:9'], 2), 'http://127.0.0.1:9', 'k', 'm');
        try {
            $down->suggest($this->prompt(), []);
            $this->fail('down');
        } catch (ProviderException $e) {
            $this->assertSame(['connect_failed', true], [$e->code_, $e->temporary]);
        }

        $blocked = new AnthropicProvider($this->transport(), 'https://api.example.org', 'k', 'm');
        try {
            $blocked->suggest($this->prompt(), []);
            $this->fail('blocked');
        } catch (ProviderException $e) {
            $this->assertSame(['blocked_target', false], [$e->code_, $e->temporary]);
        }
        $this->assertSame([], $this->stub->requests());
    }

    public function test_the_fake_provider_follows_its_fixture_and_the_strict_parser(): void
    {
        $fake = new FakeProvider(['rules' => [['contains' => 'smlouva', 'output' => ['document_type_code' => 'smlouva']]], 'default' => ['document_type_code' => 'faktura']]);

        $this->assertSame(['document_type_code' => 'smlouva'], $fake->suggest(new Prompt('', '', 'Kupní smlouva', false), [])->output);
        $this->assertSame(['document_type_code' => 'faktura'], $fake->suggest(new Prompt('', '', 'něco', false), [])->output);
        $this->assertSame('', (new FakeProvider([]))->suggest(new Prompt('', '', 'x', false), [])->output['document_type_code']);
        $this->assertSame([false, 'fake'], [$fake->isCloud(), $fake->name()]);
        $started = microtime(true);
        $this->assertSame(['document_type_code' => 'faktura'], (new FakeProvider(['delay_ms' => 300, 'default' => ['document_type_code' => 'faktura']]))->suggest(new Prompt('', '', 'x', false), [])->output);
        $this->assertGreaterThanOrEqual(0.3, microtime(true) - $started, 'delay_ms makes a slow model for measuring the module.');
        $this->assertSame(15000, FakeProvider::MAX_DELAY_MS);

        $file = sys_get_temp_dir().'/fake-'.bin2hex(random_bytes(3)).'.json';
        file_put_contents($file, json_encode(['fail' => 'http_503']));
        try {
            FakeProvider::fromFile($file)->suggest(new Prompt('', '', 'x', false), []);
            $this->fail('fail');
        } catch (ProviderException $e) {
            $this->assertSame(['http_503', true], [$e->code_, $e->temporary]);
        }
        unlink($file);
        $this->assertSame('', FakeProvider::fromFile('/nonexistent')->suggest(new Prompt('', '', 'x', false), [])->output['document_type_code']);

        $this->assertSame(['a' => 1], JsonOutput::parse('  {"a": 1} '));
        $this->expectExceptionObject(ProviderException::permanent('invalid_json'));
        JsonOutput::parse("```json\n{\"a\":1}\n```\n```json\n{\"b\":2}\n```");
    }

    public function test_ollama_asks_for_a_context_for_the_whole_prompt_about_a_document(): void
    {
        $context = fn (string $system, string $user, string $task = Prompt::DOCUMENT_SUMMARY) => OllamaProvider::contextLength(new Prompt($system, $user, '', false, $task));
        $this->assertSame(4096, $context('system', 'krátký', Prompt::DOCUMENT_QUESTION), 'At least CONTEXT_MIN.');
        $this->assertSame(4096, $context('', str_repeat('x', 4096)), '2 048 tokens and 2 048 for the answer still fit CONTEXT_MIN.');
        $this->assertSame(8192, $context('', str_repeat('x', 4097)), 'One token more doubles the context.');
        $this->assertSame(16384, $context('', str_repeat('x', 28672)), '14 336 tokens and 2 048 for the answer fit 16 384 exactly.');
        $this->assertSame(32768, $context('', str_repeat('x', 28673)), 'Rounded up to the next power of two, not to a step.');
        $this->assertSame(16384, $context(str_repeat('x', 672), str_repeat('x', 28000)), 'The system rules count too.');
        $this->assertSame(32768, $context(str_repeat('x', 673), str_repeat('x', 28000)), 'The system rules count too.');
        $this->assertSame(16384, $context('', str_repeat('ř', 14336)), 'Bytes, not characters: a Czech letter counts two bytes.');
        $this->assertSame(32768, $context('', str_repeat('ř', 14337)), 'Bytes, not characters: a Czech letter counts two bytes.');
        $this->assertSame(OllamaProvider::CONTEXT_MAX, $context('', str_repeat('x', 258048)), '129 024 tokens and 2 048 for the answer fit CONTEXT_MAX exactly.');
        $this->assertSame(OllamaProvider::CONTEXT_MAX, $context('', str_repeat('x', 258049)), 'Never above CONTEXT_MAX.');
        $this->assertSame(OllamaProvider::CONTEXT_MAX, $context('', str_repeat('x', 1_000_000)), 'Never above CONTEXT_MAX.');

        $this->stub->respond([['status' => 200, 'body' => ['message' => ['content' => json_encode(self::ANSWER)]]]]);
        $long = str_repeat('ř', 15000);
        foreach ([Prompt::SUGGESTION, Prompt::DOCUMENT_SUMMARY, Prompt::DOCUMENT_QUESTION, Prompt::LINKING_WORDS, Prompt::FILTER_ASSISTANT] as $task) {
            $this->assertSame(self::ANSWER, $this->ollama()->suggest(new Prompt('system', $long, '', false, $task), [])->output, $task);
        }
        $this->ollama()->suggest($this->prompt(), OutputSchema::schema());
        $options = array_map(fn (array $request) => json_decode($request['body'], true)['options'] ?? null, $this->stub->requests());
        $this->assertSame([
            ['temperature' => 0, 'num_ctx' => 32768],
            ['temperature' => 0, 'num_ctx' => 32768],
            ['temperature' => 0, 'num_ctx' => 32768],
            ['temperature' => 0],
            ['temperature' => 0],
            ['temperature' => 0, 'num_ctx' => 4096],
        ], $options, 'The field suggestion, the summary and the question get a context for the whole prompt; the short prompts without a document keep the default.');
    }

    public function test_the_longest_prompt_about_a_document_reaches_every_provider_whole(): void
    {
        $sentence = 'Výpovědní lhůta činí tři měsíce a počíná běžet prvním dnem měsíce. ';
        $payload = [
            'task' => 'question', 'locale' => 'cs', 'question' => str_repeat('ř', DocumentAssistant::MAX_QUESTION),
            'history' => array_fill(0, DocumentAssistant::MAX_HISTORY, ['question' => str_repeat('ř', DocumentAssistant::MAX_QUESTION), 'answer' => str_repeat('é', DocumentAssistant::MAX_HISTORY_ANSWER)]),
            'document' => ['department' => 'Právní oddělení', 'type_code' => 'smlouva', 'data' => str_repeat('ž', DocumentAssistant::MAX_DATA_BYTES / 2)],
            'files' => [['id' => 7, 'name' => 'smlouva.pdf', 'text' => ''], ['id' => 9, 'name' => 'dodatek.pdf', 'text' => '']],
            'complete' => false, 'limits' => ['seconds' => 60, 'bytes' => 65536, 'deadline' => 1_800_000_060.5], 'settings' => ['document_assistant' => true],
        ];
        $encode = fn (array $payload) => (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $room = Receiver::DOCUMENT_BODY - strlen($encode($payload)) - 12;
        $text = mb_strcut(str_repeat($sentence, (int) ceil($room / strlen($sentence))), 0, intdiv($room, 2));
        $payload['files'][0]['text'] = $text.'KONEC7';
        $payload['files'][1]['text'] = mb_strcut($text, 0, $room - strlen($text)).'KONEC9';
        $this->assertLessThanOrEqual(Receiver::DOCUMENT_BODY, strlen($encode($payload)));
        $this->assertGreaterThan(Receiver::DOCUMENT_BODY - 16, strlen($encode($payload)), 'As long as the route accepts.');
        $request = DocumentAssistant::request($payload);
        $this->assertNotNull($request);
        $prompt = DocumentAssistant::prompt($request);
        $schema = DocumentAssistant::schema($request);
        $this->assertStringContainsString("KONEC7\n</file-", $prompt->user);
        $this->assertStringContainsString("KONEC9\n</file-", $prompt->user);
        $answer = ['answer' => 'Tři měsíce.', 'found' => true, 'citations' => [['file_id' => 7, 'quote' => 'Výpovědní lhůta činí tři měsíce']]];

        $this->stub->respond([['status' => 200, 'body' => ['message' => ['content' => json_encode($answer)]]]]);
        $this->assertSame($answer, $this->ollama()->suggest($prompt, $schema)->output);
        $sent = json_decode($this->stub->requests()[0]['body'], true);
        $this->assertSame([$prompt->system, $prompt->user], array_column($sent['messages'], 'content'), 'Ollama gets the whole prompt.');
        $this->assertSame(OllamaProvider::contextLength($prompt), $sent['options']['num_ctx']);
        $this->assertSame(OllamaProvider::CONTEXT_MAX, $sent['options']['num_ctx'], 'The longest prompt gets the largest context.');
        $czech = 2.25;
        $this->assertLessThanOrEqual(OllamaProvider::CONTEXT_MAX, (strlen($prompt->system) + strlen($prompt->user)) / $czech + OllamaProvider::CONTEXT_OUTPUT, 'At 2.25 bytes per token, the lowest ratio measured for Czech text (not the estimate), the longest prompt and the answer fit CONTEXT_MAX.');

        $this->stub->respond([['status' => 200, 'body' => self::message(['content' => [['type' => 'text', 'text' => json_encode($answer)]]])]]);
        $this->assertSame($answer, $this->anthropic()->suggest($prompt, $schema)->output);
        $sent = json_decode($this->stub->requests()[1]['body'], true);
        $this->assertSame([$prompt->system, $prompt->user, AnthropicProvider::MAX_TOKENS, $schema], [$sent['system'], $sent['messages'][0]['content'], $sent['max_tokens'], $sent['output_config']['format']['schema']], 'Anthropic gets the whole prompt and keeps 4 096 output tokens.');

        $this->stub->respond([['status' => 200, 'body' => ['choices' => [['message' => ['content' => json_encode($answer)]]]]]]);
        $this->assertSame($answer, (new OpenAiCompatibleProvider($this->transport(), $this->stub->url, 'm'))->suggest($prompt, $schema)->output);
        $sent = json_decode($this->stub->requests()[2]['body'], true);
        $this->assertSame($prompt->system, $sent['messages'][0]['content']);
        $this->assertStringStartsWith($prompt->user."\n\nAnswer with JSON", $sent['messages'][1]['content'], 'An OpenAI-compatible server gets the whole prompt too.');
    }

    public function test_the_fake_provider_answers_about_a_document_by_its_sections(): void
    {
        $answer = ['answer' => 'Tři měsíce.', 'found' => true, 'citations' => [['file_id' => 7, 'quote' => 'Výpovědní lhůta činí tři měsíce.']]];
        $unverifiable = ['answer' => 'Šest měsíců.', 'found' => true, 'citations' => [['file_id' => 7, 'quote' => 'Tato věta v dokladu není.']]];
        $fake = new FakeProvider(['document_question' => ['rules' => [
            ['question_contains' => 'lhůta', 'text_contains' => 'tři měsíce', 'output' => $answer],
            ['question_contains' => 'lhůta', 'output' => $unverifiable],
            ['text_contains' => 'Netkraj', 'output' => ['answer' => 'Netkraj.', 'found' => true, 'citations' => []]],
        ], 'default' => ['answer' => 'Nevím.', 'found' => false, 'citations' => []]], 'document_summary' => ['rules' => [['output' => ['summary' => 'Smlouva.']]]]]);
        $question = fn (string $text, string $document) => new Prompt('', str_repeat('u', 400), $text, false, Prompt::DOCUMENT_QUESTION, $document);

        $this->assertSame($answer, $fake->suggest($question('Jaká je lhůta?', 'Výpovědní lhůta činí tři měsíce.'), [])->output, 'Both conditions hold.');
        $this->assertSame($unverifiable, $fake->suggest($question('Jaká je lhůta?', 'Jiný text.'), [])->output, 'A citation Contexico cannot verify is answered as written.');
        $this->assertSame('Netkraj.', $fake->suggest($question('Kdo prodává?', 'Prodávající: Netkraj'), [])->output['answer']);
        $this->assertSame('Nevím.', $fake->suggest($question('Netkraj?', 'lhůta tři měsíce'), [])->output['answer'], 'question_contains looks at the question only, text_contains at the document only.');
        $this->assertSame(['summary' => 'Smlouva.'], $fake->suggest(new Prompt('', '', '', false, Prompt::DOCUMENT_SUMMARY, 'x'), [])->output, 'A rule without conditions always holds.');
        $result = $fake->suggest($question('Kdo?', ''), []);
        $this->assertSame([100, 50, 'fake'], [$result->inputTokens, $result->outputTokens, $result->model]);

        $plain = new FakeProvider([]);
        $this->assertSame(['answer' => '', 'found' => false, 'citations' => []], $plain->suggest($question('Kdo?', 'Text'), [])->output, 'Without a section: not in the document.');
        $this->assertSame(['summary' => 'Název: X Text přílohy.'], $plain->suggest(new Prompt('', '', '', false, Prompt::DOCUMENT_SUMMARY, "Název: X\n\nText\npřílohy. "), [])->output, 'Without a section: the beginning of the document.');
        $this->assertSame(['summary' => str_repeat('a', 300)], $plain->suggest(new Prompt('', '', '', false, Prompt::DOCUMENT_SUMMARY, '  '.str_repeat('a', 400)), [])->output);
        $this->assertSame('', (new FakeProvider(['document_question' => ['default' => $answer]]))->suggest(new Prompt('', '', 'x', false), [])->output['document_type_code'], 'The other tasks keep their own rules.');

        $failing = new FakeProvider(['document_summary' => ['fail' => 'http_503']]);
        $this->assertSame(['answer' => '', 'found' => false, 'citations' => []], $failing->suggest($question('Kdo?', ''), [])->output, 'The failure of one section only.');
        try {
            $failing->suggest(new Prompt('', '', '', false, Prompt::DOCUMENT_SUMMARY, 'x'), []);
            $this->fail('fail');
        } catch (ProviderException $e) {
            $this->assertSame(['http_503', true], [$e->code_, $e->temporary]);
        }
        try {
            (new FakeProvider(['fail' => 'timeout', 'document_question' => ['default' => $answer]]))->suggest($question('Kdo?', ''), []);
            $this->fail('fail');
        } catch (ProviderException $e) {
            $this->assertSame('timeout', $e->code_, 'The failure of the whole fixture applies to the sections too.');
        }
    }

    public function test_a_delay_above_15_seconds_is_allowed_only_for_the_document_tasks(): void
    {
        $slept = [];
        $sleep = function (int $microseconds) use (&$slept): void {
            $slept[] = $microseconds;
        };
        $fake = new FakeProvider(['delay_ms' => 20000, 'document_question' => ['delay_ms' => 45000], 'document_summary' => ['delay_ms' => 90000]], $sleep);
        foreach ([Prompt::SUGGESTION, Prompt::FILTER_ASSISTANT, Prompt::LINKING_WORDS, Prompt::DOCUMENT_QUESTION, Prompt::DOCUMENT_SUMMARY] as $task) {
            $fake->suggest(new Prompt('', '', '{}', false, $task, 'x'), []);
        }
        (new FakeProvider(['delay_ms' => 20000], $sleep))->suggest(new Prompt('', '', 'x', false, Prompt::DOCUMENT_QUESTION), []);
        (new FakeProvider(['delay_ms' => 300, 'document_summary' => ['delay_ms' => 0]], $sleep))->suggest(new Prompt('', '', '', false, Prompt::DOCUMENT_SUMMARY, 'x'), []);
        (new FakeProvider(['document_question' => ['delay_ms' => -5]], $sleep))->suggest(new Prompt('', '', 'x', false, Prompt::DOCUMENT_QUESTION), []);
        (new FakeProvider([], $sleep))->suggest(new Prompt('', '', 'x', false, Prompt::DOCUMENT_QUESTION), []);

        $this->assertSame([15_000_000, 15_000_000, 15_000_000, 45_000_000, 60_000_000, 15_000_000, 300_000], $slept, 'The other tasks stay within 15 s; a section may ask up to 60 s, without a delay of its own the fixture\'s applies.');
        $this->assertSame([15000, 60000], [FakeProvider::MAX_DELAY_MS, FakeProvider::MAX_DOCUMENT_DELAY_MS]);
        try {
            (new ProviderFactory(new Config(['AI_PROVIDER' => 'fake', 'AI_ENV' => 'production'])))->create(new CurlTransport([], 1));
            $this->fail('production');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('AI_ENV=production', $e->getMessage(), 'The guard against production stays.');
        }
    }
}
