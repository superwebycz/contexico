<?php

namespace AiSuggest\Settings;

use AiSuggest\Config\Config;

/**
 * The settings the administrator enters in Contexico (Administration → Modules → Settings, fields declared in
 * manifest.json) translated to the module's configuration names. A value set in the module's .env or the
 * environment wins (for server administrators); everything else comes from the administration.
 */
final class AdminSettings
{
    public const PROVIDERS = ['anthropic' => 'anthropic', 'openai' => 'openai-compatible', 'ollama' => 'ollama'];

    private const NUMBERS = ['max_requests_per_hour' => 'AI_MAX_REQUESTS_PER_HOUR', 'max_requests_per_day' => 'AI_MAX_REQUESTS_PER_DAY', 'max_tokens_per_day' => 'AI_MAX_TOKENS_PER_DAY', 'max_input_chars' => 'AI_MAX_INPUT_CHARS'];

    /**
     * Which configuration names each administration field feeds (milestone 13: a field is "overridden" when
     * one of its names is set in the module's .env or environment).
     */
    public const SOURCES = [
        'provider' => ['AI_PROVIDER'], 'model' => ['AI_MODEL'],
        'anthropic_api_key' => ['AI_API_KEY'], 'openai_api_key' => ['AI_API_KEY'],
        'openai_base_url' => ['AI_BASE_URL'], 'ollama_base_url' => ['AI_BASE_URL'],
        'cloud_ack' => ['AI_ALLOW_CLOUD', 'AI_CLOUD_ACK'], 'allow_remote_host' => ['AI_ALLOW_REMOTE_HOST'],
        'max_requests_per_hour' => ['AI_MAX_REQUESTS_PER_HOUR'], 'max_requests_per_day' => ['AI_MAX_REQUESTS_PER_DAY'], 'max_tokens_per_day' => ['AI_MAX_TOKENS_PER_DAY'],
        'max_input_chars' => ['AI_MAX_INPUT_CHARS'], 'exclude_departments' => ['AI_EXCLUDE_DEPARTMENTS'], 'exclude_types' => ['AI_EXCLUDE_TYPES'],
        'relation_hints' => ['AI_RELATION_HINTS'], 'linking_words' => ['AI_LINKING_WORDS'], 'filter_assistant' => ['AI_FILTER_ASSISTANT'],
        'document_assistant' => ['AI_DOCUMENT_ASSISTANT'],
    ];

    /**
     * Administration fields whose value is decided by the module's own .env / environment.
     *
     * @return list<string>
     */
    public static function overridden(Config $base): array
    {
        $set = $base->setNames();

        return array_keys(array_filter(self::SOURCES, fn (array $names) => array_intersect($names, $set) !== []));
    }

    /**
     * @param  array<string, mixed>  $settings  values from GET /api/ext/v1/settings
     * @return array<string, string>
     */
    public static function toEnv(array $settings): array
    {
        $text = fn (string $key) => is_string($settings[$key] ?? null) ? trim($settings[$key]) : '';
        $chosen = $text('provider');
        $provider = self::PROVIDERS[$chosen] ?? '';
        $env = ['AI_PROVIDER' => $provider, 'AI_MODEL' => $text('model')];

        if ($chosen === 'anthropic') {
            $env['AI_API_KEY'] = $text('anthropic_api_key');
        } elseif ($chosen === 'openai') {
            $env['AI_API_KEY'] = $text('openai_api_key');
            $env['AI_BASE_URL'] = $text('openai_base_url');
        } elseif ($chosen === 'ollama') {
            $env['AI_BASE_URL'] = $text('ollama_base_url');
        }
        if (($settings['cloud_ack'] ?? false) === true) {
            $env['AI_ALLOW_CLOUD'] = '1';
            $env['AI_CLOUD_ACK'] = Config::CLOUD_ACK;
        }
        if (($settings['allow_remote_host'] ?? false) === true) {
            $env['AI_ALLOW_REMOTE_HOST'] = '1';
        }
        if (($settings['relation_hints'] ?? false) === true) {
            $env['AI_RELATION_HINTS'] = '1';
        }
        if (is_bool($settings['linking_words'] ?? null)) {
            $env['AI_LINKING_WORDS'] = $settings['linking_words'] ? '1' : '0';
        }
        if (is_bool($settings['filter_assistant'] ?? null)) {
            $env['AI_FILTER_ASSISTANT'] = $settings['filter_assistant'] ? '1' : '0';
        }
        if (is_bool($settings['document_assistant'] ?? null)) {
            $env['AI_DOCUMENT_ASSISTANT'] = $settings['document_assistant'] ? '1' : '0';
        }
        foreach (self::NUMBERS as $key => $name) {
            if (is_int($settings[$key] ?? null) && $settings[$key] >= 0) {
                $env[$name] = (string) $settings[$key];
            }
        }
        $env['AI_EXCLUDE_DEPARTMENTS'] = $text('exclude_departments');
        $env['AI_EXCLUDE_TYPES'] = $text('exclude_types');

        return array_filter($env, fn (string $value) => $value !== '');
    }
}
