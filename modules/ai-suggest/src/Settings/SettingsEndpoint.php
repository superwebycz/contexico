<?php

namespace AiSuggest\Settings;

use AiSuggest\Config\Config;
use AiSuggest\Config\ConfigException;
use AiSuggest\Http\CurlTransport;
use AiSuggest\Provider\ModelCatalog;
use AiSuggest\Provider\ProviderException;
use AiSuggest\Provider\ProviderFactory;

/**
 * POST /options and POST /check of "serve" (signed by Contexico like webhooks; milestone 12): the models a
 * connector offers, and whether a connector or the whole setup works. Uses the settings sent with the
 * question (possibly not saved yet) completed by the module's .env; nothing is stored. No tokens are spent:
 * a key is checked by listing the models. Messages are short plain text without secrets.
 */
final class SettingsEndpoint
{
    public const CONNECTORS = ['anthropic', 'openai', 'ollama'];

    public const REMOTE_HOST = Messages::TEXTS[Messages::DEFAULT]['remote_host'];

    public const PROVIDER_NAMES = ['anthropic' => 'Anthropic', 'openai-compatible' => 'OpenAI', 'ollama' => 'Ollama'];

    /**
     * @param  \Closure(Config): CurlTransport|null  $transport  tests replace the transport
     * @param  (callable(string): list<string>)|null  $resolver  host name => addresses (tests replace DNS)
     */
    public function __construct(private readonly Config $config, private readonly ?\Closure $transport = null, private $resolver = null) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handle(string $path, array $payload): array
    {
        $settings = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];
        $locale = Messages::locale($payload['locale'] ?? null);

        return $path === '/options'
            ? $this->options(is_string($payload['field'] ?? null) ? $payload['field'] : '', $settings, $locale)
            : [...$this->check(is_string($payload['group'] ?? null) ? $payload['group'] : null, $settings, $locale), 'overridden' => AdminSettings::overridden($this->config)];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function options(string $field, array $settings, string $locale): array
    {
        if ($field !== 'model') {
            return ['options' => [], 'error' => Messages::text('no_module_options', $locale)];
        }
        $config = $this->config->withDefaults(AdminSettings::toEnv($settings));
        if (! in_array($config->provider(), Config::PROVIDERS, true)) {
            return ['options' => [], 'error' => Messages::text('choose_provider_first', $locale)];
        }
        if ((new ProviderFactory($config, $this->resolver))->remoteRefusal() !== null) {
            return ['options' => [], 'error' => Messages::text('remote_host', $locale)];
        }
        try {
            return ['options' => (new ModelCatalog($this->transport($config)))->models($config)];
        } catch (ProviderException $e) {
            return ['options' => [], 'error' => self::explain($e->code_, $locale)];
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{status: string, checks: list<array{status: string, message: string}>}
     */
    private function check(?string $group, array $settings, string $locale): array
    {
        if ($group !== null) {
            if (! in_array($group, self::CONNECTORS, true)) {
                return ['status' => 'error', 'checks' => [['status' => 'error', 'message' => Messages::text('unknown_connector', $locale)]]];
            }
            $config = $this->config->withDefaults(AdminSettings::toEnv([...$settings, 'provider' => $group]));
            $missing = match ($group) {
                'anthropic' => $config->string('AI_API_KEY') === '',
                'openai' => $config->string('AI_API_KEY') === '' || $config->string('AI_BASE_URL') === '',
                default => $config->string('AI_BASE_URL') === '',
            };
            if ($missing && $this->config->provider() !== 'fake') {
                return ['status' => 'not_configured', 'checks' => []];
            }
            if ((new ProviderFactory($config, $this->resolver))->remoteRefusal() !== null) {
                return ['status' => 'error', 'checks' => [['status' => 'error', 'message' => Messages::text('remote_host', $locale)]]];
            }
            try {
                $count = count((new ModelCatalog($this->transport($config)))->models($config));

                return ['status' => 'connected', 'checks' => [['status' => 'ok', 'message' => Messages::text('connected', $locale, ['count' => $count])]]];
            } catch (ProviderException $e) {
                return ['status' => 'error', 'checks' => [['status' => 'error', 'message' => self::explain($e->code_, $locale)]]];
            }
        }

        $config = $this->config->withDefaults(AdminSettings::toEnv($settings));
        $checks = [];
        try {
            (new ProviderFactory($config))->create($this->transport($config));
            $checks[] = ['status' => 'ok', 'message' => (new ProviderFactory($config))->describe($locale)];
            $models = array_column((new ModelCatalog($this->transport($config)))->models($config), 'value');
            $model = $config->string('AI_MODEL');
            $checks[] = $config->provider() === 'fake' || in_array($model, $models, true)
                ? ['status' => 'ok', 'message' => Messages::text('model_available', $locale, ['model' => $model])]
                : ['status' => 'error', 'message' => Messages::text('model_not_offered', $locale, ['model' => $model])];
        } catch (ConfigException $e) {
            $checks[] = ['status' => 'error', 'message' => self::configMessage($e->getMessage(), $locale)];
        } catch (ProviderException $e) {
            $checks[] = ['status' => 'error', 'message' => self::explain($e->code_, $locale)];
        }
        if ($checks[0]['status'] === 'ok') {
            $checks[] = ['status' => 'ok', 'message' => $this->inputLimit($config, $locale)];
        }
        $failed = array_filter($checks, fn (array $check) => $check['status'] === 'error') !== [];

        return ['status' => $failed ? 'error' : 'connected', 'checks' => $checks];
    }

    private function inputLimit(Config $config, string $locale): string
    {
        $origin = match ($config->maxInputCharsOrigin($this->config)) {
            'env' => Messages::text('input_limit_env', $locale),
            'administration' => Messages::text('input_limit_administration', $locale),
            default => Messages::text('input_limit_provider', $locale, ['provider' => self::PROVIDER_NAMES[$config->provider()] ?? $config->provider()]),
        };

        return Messages::text('input_limit', $locale, ['chars' => Messages::number($config->maxInputChars(), $locale), 'origin' => $origin]);
    }

    private function transport(Config $config): CurlTransport
    {
        return $this->transport !== null ? ($this->transport)($config) : new CurlTransport([$config->baseUrl()], min(15, $config->timeout()));
    }

    public static function explain(string $code, string $locale = Messages::DEFAULT): string
    {
        return Messages::text(match (true) {
            $code === 'missing_key' => 'missing_key',
            $code === 'http_401', $code === 'http_403' => 'key_refused',
            $code === 'http_404' => 'not_found',
            $code === 'http_429' => 'rate_limited',
            str_starts_with($code, 'http_5') => 'outage',
            $code === 'blocked_target' => 'blocked_target',
            $code === 'timeout' => 'timeout',
            $code === 'refusal' => 'refusal',
            $code === 'output_truncated' => 'output_truncated',
            $code === 'empty_output', $code === 'invalid_json' => 'invalid_output',
            $code === 'invalid_response' => 'invalid_response',
            default => 'unreachable',
        }, $locale);
    }

    public static function configMessage(string $message, string $locale = Messages::DEFAULT): string
    {
        return Messages::text(match (true) {
            str_contains($message, 'AI_CLOUD_ACK') => 'cloud_ack',
            str_contains($message, 'AI_MODEL') => 'choose_model',
            str_contains($message, 'AI_API_KEY') => 'missing_key',
            str_contains($message, 'AI_ALLOW_REMOTE_HOST') => 'remote_host',
            str_contains($message, 'AI_PROVIDER') => 'choose_provider',
            default => 'incomplete',
        }, $locale);
    }
}
