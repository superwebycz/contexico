<?php

namespace AiSuggest\Tests\Settings;

use AiSuggest\Config\Config;
use AiSuggest\Http\CurlTransport;
use AiSuggest\Provider\ModelCatalog;
use AiSuggest\Provider\ProviderException;
use AiSuggest\Provider\ProviderFactory;
use AiSuggest\Queue\JobStore;
use AiSuggest\Settings\AdminSettings;
use AiSuggest\Settings\Messages;
use AiSuggest\Settings\SettingsEndpoint;
use AiSuggest\Tests\Support\StubServer;
use AiSuggest\Webhook\Receiver;
use AiSuggest\Webhook\Signature;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase
{
    private StubServer $stub;

    protected function setUp(): void
    {
        $this->stub = new StubServer;
    }

    protected function tearDown(): void
    {
        $this->stub->stop();
    }

    /**
     * @param  array<string, string>  $env
     */
    private function endpoint(array $env = []): SettingsEndpoint
    {
        return new SettingsEndpoint(new Config($env), fn (Config $config) => new CurlTransport([$this->stub->url], 5));
    }

    /**
     * @return array<string, mixed>
     */
    private static function anthropicModels(): array
    {
        return ['data' => [
            ['type' => 'model', 'id' => 'claude-opus-5-5', 'display_name' => 'Claude Opus 5.5', 'created_at' => '2026-09-01T00:00:00Z'],
            ['type' => 'model', 'id' => 'claude-sonnet-5-5', 'display_name' => 'Claude Sonnet 5.5', 'created_at' => '2026-09-01T00:00:00Z'],
        ], 'has_more' => false, 'first_id' => 'claude-opus-5-5', 'last_id' => 'claude-sonnet-5-5'];
    }

    public function test_administration_settings_become_configuration_and_env_wins(): void
    {
        $settings = ['provider' => 'anthropic', 'anthropic_api_key' => 'sk-a', 'openai_api_key' => 'sk-o', 'model' => 'claude-opus-5-5', 'cloud_ack' => true, 'max_requests_per_hour' => 10, 'max_input_chars' => null, 'exclude_departments' => ' Právní ', 'exclude_types' => ''];
        $this->assertSame(['AI_PROVIDER' => 'anthropic', 'AI_MODEL' => 'claude-opus-5-5', 'AI_API_KEY' => 'sk-a', 'AI_ALLOW_CLOUD' => '1', 'AI_CLOUD_ACK' => Config::CLOUD_ACK, 'AI_MAX_REQUESTS_PER_HOUR' => '10', 'AI_EXCLUDE_DEPARTMENTS' => 'Právní'], AdminSettings::toEnv($settings));
        $this->assertArrayNotHasKey('AI_ALLOW_REMOTE_HOST', AdminSettings::toEnv(['provider' => 'openai', 'openai_base_url' => 'https://api.openai.com', 'cloud_ack' => true]), 'Confirming the cloud no longer opens remote hosts.');
        $openai = AdminSettings::toEnv(['provider' => 'openai', 'openai_api_key' => 'sk-o', 'openai_base_url' => 'https://api.openai.com', 'allow_remote_host' => true]);
        $this->assertSame(['openai-compatible', 'sk-o', 'https://api.openai.com', '1'], [$openai['AI_PROVIDER'], $openai['AI_API_KEY'], $openai['AI_BASE_URL'], $openai['AI_ALLOW_REMOTE_HOST']]);
        $this->assertSame(['AI_PROVIDER' => 'ollama', 'AI_BASE_URL' => 'http://127.0.0.1:11434'], AdminSettings::toEnv(['provider' => 'ollama', 'ollama_base_url' => 'http://127.0.0.1:11434', 'cloud_ack' => false]));
        $this->assertSame([], AdminSettings::toEnv(['provider' => 'unknown']));

        $config = (new Config(['AI_MODEL' => 'from-env', 'AI_PROVIDER' => '']))->withDefaults(AdminSettings::toEnv($settings));
        $this->assertSame(['from-env', 'anthropic'], [$config->string('AI_MODEL'), $config->provider()]);
        $this->assertSame(['AI_MODEL'], (new Config(['AI_MODEL' => 'x', 'AI_PROVIDER' => '']))->setNames());
    }

    public function test_models_are_listed_per_provider_through_the_transport_only(): void
    {
        $catalog = new ModelCatalog(new CurlTransport([$this->stub->url], 5));
        $this->stub->respond([['status' => 200, 'body' => self::anthropicModels()]]);
        $this->assertSame([['value' => 'claude-opus-5-5', 'label' => 'Claude Opus 5.5 (claude-opus-5-5)'], ['value' => 'claude-sonnet-5-5', 'label' => 'Claude Sonnet 5.5 (claude-sonnet-5-5)']], $catalog->models(new Config(['AI_PROVIDER' => 'anthropic', 'AI_BASE_URL' => $this->stub->url, 'AI_API_KEY' => 'sk-k'])));
        $request = $this->stub->requests()[0];
        $this->assertSame(['GET', '/v1/models', 'sk-k'], [$request['method'], parse_url($request['path'], PHP_URL_PATH), $request['headers']['x-api-key']]);
        $this->assertStringContainsString('lifecycle', (string) parse_url($request['path'], PHP_URL_QUERY));

        $this->stub->respond([['status' => 200, 'body' => ['models' => [['name' => 'qwen2.5:7b'], ['name' => ''], 'x']]]]);
        $this->assertSame([['value' => 'qwen2.5:7b', 'label' => 'qwen2.5:7b']], $catalog->models(new Config(['AI_PROVIDER' => 'ollama', 'AI_BASE_URL' => $this->stub->url])));
        $this->assertSame('/api/tags', $this->stub->requests()[1]['path']);

        $this->stub->respond([['status' => 200, 'body' => ['data' => [['id' => 'gpt-x']]]]]);
        $this->assertSame([['value' => 'gpt-x', 'label' => 'gpt-x']], $catalog->models(new Config(['AI_PROVIDER' => 'openai-compatible', 'AI_BASE_URL' => $this->stub->url, 'AI_API_KEY' => 'sk-o'])));
        $this->assertSame(['/v1/models', 'Bearer sk-o'], [$this->stub->requests()[2]['path'], $this->stub->requests()[2]['headers']['authorization']]);

        $this->assertSame(ModelCatalog::FAKE_MODELS, array_column($catalog->models(new Config(['AI_PROVIDER' => 'fake'])), 'value'));
        foreach ([[['AI_PROVIDER' => 'anthropic', 'AI_BASE_URL' => $this->stub->url], 'missing_key'], [['AI_PROVIDER' => 'x'], 'unknown_provider'], [['AI_PROVIDER' => 'ollama', 'AI_BASE_URL' => 'http://elsewhere.example'], 'blocked_target']] as [$env, $code]) {
            try {
                $catalog->models(new Config($env));
                $this->fail($code);
            } catch (ProviderException $e) {
                $this->assertSame($code, $e->code_);
            }
        }
        $this->stub->respond([['status' => 401, 'body' => ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'x']]]]);
        try {
            $catalog->models(new Config(['AI_PROVIDER' => 'anthropic', 'AI_BASE_URL' => $this->stub->url, 'AI_API_KEY' => 'bad']));
            $this->fail('401');
        } catch (ProviderException $e) {
            $this->assertSame('http_401', $e->code_);
        }
    }

    public function test_options_and_connector_checks_answer_the_administration_without_secrets(): void
    {
        $this->stub->respond([['status' => 200, 'body' => self::anthropicModels()]]);
        $settings = ['provider' => 'anthropic', 'anthropic_api_key' => 'sk-tajny', 'model' => null];
        $options = $this->endpoint(['AI_BASE_URL' => $this->stub->url])->handle('/options', ['field' => 'model', 'settings' => $settings]);
        $this->assertSame(['claude-opus-5-5', 'claude-sonnet-5-5'], array_column($options['options'], 'value'));
        $this->assertSame(['options' => [], 'error' => 'Toto pole nemá volby od modulu.'], $this->endpoint()->handle('/options', ['field' => 'provider', 'settings' => $settings]));
        $this->assertSame('Nejdřív vyberte poskytovatele.', $this->endpoint(['AI_PROVIDER' => 'gemini'])->handle('/options', ['field' => 'model', 'settings' => []])['error']);

        $this->stub->respond([['status' => 200, 'body' => self::anthropicModels()]]);
        $this->assertSame(['status' => 'connected', 'checks' => [['status' => 'ok', 'message' => 'Připojeno, dostupných modelů: 2.']], 'overridden' => ['openai_base_url', 'ollama_base_url']], $this->endpoint(['AI_BASE_URL' => $this->stub->url])->handle('/check', ['group' => 'anthropic', 'settings' => $settings]));
        $this->assertSame(['status' => 'not_configured', 'checks' => [], 'overridden' => []], $this->endpoint()->handle('/check', ['group' => 'anthropic', 'settings' => []]));
        $this->stub->respond([['status' => 401, 'body' => ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'x']]]]);
        $failed = $this->endpoint(['AI_BASE_URL' => $this->stub->url])->handle('/check', ['group' => 'anthropic', 'settings' => $settings]);
        $this->assertSame(['error', 'Poskytovatel klíč odmítl — zkontrolujte API klíč.'], [$failed['status'], $failed['checks'][0]['message']]);
        $this->assertStringNotContainsString('sk-tajny', (string) json_encode($failed));
        $this->assertSame('error', $this->endpoint()->handle('/check', ['group' => 'gemini'])['status']);

        $this->stub->respond([['status' => 200, 'body' => ['models' => [['name' => 'qwen2.5:7b']]]]]);
        $ollama = $this->endpoint()->handle('/check', ['settings' => ['provider' => 'ollama', 'ollama_base_url' => $this->stub->url, 'model' => 'qwen2.5:7b']]);
        $this->assertSame('connected', $ollama['status'], (string) json_encode($ollama));
        $this->stub->respond([['status' => 200, 'body' => ['models' => [['name' => 'jiny']]]]]);
        $this->assertSame('error', $this->endpoint()->handle('/check', ['settings' => ['provider' => 'ollama', 'ollama_base_url' => $this->stub->url, 'model' => 'qwen2.5:7b']])['status']);
        $incomplete = $this->endpoint()->handle('/check', ['settings' => ['provider' => 'anthropic', 'anthropic_api_key' => 'k', 'model' => 'm']]);
        $this->assertSame('Cloud vyžaduje potvrzení „Rozumím, že text příchozích položek i dokladů jde poskytovateli mimo moji síť“.', $incomplete['checks'][0]['message']);
        $this->assertSame('Vyberte model.', $this->endpoint()->handle('/check', ['settings' => ['provider' => 'ollama']])['checks'][0]['message']);
        foreach (['http_404', 'http_429', 'http_503', 'blocked_target', 'timeout', 'connect_failed'] as $code) {
            $this->assertNotSame('', SettingsEndpoint::explain($code));
        }
    }

    public function test_the_questions_are_answered_in_the_language_of_the_administrator(): void
    {
        $en = fn (string $path, array $payload, array $env = []) => $this->endpoint($env)->handle($path, [...$payload, 'locale' => 'en']);
        $settings = ['provider' => 'anthropic', 'anthropic_api_key' => 'sk-tajny', 'model' => null];

        $this->assertSame(['options' => [], 'error' => 'This field has no options from the module.'], $en('/options', ['field' => 'provider', 'settings' => $settings]));
        $this->assertSame('Choose the provider first.', $en('/options', ['field' => 'model', 'settings' => []], ['AI_PROVIDER' => 'gemini'])['error']);
        $unknown = $en('/check', ['group' => 'gemini']);
        $this->assertSame(['error', 'Unknown connector.'], [$unknown['status'], $unknown['checks'][0]['message']]);

        $this->stub->respond([['status' => 200, 'body' => self::anthropicModels()]]);
        $this->assertSame([['status' => 'ok', 'message' => 'Connected, available models: 2.']], $en('/check', ['group' => 'anthropic', 'settings' => $settings], ['AI_BASE_URL' => $this->stub->url])['checks']);
        $this->stub->respond([['status' => 401, 'body' => ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'x']]]]);
        $this->assertSame('The provider refused the key — check the API key.', $en('/check', ['group' => 'anthropic', 'settings' => $settings], ['AI_BASE_URL' => $this->stub->url])['checks'][0]['message']);
        $this->stub->respond([['status' => 503, 'body' => ['error' => 'down']]]);
        $this->assertSame('The provider has an outage; try again in a moment.', $en('/options', ['field' => 'model', 'settings' => $settings], ['AI_BASE_URL' => $this->stub->url])['error']);

        $this->stub->respond([['status' => 200, 'body' => ['models' => [['name' => 'jiny']]]]]);
        $offered = $en('/check', ['settings' => ['provider' => 'ollama', 'ollama_base_url' => $this->stub->url, 'model' => 'qwen2.5:7b']]);
        $this->assertSame(['error', 'The provider does not offer the model qwen2.5:7b; choose another one (Load).'], [$offered['status'], $offered['checks'][1]['message'] ?? null]);
        $this->assertStringStartsWith('AI provider: ollama, model: qwen2.5:7b', $offered['checks'][0]['message']);
        $this->assertSame('The cloud requires the confirmation “I understand that Inbox and document text goes to a provider outside my network”.', $en('/check', ['settings' => ['provider' => 'anthropic', 'anthropic_api_key' => 'k', 'model' => 'm']])['checks'][0]['message']);
        $this->assertSame('Choose a model.', $en('/check', ['settings' => ['provider' => 'ollama']])['checks'][0]['message']);

        $fake = ['AI_PROVIDER' => 'fake', 'AI_ENV' => 'testing'];
        $english = $en('/check', ['settings' => ['model' => 'fake-model']], $fake);
        $this->assertSame(['connected', [
            ['status' => 'ok', 'message' => 'AI provider: fake, model: fake-model, address: ; data leave the local network: no (test provider)'],
            ['status' => 'ok', 'message' => 'The model fake-model is available.'],
            ['status' => 'ok', 'message' => 'Text for the model in the Inbox: at most 12,000 characters (default for fake).'],
        ]], [$english['status'], $english['checks']]);
        $this->assertSame([
            ['status' => 'ok', 'message' => 'Poskytovatel AI: fake, model: fake-model, adresa: ; data opouštějí místní síť: ne (testovací poskytovatel)'],
            ['status' => 'ok', 'message' => 'Model fake-model je dostupný.'],
            ['status' => 'ok', 'message' => 'Text pro model u Příchozích: nejvýše 12 000 znaků (výchozí pro fake).'],
        ], $this->endpoint($fake)->handle('/check', ['settings' => ['model' => 'fake-model']])['checks'], 'Without a language (an older core) the line about the provider is Czech too.');
        $this->assertSame('Model fake-model je dostupný.', $this->endpoint($fake)->handle('/check', ['settings' => ['model' => 'fake-model'], 'locale' => 'de'])['checks'][1]['message'], 'An unknown language gets Czech.');

        foreach (['missing_key', 'http_401', 'http_404', 'http_429', 'http_500', 'blocked_target', 'timeout', 'refusal', 'output_truncated', 'empty_output', 'invalid_response', 'connect_failed'] as $code) {
            $this->assertContains(SettingsEndpoint::explain($code, 'en'), Messages::TEXTS['en'], $code);
            $this->assertSame(SettingsEndpoint::explain($code), SettingsEndpoint::explain($code, 'cs'), $code.': Czech stays the default.');
        }
        foreach (['AI_CLOUD_ACK', 'AI_MODEL', 'AI_API_KEY', 'AI_ALLOW_REMOTE_HOST', 'AI_PROVIDER', 'other'] as $message) {
            $this->assertContains(SettingsEndpoint::configMessage($message, 'en'), Messages::TEXTS['en'], $message);
        }
        $this->assertSame(Messages::TEXTS['cs']['remote_host'], SettingsEndpoint::REMOTE_HOST);
    }

    public function test_an_empty_field_for_the_text_leaves_the_default_of_the_connector(): void
    {
        foreach ([null, '', '12000', 12000.0, -1, true] as $value) {
            $env = AdminSettings::toEnv(['provider' => 'anthropic', 'max_input_chars' => $value]);
            $this->assertArrayNotHasKey('AI_MAX_INPUT_CHARS', $env, var_export($value, true).': not a stored whole number, nothing is set.');
        }
        $this->assertArrayNotHasKey('AI_MAX_INPUT_CHARS', AdminSettings::toEnv(['provider' => 'anthropic']), 'An older core without the field.');
        $this->assertSame('0', AdminSettings::toEnv(['provider' => 'anthropic', 'max_input_chars' => 0])['AI_MAX_INPUT_CHARS']);

        foreach (['anthropic' => 100000, 'ollama' => 12000, 'openai' => 12000] as $provider => $default) {
            $base = new Config([]);
            foreach ([null, 0] as $stored) {
                $config = $base->withDefaults(AdminSettings::toEnv(['provider' => $provider, 'max_input_chars' => $stored]));
                $this->assertSame([$default, 'provider'], [$config->maxInputChars(), $config->maxInputCharsOrigin($base)], "$provider, stored ".var_export($stored, true));
            }
            $config = $base->withDefaults(AdminSettings::toEnv(['provider' => $provider, 'max_input_chars' => 30000]));
            $this->assertSame([30000, 'administration'], [$config->maxInputChars(), $config->maxInputCharsOrigin($base)], $provider);
            $config = $base->withDefaults(AdminSettings::toEnv(['provider' => $provider, 'max_input_chars' => 150000]));
            $this->assertSame(100000, $config->maxInputChars(), "$provider: an older stored value above the range is kept within it.");
        }
    }

    public function test_the_check_of_the_settings_says_how_much_text_the_model_gets_in_the_inbox_and_why(): void
    {
        $models = ['status' => 200, 'body' => self::anthropicModels()];
        $anthropic = ['provider' => 'anthropic', 'anthropic_api_key' => 'sk-a', 'model' => 'claude-sonnet-5-5', 'cloud_ack' => true];
        $check = function (array $settings, string $locale, array $env = []) use ($models): array {
            $this->stub->respond([$models]);

            return $this->endpoint(['AI_BASE_URL' => $this->stub->url, ...$env])->handle('/check', ['settings' => $settings, 'locale' => $locale]);
        };

        $cases = [
            'cs' => [
                [[], 'Text pro model u Příchozích: nejvýše 100 000 znaků (výchozí pro Anthropic).'],
                [['max_input_chars' => 0], 'Text pro model u Příchozích: nejvýše 100 000 znaků (výchozí pro Anthropic).'],
                [['max_input_chars' => 30000], 'Text pro model u Příchozích: nejvýše 30 000 znaků (z Administrace).'],
                [['max_input_chars' => 500], 'Text pro model u Příchozích: nejvýše 2 000 znaků (z Administrace).'],
                [['max_input_chars' => 30000], 'Text pro model u Příchozích: nejvýše 45 000 znaků (z .env modulu).', ['AI_MAX_INPUT_CHARS' => '45000']],
                [['max_input_chars' => 30000], 'Text pro model u Příchozích: nejvýše 100 000 znaků (výchozí pro Anthropic).', ['AI_MAX_INPUT_CHARS' => '0']],
            ],
            'en' => [
                [[], 'Text for the model in the Inbox: at most 100,000 characters (default for Anthropic).'],
                [['max_input_chars' => 30000], 'Text for the model in the Inbox: at most 30,000 characters (from Administration).'],
                [['max_input_chars' => 250000], 'Text for the model in the Inbox: at most 100,000 characters (from Administration).'],
                [[], 'Text for the model in the Inbox: at most 45,000 characters (from the module .env).', ['AI_MAX_INPUT_CHARS' => '45000']],
            ],
        ];
        foreach ($cases as $locale => $rows) {
            foreach ($rows as $row) {
                [$settings, $message] = $row;
                $answer = $check([...$anthropic, ...$settings], $locale, $row[2] ?? []);
                $this->assertSame('connected', $answer['status'], $message);
                $this->assertSame(['status' => 'ok', 'message' => $message], $answer['checks'][2] ?? null, $message);
                $this->assertCount(3, $answer['checks'], $message);
            }
        }

        $this->stub->respond([['status' => 200, 'body' => ['models' => [['name' => 'qwen2.5:7b']]]]]);
        $ollama = $this->endpoint()->handle('/check', ['settings' => ['provider' => 'ollama', 'ollama_base_url' => $this->stub->url, 'model' => 'qwen2.5:7b'], 'locale' => 'en']);
        $this->assertSame('Text for the model in the Inbox: at most 12,000 characters (default for Ollama).', $ollama['checks'][2]['message'] ?? null);
        $this->stub->respond([['status' => 200, 'body' => ['data' => [['id' => 'gpt-model']]]]]);
        $openai = $this->endpoint()->handle('/check', ['settings' => ['provider' => 'openai', 'openai_api_key' => 'sk-o', 'openai_base_url' => $this->stub->url, 'model' => 'gpt-model']]);
        $this->assertSame('Text pro model u Příchozích: nejvýše 12 000 znaků (výchozí pro OpenAI).', $openai['checks'][2]['message'] ?? null, (string) json_encode($openai));

        $this->stub->respond([['status' => 200, 'body' => ['models' => [['name' => 'jiny']]]]]);
        $offered = $this->endpoint()->handle('/check', ['settings' => ['provider' => 'ollama', 'ollama_base_url' => $this->stub->url, 'model' => 'qwen2.5:7b']]);
        $this->assertSame(['ok', 'error', 'ok'], array_column($offered['checks'], 'status'), 'The line is information: a model that is not offered still fails the check.');
        $this->assertSame('error', $offered['status']);
        $unreachable = $this->endpoint()->handle('/check', ['settings' => ['provider' => 'ollama', 'ollama_base_url' => 'http://127.0.0.1:9', 'model' => 'm'], 'locale' => 'en']);
        $this->assertSame(['ok', 'error', 'ok'], array_column($unreachable['checks'], 'status'), 'Also when the provider cannot be reached.');
        foreach ([['provider' => 'ollama'], ['provider' => 'anthropic', 'anthropic_api_key' => 'k', 'model' => 'm']] as $incomplete) {
            $this->assertSame(['error'], array_column($this->endpoint()->handle('/check', ['settings' => $incomplete])['checks'], 'status'), 'Without a working configuration there is no line about the text.');
        }
        $this->assertSame([' ', ','], [Messages::THOUSANDS['cs'], Messages::THOUSANDS['en']]);
        $this->assertSame(array_keys(Messages::TEXTS), array_keys(Messages::THOUSANDS));
        $this->assertSame(['2 000', '100 000', '2,000', '100,000', '999'], [Messages::number(2000, 'cs'), Messages::number(100000, 'de'), Messages::number(2000, 'en'), Messages::number(100000, 'en'), Messages::number(999, 'en')]);
    }

    public function test_the_receiver_answers_signed_settings_questions_only(): void
    {
        $now = 1_800_000_000;
        $receiver = new Receiver(new JobStore(':memory:'), 'whsec_x', fn (string $route, array $payload) => ['route' => $route, 'field' => $payload['field'] ?? null]);
        $body = (string) json_encode(['field' => 'model', 'settings' => []]);

        $answer = $receiver->handle('POST', '/options', ['x-contexico-signature' => Signature::sign('whsec_x', $now, $body)], $body, $now);
        $this->assertSame([200, '{"route":"\/options","field":"model"}'], [$answer['status'], $answer['body']]);
        $this->assertSame(401, $receiver->handle('POST', '/check', ['x-contexico-signature' => 'nope'], $body, $now)['status']);
        $this->assertSame(405, $receiver->handle('GET', '/check', [], '', $now)['status']);
        $this->assertSame(404, (new Receiver(new JobStore(':memory:'), 'whsec_x'))->handle('POST', '/options', ['x-contexico-signature' => Signature::sign('whsec_x', $now, $body)], $body, $now)['status'], 'Without a handler there is no settings route.');
    }

    public function test_overridden_fields_follow_the_real_source_of_each_value(): void
    {
        $this->assertSame([], AdminSettings::overridden(new Config([])));
        $this->assertSame([], AdminSettings::overridden(new Config(['AI_MODEL' => '', 'CONTEXICO_URL' => 'http://x'])), 'Empty and connection values lock nothing.');
        $this->assertSame(['model', 'anthropic_api_key', 'openai_api_key', 'max_input_chars'], AdminSettings::overridden(new Config(['AI_MODEL' => 'm', 'AI_API_KEY' => 'k', 'AI_MAX_INPUT_CHARS' => '5000'])));
        $this->assertSame(['cloud_ack', 'allow_remote_host'], AdminSettings::overridden(new Config(['AI_CLOUD_ACK' => Config::CLOUD_ACK, 'AI_ALLOW_REMOTE_HOST' => '1'])));
        $sources = array_keys(AdminSettings::SOURCES);
        $fields = array_column((array) json_decode((string) file_get_contents(dirname(__DIR__, 2).'/manifest.json'), true)['settings'], 'key');
        sort($sources);
        sort($fields);
        $this->assertSame($sources, $fields, 'Every field of manifest.json has its source.');
    }

    public function test_the_filter_assistant_switch_comes_from_the_administration_and_is_off_without_it(): void
    {
        $this->assertSame('1', AdminSettings::toEnv(['filter_assistant' => true])['AI_FILTER_ASSISTANT']);
        $this->assertSame('0', AdminSettings::toEnv(['filter_assistant' => false])['AI_FILTER_ASSISTANT']);
        foreach ([[], ['filter_assistant' => null], ['filter_assistant' => '1'], ['filter_assistant' => 1]] as $settings) {
            $this->assertArrayNotHasKey('AI_FILTER_ASSISTANT', AdminSettings::toEnv($settings), (string) json_encode($settings));
        }
        $this->assertSame(['AI_FILTER_ASSISTANT'], AdminSettings::SOURCES['filter_assistant']);
        $this->assertSame(['filter_assistant'], AdminSettings::overridden(new Config(['AI_FILTER_ASSISTANT' => '0'])), 'Locked in the administration by the module\'s .env.');
        $this->assertSame('1', (new Config(['AI_FILTER_ASSISTANT' => '1']))->withDefaults(AdminSettings::toEnv(['filter_assistant' => false]))->string('AI_FILTER_ASSISTANT'), 'The .env wins.');
        $this->assertSame('', (new Config([]))->withDefaults(AdminSettings::toEnv([]))->string('AI_FILTER_ASSISTANT'), 'Nothing set: the assistant reads its own default, 0.');
    }

    public function test_the_document_assistant_switch_comes_from_the_administration_and_is_off_without_it(): void
    {
        $this->assertSame('1', AdminSettings::toEnv(['document_assistant' => true])['AI_DOCUMENT_ASSISTANT']);
        $this->assertSame('0', AdminSettings::toEnv(['document_assistant' => false])['AI_DOCUMENT_ASSISTANT']);
        foreach ([[], ['document_assistant' => null], ['document_assistant' => '1'], ['document_assistant' => 1], ['filter_assistant' => true]] as $settings) {
            $this->assertArrayNotHasKey('AI_DOCUMENT_ASSISTANT', AdminSettings::toEnv($settings), (string) json_encode($settings));
        }
        $this->assertSame(['AI_DOCUMENT_ASSISTANT'], AdminSettings::SOURCES['document_assistant']);
        $this->assertSame(['document_assistant'], AdminSettings::overridden(new Config(['AI_DOCUMENT_ASSISTANT' => '0'])), 'Locked in the administration by the module\'s .env.');
        $this->assertSame('1', (new Config(['AI_DOCUMENT_ASSISTANT' => '1']))->withDefaults(AdminSettings::toEnv(['document_assistant' => false]))->string('AI_DOCUMENT_ASSISTANT'), 'The .env wins.');
        $this->assertFalse((new Config([]))->withDefaults(AdminSettings::toEnv([]))->bool('AI_DOCUMENT_ASSISTANT'), 'Nothing set: off.');
    }

    public function test_a_provider_address_outside_the_network_needs_the_explicit_permission(): void
    {
        $remote = fn (string $host) => $host === 'llm.example.org' ? ['93.184.216.34'] : ['127.0.0.1'];
        $endpoint = new SettingsEndpoint(new Config([]), fn (Config $config) => new CurlTransport([$this->stub->url], 5), $remote);
        foreach ([['ollama', 'ollama_base_url'], ['openai', 'openai_base_url']] as [$provider, $field]) {
            $settings = ['provider' => $provider, $field => 'http://llm.example.org:11434', 'openai_api_key' => 'sk-o'];
            $refused = $endpoint->handle('/check', ['group' => $provider, 'settings' => $settings]);
            $this->assertSame(['error', SettingsEndpoint::REMOTE_HOST], [$refused['status'], $refused['checks'][0]['message']], $provider);
            $this->assertSame(SettingsEndpoint::REMOTE_HOST, $endpoint->handle('/options', ['field' => 'model', 'settings' => $settings])['error'], $provider);
            $full = $endpoint->handle('/check', ['settings' => [...$settings, 'model' => 'm']]);
            $this->assertSame(SettingsEndpoint::REMOTE_HOST, $full['checks'][0]['message'], $provider.': the worker would refuse it too.');

            $allowed = (new ProviderFactory((new Config([]))->withDefaults(AdminSettings::toEnv([...$settings, 'model' => 'm', 'allow_remote_host' => true])), $remote))->remoteRefusal();
            $this->assertNull($allowed, $provider.' with the permission');
        }
        $this->assertSame([], $this->stub->requests(), 'Nothing was sent to the refused address.');
    }
}
