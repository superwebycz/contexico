<?php

namespace Reports\Config;

/**
 * Configuration from environment variables (.env of the module): the address of Contexico, the module's token and
 * webhook secret (shown once at activation) and where the module keeps its SQLite file. Everything the administrator
 * sets (invoice type, fields, time zone, days ahead, switches) comes with each question of Contexico.
 */
final class Config
{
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
            if (str_starts_with($name, 'REPORTS_') || str_starts_with($name, 'CONTEXICO_')) {
                $values[$name] = $value;
            }
        }

        return new self($values);
    }

    public function string(string $name, string $default = ''): string
    {
        $value = $this->env[$name] ?? '';

        return $value === '' ? $default : $value;
    }

    public function dataDirectory(): string
    {
        return rtrim($this->string('REPORTS_DATA_DIR', dirname(__DIR__, 2).'/storage'), '/');
    }
}
