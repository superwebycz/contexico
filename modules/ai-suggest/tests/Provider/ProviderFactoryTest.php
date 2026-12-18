<?php

namespace AiSuggest\Tests\Provider;

use AiSuggest\Config\Config;
use AiSuggest\Config\ConfigException;
use AiSuggest\Http\CurlTransport;
use AiSuggest\Provider\AnthropicProvider;
use AiSuggest\Provider\FakeProvider;
use AiSuggest\Provider\OllamaProvider;
use AiSuggest\Provider\OpenAiCompatibleProvider;
use AiSuggest\Provider\ProviderFactory;
use PHPUnit\Framework\TestCase;

final class ProviderFactoryTest extends TestCase
{
    /**
     * @param  array<string, string>  $env
     */
    private function create(array $env): object
    {
        $resolver = fn (string $host) => match ($host) {
            'gpu.lan' => ['192.168.1.20'],
            'ai.example.org' => ['93.184.216.34'],
            'localhost' => ['127.0.0.1'],
            default => [],
        };

        return (new ProviderFactory(new Config($env), $resolver))->create(new CurlTransport([], 1));
    }

    /**
     * @param  array<string, string>  $env
     */
    private function refusal(array $env): string
    {
        try {
            $this->create($env);
        } catch (ConfigException $e) {
            return $e->getMessage();
        }
        $this->fail('Expected the provider to refuse to start.');
    }

    public function test_local_providers_accept_only_local_addresses_unless_allowed(): void
    {
        $this->assertInstanceOf(OllamaProvider::class, $this->create(['AI_MODEL' => 'm']));
        $this->assertInstanceOf(OllamaProvider::class, $this->create(['AI_MODEL' => 'm', 'AI_BASE_URL' => 'http://gpu.lan:11434']));
        $this->assertInstanceOf(OpenAiCompatibleProvider::class, $this->create(['AI_PROVIDER' => 'openai-compatible', 'AI_MODEL' => 'm', 'AI_BASE_URL' => 'http://10.0.0.5:8080/v1']));
        $this->assertInstanceOf(OllamaProvider::class, $this->create(['AI_MODEL' => 'm', 'AI_BASE_URL' => 'http://localhost:11434']));

        foreach (['http://ai.example.org:11434', 'http://93.184.216.34', 'http://unknown.invalid'] as $url) {
            $this->assertStringContainsString('AI_ALLOW_REMOTE_HOST=1', $this->refusal(['AI_MODEL' => 'm', 'AI_BASE_URL' => $url]), $url);
        }
        $this->assertInstanceOf(OllamaProvider::class, $this->create(['AI_MODEL' => 'm', 'AI_BASE_URL' => 'http://ai.example.org:11434', 'AI_ALLOW_REMOTE_HOST' => '1']));
    }

    public function test_the_cloud_needs_explicit_permission_and_acknowledgement(): void
    {
        $base = ['AI_PROVIDER' => 'anthropic', 'AI_MODEL' => 'claude-model', 'AI_API_KEY' => 'sk-ant-secret'];

        $this->assertStringContainsString('AI_ALLOW_CLOUD=1', $this->refusal($base));
        $this->assertStringContainsString(Config::CLOUD_ACK, $this->refusal([...$base, 'AI_ALLOW_CLOUD' => '1']));
        $this->assertStringContainsString('AI_CLOUD_ACK', $this->refusal([...$base, 'AI_ALLOW_CLOUD' => '1', 'AI_CLOUD_ACK' => 'yes']));
        $this->assertStringContainsString('AI_API_KEY', $this->refusal([...$base, 'AI_API_KEY' => '', 'AI_ALLOW_CLOUD' => 'true', 'AI_CLOUD_ACK' => Config::CLOUD_ACK]));
        $this->assertInstanceOf(AnthropicProvider::class, $this->create([...$base, 'AI_ALLOW_CLOUD' => 'true', 'AI_CLOUD_ACK' => Config::CLOUD_ACK]));
        $this->assertStringNotContainsString('sk-ant-secret', $this->refusal($base), 'Secrets never appear in messages.');
    }

    public function test_fake_only_outside_production_and_other_mistakes(): void
    {
        $this->assertStringContainsString('AI_ENV=production', $this->refusal(['AI_PROVIDER' => 'fake']));
        $this->assertInstanceOf(FakeProvider::class, $this->create(['AI_PROVIDER' => 'fake', 'AI_ENV' => 'testing']));
        $this->assertStringContainsString('AI_MODEL', $this->refusal([]));
        $this->assertStringContainsString('Unknown AI_PROVIDER', $this->refusal(['AI_PROVIDER' => 'openai']));
        $this->assertStringContainsString('AI_BASE_URL', $this->refusal(['AI_PROVIDER' => 'openai-compatible', 'AI_MODEL' => 'm']));
    }

    public function test_the_start_message_says_whether_data_leave_the_network(): void
    {
        $describe = fn (array $env) => (new ProviderFactory(new Config($env), fn () => ['93.184.216.34']))->describe();

        $this->assertStringContainsString('data leave the local network: no', $describe(['AI_MODEL' => 'm']));
        $this->assertStringContainsString('YES — document text is sent to Anthropic', $describe(['AI_PROVIDER' => 'anthropic', 'AI_MODEL' => 'claude']));
        $this->assertStringContainsString('YES — to the remote host', $describe(['AI_BASE_URL' => 'http://ai.example.org', 'AI_ALLOW_REMOTE_HOST' => '1']));
        $this->assertStringContainsString('test provider', $describe(['AI_PROVIDER' => 'fake']));
        $this->assertStringNotContainsString('sk-', $describe(['AI_PROVIDER' => 'anthropic', 'AI_API_KEY' => 'sk-ant-secret']));
    }

    public function test_the_start_message_stays_english_and_the_settings_check_gets_a_czech_variant(): void
    {
        $describe = fn (array $env, string ...$locale) => (new ProviderFactory(new Config($env), fn () => ['93.184.216.34']))->describe(...$locale);
        $remote = ['AI_BASE_URL' => 'http://ai.example.org', 'AI_ALLOW_REMOTE_HOST' => '1'];

        $this->assertSame('AI provider: ollama, model: m, address: http://127.0.0.1:11434; data leave the local network: no — the model runs in your network', $describe(['AI_MODEL' => 'm']));
        $this->assertSame('AI provider: anthropic, model: x, address: https://api.anthropic.com; data leave the local network: YES — document text is sent to Anthropic', $describe(['AI_PROVIDER' => 'anthropic', 'AI_MODEL' => 'x']));
        $this->assertSame('AI provider: ollama, model: -, address: http://ai.example.org; data leave the local network: YES — to the remote host http://ai.example.org', $describe($remote));
        $this->assertSame('AI provider: fake, model: -, address: ; data leave the local network: no (test provider)', $describe(['AI_PROVIDER' => 'fake']));
        foreach ([['AI_MODEL' => 'm'], ['AI_PROVIDER' => 'anthropic'], $remote, ['AI_PROVIDER' => 'fake']] as $env) {
            $this->assertSame($describe($env), $describe($env, 'en'), 'The command line uses the English texts of the check.');
        }

        $this->assertSame('Poskytovatel AI: ollama, model: m, adresa: http://127.0.0.1:11434; data opouštějí místní síť: ne — model běží ve vaší síti', $describe(['AI_MODEL' => 'm'], 'cs'));
        $this->assertSame('Poskytovatel AI: anthropic, model: x, adresa: https://api.anthropic.com; data opouštějí místní síť: ANO — text dokumentů se posílá společnosti Anthropic', $describe(['AI_PROVIDER' => 'anthropic', 'AI_MODEL' => 'x'], 'cs'));
        $this->assertSame('Poskytovatel AI: ollama, model: -, adresa: http://ai.example.org; data opouštějí místní síť: ANO — na vzdálený server http://ai.example.org', $describe($remote, 'cs'));
        $this->assertSame('Poskytovatel AI: fake, model: -, adresa: ; data opouštějí místní síť: ne (testovací poskytovatel)', $describe(['AI_PROVIDER' => 'fake'], 'cs'));
    }

    public function test_where_the_text_goes_follows_the_distinction_of_the_start_message(): void
    {
        $resolver = fn (string $host) => match ($host) {
            'gpu.lan' => ['192.168.1.20'],
            'ai.example.org' => ['93.184.216.34'],
            default => [],
        };
        $leaves = fn (array $env) => (new ProviderFactory(new Config($env), $resolver))->leaves();
        $describe = fn (array $env) => (new ProviderFactory(new Config($env), $resolver))->describe();

        $cases = [
            'cloud' => [['AI_PROVIDER' => 'anthropic', 'AI_MODEL' => 'x'], 'YES — document text is sent to Anthropic'],
            'fake' => [['AI_PROVIDER' => 'fake'], 'no (test provider)'],
            'remote' => [['AI_BASE_URL' => 'http://ai.example.org', 'AI_ALLOW_REMOTE_HOST' => '1'], 'YES — to the remote host'],
            'remote openai' => [['AI_PROVIDER' => 'openai-compatible', 'AI_BASE_URL' => 'https://ai.example.org/v1', 'AI_ALLOW_REMOTE_HOST' => '1'], 'YES — to the remote host'],
            'local' => [['AI_MODEL' => 'm'], 'no — the model runs in your network'],
            'local network' => [['AI_PROVIDER' => 'openai-compatible', 'AI_BASE_URL' => 'http://gpu.lan:8080', 'AI_ALLOW_REMOTE_HOST' => '1'], 'no — the model runs in your network'],
            'local without the permission' => [['AI_BASE_URL' => 'http://ai.example.org'], 'no — the model runs in your network'],
        ];
        foreach ($cases as $case => [$env, $text]) {
            $this->assertSame(explode(' ', $case)[0], $leaves($env), $case);
            $this->assertStringContainsString($text, $describe($env), $case.': the same distinction as the start message.');
        }
    }

    public function test_config_parsing_and_limits(): void
    {
        $file = sys_get_temp_dir().'/ai-env-'.bin2hex(random_bytes(3));
        file_put_contents($file, "# comment\nAI_PROVIDER=\"anthropic\"\nAI_TIMEOUT=30\nAI_EXCLUDE_DEPARTMENTS= Personální , Právní,\ninvalid line\n");
        $config = Config::fromEnvironment($file);
        unlink($file);

        $this->assertSame(['anthropic', 30, ['Personální', 'Právní']], [$config->provider(), $config->timeout(), $config->list('AI_EXCLUDE_DEPARTMENTS')]);
        $this->assertSame(['hour' => 30, 'day' => 0, 'tokens' => 0], $config->limits(), 'The cloud has 30 requests an hour by default and no daily limit (milestone 23, decision of the user).');
        $this->assertSame(['hour' => 30, 'day' => 200, 'tokens' => 5000], (new Config(['AI_PROVIDER' => 'anthropic', 'AI_MAX_REQUESTS_PER_DAY' => '200', 'AI_MAX_TOKENS_PER_DAY' => '5000']))->limits(), 'The administrator may still set daily limits.');
        $this->assertSame(['hour' => 0, 'day' => 0, 'tokens' => 0], (new Config([]))->limits(), 'No limits for a local model by default.');
        $this->assertSame(5, (new Config(['AI_MAX_REQUESTS_PER_HOUR' => '5', 'AI_PROVIDER' => 'anthropic']))->limits()['hour']);
        $this->assertSame(120, (new Config(['AI_TIMEOUT' => 'x']))->timeout());
        $this->assertTrue((new Config([]))->isProduction());
        $this->assertStringEndsWith('/storage', (new Config([]))->dataDirectory());
        $this->assertSame('ollama', Config::fromEnvironment('/nonexistent')->provider());
    }

    public function test_the_text_for_the_model_has_a_default_by_provider_and_a_set_value_stays_within_the_range(): void
    {
        $chars = fn (array $env) => (new Config($env))->maxInputChars();
        $this->assertSame([2000, 100000, 12000, 100000], [Config::INPUT_CHARS_MIN, Config::INPUT_CHARS_MAX, Config::INPUT_CHARS_DEFAULT, Config::CLOUD_INPUT_CHARS]);

        foreach (['anthropic' => 100000, 'ollama' => 12000, 'openai-compatible' => 12000, 'fake' => 12000, '' => 12000] as $provider => $default) {
            foreach ([null, '', '0', '00', '-1', '-5000', '12 000', '12000.5', '1e4', 'abc'] as $value) {
                $env = ['AI_PROVIDER' => $provider, ...($value === null ? [] : ['AI_MAX_INPUT_CHARS' => $value])];
                $this->assertSame($default, $chars($env), "$provider: ".var_export($value, true).' is not a whole number above zero, the default of the provider applies.');
            }
            foreach (['1' => 2000, '1999' => 2000, '2000' => 2000, '2001' => 2001, '30000' => 30000, '99999' => 99999, '100000' => 100000, '100001' => 100000, '150000' => 100000, '99999999999999999999' => 100000] as $value => $expected) {
                $this->assertSame($expected, $chars(['AI_PROVIDER' => $provider, 'AI_MAX_INPUT_CHARS' => (string) $value]), "$provider: $value is kept within 2 000–100 000.");
            }
        }

        $file = sys_get_temp_dir().'/ai-env-'.bin2hex(random_bytes(3));
        file_put_contents($file, "AI_PROVIDER=anthropic\nAI_MAX_INPUT_CHARS=\"30000\"\n");
        $previous = getenv('AI_MAX_INPUT_CHARS');
        try {
            $fromFile = Config::fromEnvironment($file);
            $this->assertSame(30000, $fromFile->withDefaults(['AI_MAX_INPUT_CHARS' => '5000'])->maxInputChars(), 'The module .env wins over the administration.');
            $this->assertSame('env', $fromFile->withDefaults(['AI_MAX_INPUT_CHARS' => '5000'])->maxInputCharsOrigin($fromFile));
            putenv('AI_MAX_INPUT_CHARS=40000');
            $this->assertSame(40000, Config::fromEnvironment($file)->withDefaults(['AI_MAX_INPUT_CHARS' => '5000'])->maxInputChars(), 'The environment of the process wins over the module .env.');
        } finally {
            putenv($previous === false ? 'AI_MAX_INPUT_CHARS' : 'AI_MAX_INPUT_CHARS='.$previous);
            unlink($file);
        }

        $base = new Config(['AI_PROVIDER' => 'anthropic']);
        $this->assertSame([5000, 'administration'], [$base->withDefaults(['AI_MAX_INPUT_CHARS' => '5000'])->maxInputChars(), $base->withDefaults(['AI_MAX_INPUT_CHARS' => '5000'])->maxInputCharsOrigin($base)]);
        $this->assertSame([100000, 'provider'], [$base->withDefaults([])->maxInputChars(), $base->withDefaults([])->maxInputCharsOrigin($base)], 'An empty field in the administration: the default of the provider.');
        $this->assertSame([100000, 'provider'], [$base->withDefaults(['AI_MAX_INPUT_CHARS' => '0'])->maxInputChars(), $base->withDefaults(['AI_MAX_INPUT_CHARS' => '0'])->maxInputCharsOrigin($base)], 'A stored 0 is the default of the provider, not an origin of its own.');
        $zero = new Config(['AI_PROVIDER' => 'ollama', 'AI_MAX_INPUT_CHARS' => '0']);
        $this->assertSame([12000, 'provider'], [$zero->withDefaults(['AI_MAX_INPUT_CHARS' => '30000'])->maxInputChars(), $zero->withDefaults(['AI_MAX_INPUT_CHARS' => '30000'])->maxInputCharsOrigin($zero)], '0 in the module .env still locks the field and means the default of the provider.');
        $this->assertSame([2000, 'env'], [(new Config(['AI_MAX_INPUT_CHARS' => '500']))->maxInputChars(), (new Config(['AI_MAX_INPUT_CHARS' => '500']))->maxInputCharsOrigin(new Config(['AI_MAX_INPUT_CHARS' => '500']))]);
        $this->assertSame(['hour' => 30, 'day' => 0, 'tokens' => 0], $base->limits(), 'The limits and the text share one idea of the cloud.');
        $this->assertSame(['hour' => 0, 'day' => 0, 'tokens' => 0], (new Config(['AI_PROVIDER' => 'openai-compatible']))->limits());
    }
}
