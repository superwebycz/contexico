<?php

namespace Reports\Report;

/**
 * What a report job computes. The fingerprint covers the report, its resolved parameters, the settings it depends on
 * and as_of (today in the module's zone): a result is reused only for the same fingerprint and for RESULT_TTL, so a
 * result from 23:55 is computed again after midnight. The slot is the same without as_of and with the parameters as
 * asked: its newest result is shown while a new one is computed.
 */
final class JobSpec
{
    public const RESULT_TTL = 900;

    /**
     * @param  array<string, mixed>  $given  parameters as asked (without defaults)
     * @param  array<string, mixed>  $params  resolved parameters
     * @param  array<string, mixed>  $settings
     */
    public function __construct(public readonly string $report, public readonly array $given, public readonly array $params, public readonly array $settings, public readonly string $asOf) {}

    public function fingerprint(): string
    {
        return self::hash(['report' => $this->report, 'params' => $this->params, 'settings' => $this->settings, 'as_of' => $this->asOf]);
    }

    public function slot(): string
    {
        return self::hash(['report' => $this->report, 'params' => $this->given, 'settings' => $this->settings]);
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private static function hash(array $value): string
    {
        ksort($value['params']);
        ksort($value['settings']);

        return hash('sha256', (string) json_encode($value));
    }
}
