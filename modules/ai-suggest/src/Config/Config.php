<?php

namespace AiSuggest\Config;

/**
 * Configuration from environment variables (.env of the module); the core never stores these secrets.
 * Model names are never defaults: AI_MODEL must be set (recommendations are in docs/administrace.md).
 */
final class Config
{
    public const CLOUD_ACK = 'I-understand-document-text-is-sent-to-the-provider';

    public const PROVIDERS = ['ollama', 'openai-compatible', 'anthropic', 'fake'];

    /**
     * Conservative defaults for the cloud provider (0 = no limit, the default for local models), and the characters of
     * text the model gets (AI_MAX_INPUT_CHARS): CLOUD_INPUT_CHARS for the cloud provider, INPUT_CHARS_DEFAULT for the
     * others; a whole number above 0 is kept within INPUT_CHARS_MIN and INPUT_CHARS_MAX (the range of the core),
     * anything else gives the default.
     */
    public const CLOUD_LIMITS = ['AI_MAX_REQUESTS_PER_HOUR' => 30];

    public const CLOUD_INPUT_CHARS = 100000;

    public const INPUT_CHARS_MIN = 2000;

    public const INPUT_CHARS_MAX = 100000;

    public const INPUT_CHARS_DEFAULT = 12000;

    /**
     * @param  array<string, string>  $env
     */
    public function __construct(private readonly array $env) {}

    public static function fromEnvironment(string $envFile): self
    {
        $values = [];
        if (is_file($envFile)) {
            foreach ((array) file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=\s*(.*?)\s*$/', (string) $line, $match) === 1) {
                    $values[$match[1]] = trim($match[2], "\"'");
                }
            }
        }
        foreach (getenv() as $name => $value) {
            if (str_starts_with($name, 'AI_') || str_starts_with($name, 'CONTEXICO_')) {
                $values[$name] = $value;
            }
        }

        return new self($values);
    }

    /**
     * The same configuration completed by values from the administration: a name that is set (non-empty) here
     * keeps its value, any other is taken from $fromAdministration.
     *
     * @param  array<string, string>  $fromAdministration
     */
    public function withDefaults(array $fromAdministration): self
    {
        $env = $this->env;
        foreach ($fromAdministration as $name => $value) {
            if (($env[$name] ?? '') === '') {
                $env[$name] = $value;
            }
        }

        return new self($env);
    }

    /**
     * Names set (non-empty) in .env or the environment — shown by "status" so that it is clear which values
     * the administration cannot change.
     *
     * @return list<string>
     */
    public function setNames(): array
    {
        return array_keys(array_filter($this->env, fn (string $value) => $value !== ''));
    }

    public function string(string $name, string $default = ''): string
    {
        $value = $this->env[$name] ?? '';

        return $value === '' ? $default : $value;
    }

    public function int(string $name, int $default): int
    {
        $value = $this->env[$name] ?? '';

        return preg_match('/^\d+$/', $value) === 1 ? (int) $value : $default;
    }

    public function ratio(string $name, float $default): float
    {
        $value = $this->env[$name] ?? '';

        return is_numeric($value) && (float) $value >= 0 && (float) $value <= 1 ? (float) $value : $default;
    }

    public function bool(string $name): bool
    {
        return in_array(strtolower($this->env[$name] ?? ''), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @return list<string>
     */
    public function list(string $name): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->env[$name] ?? '')), fn (string $item) => $item !== ''));
    }

    public function provider(): string
    {
        return $this->string('AI_PROVIDER', 'ollama');
    }

    public function isProduction(): bool
    {
        return $this->string('AI_ENV', 'production') === 'production';
    }

    public function baseUrl(): string
    {
        return rtrim($this->string('AI_BASE_URL', match ($this->provider()) {
            'ollama' => 'http://127.0.0.1:11434',
            'anthropic' => 'https://api.anthropic.com',
            default => '',
        }), '/');
    }

    public function timeout(): int
    {
        return max(1, $this->int('AI_TIMEOUT', 120));
    }

    /**
     * Requests per hour, per day and tokens per day (0 = unlimited); cloud defaults are not zero.
     *
     * @return array{hour: int, day: int, tokens: int}
     */
    public function limits(): array
    {
        $cloud = $this->cloud();
        $limit = fn (string $name) => $this->int($name, $cloud ? (self::CLOUD_LIMITS[$name] ?? 0) : 0);

        return ['hour' => $limit('AI_MAX_REQUESTS_PER_HOUR'), 'day' => $limit('AI_MAX_REQUESTS_PER_DAY'), 'tokens' => $limit('AI_MAX_TOKENS_PER_DAY')];
    }

    public function maxInputChars(): int
    {
        $chars = $this->int('AI_MAX_INPUT_CHARS', 0);
        if ($chars <= 0) {
            return $this->cloud() ? self::CLOUD_INPUT_CHARS : self::INPUT_CHARS_DEFAULT;
        }

        return max(self::INPUT_CHARS_MIN, min(self::INPUT_CHARS_MAX, $chars));
    }

    public function maxInputCharsOrigin(self $base): string
    {
        return match (true) {
            $this->int('AI_MAX_INPUT_CHARS', 0) <= 0 => 'provider',
            $base->string('AI_MAX_INPUT_CHARS') !== '' => 'env',
            default => 'administration',
        };
    }

    private function cloud(): bool
    {
        return $this->provider() === 'anthropic';
    }

    public function dataDirectory(): string
    {
        return rtrim($this->string('AI_DATA_DIR', dirname(__DIR__, 2).'/storage'), '/');
    }
}
