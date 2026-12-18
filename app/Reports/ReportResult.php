<?php

namespace App\Reports;

/**
 * Checks the answer of a module about a report against the closed schema of the catalogue (milestone 20): known keys
 * only, whole ids, finite numbers, currencies of the catalogue (P-13), dates YYYY-MM-DD and the enumerations. Anything
 * else — also an HTML page or a text — is invalid_result and nothing of it is shown.
 *
 * @phpstan-type Answer array{state: string, error: string|null, computed_at: string|null, as_of: string|null, data: array<string, mixed>|null}
 */
final class ReportResult
{
    private const ENVELOPE = ['state', 'error', 'computed_at', 'as_of', 'data'];

    private const DATETIME = '/^(\d{4}-\d{2}-\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d{1,6})?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/';

    /**
     * @param  array<mixed>  $answer  the decoded JSON of the module
     * @param  list<string>  $currencies  codes of the currency catalogue
     * @return Answer|null null = invalid_result
     */
    public static function check(string $report, array $answer, array $currencies): ?array
    {
        if ((array_is_list($answer) && $answer !== []) || array_diff(array_keys($answer), self::ENVELOPE) !== []) {
            return null;
        }
        $state = $answer['state'] ?? null;
        $error = $answer['error'] ?? null;
        $computedAt = $answer['computed_at'] ?? null;
        $asOf = $answer['as_of'] ?? null;
        $data = $answer['data'] ?? null;
        if (! in_array($state, ReportCatalog::STATES, true)
            || ! self::scalar('datetime?', $computedAt, $currencies)
            || ! self::scalar('date?', $asOf, $currencies)
            || ($state === 'error') !== ($error !== null)
            || ($error !== null && ! in_array($error, ReportCatalog::ERRORS, true))
            || ($state === 'ready' && ($data === null || $computedAt === null || $asOf === null))
            || ($state === 'error' && $data !== null)
            || ($data !== null && ! self::matches(ReportCatalog::schema($report), $data, $currencies))) {
            return null;
        }

        return ['state' => (string) $state, 'error' => is_string($error) ? $error : null, 'computed_at' => is_string($computedAt) ? $computedAt : null, 'as_of' => is_string($asOf) ? $asOf : null, 'data' => is_array($data) ? self::keyed($data) : null];
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, mixed>
     */
    private static function keyed(array $data): array
    {
        $keyed = [];
        foreach ($data as $key => $value) {
            $keyed[(string) $key] = $value;
        }

        return $keyed;
    }

    /**
     * The reports a module offers ({reports: [{key, configured}]}); reports this core does not know are left out.
     *
     * @param  array<mixed>  $answer
     * @return list<array{key: string, configured: bool}>|null null = invalid_result
     */
    public static function offered(array $answer): ?array
    {
        $reports = $answer['reports'] ?? null;
        if (array_keys($answer) !== ['reports'] || ! is_array($reports) || ! array_is_list($reports) || count($reports) > 20) {
            return null;
        }
        $offered = [];
        foreach ($reports as $report) {
            if (! is_array($report) || array_keys($report) !== ['key', 'configured'] || ! is_string($report['key']) || ! is_bool($report['configured'])) {
                return null;
            }
            if (in_array($report['key'], ReportCatalog::KEYS, true) && ! in_array($report['key'], array_column($offered, 'key'), true)) {
                $offered[] = ['key' => $report['key'], 'configured' => $report['configured']];
            }
        }
        usort($offered, fn (array $a, array $b) => array_search($a['key'], ReportCatalog::KEYS, true) <=> array_search($b['key'], ReportCatalog::KEYS, true));

        return $offered;
    }

    /**
     * @param  array<string, mixed>|string  $schema
     * @param  list<string>  $currencies
     */
    public static function matches(array|string $schema, mixed $value, array $currencies): bool
    {
        if (is_string($schema)) {
            return self::scalar($schema, $value, $currencies);
        }
        if (array_key_exists('nullable', $schema)) {
            return $value === null || self::matches($schema['nullable'], $value, $currencies);
        }
        if (array_key_exists('enum', $schema)) {
            return in_array($value, (array) $schema['enum'], true);
        }
        if (array_key_exists('list', $schema)) {
            if (! is_array($value) || ! array_is_list($value) || count($value) > (int) $schema['max']) {
                return false;
            }
            foreach ($value as $item) {
                if (! self::matches($schema['list'], $item, $currencies)) {
                    return false;
                }
            }

            return true;
        }
        $keys = (array) $schema['object'];
        if (! is_array($value) || (array_is_list($value) && $value !== []) || array_diff(array_keys($value), array_keys($keys)) !== []) {
            return false;
        }
        foreach ($keys as $key => $item) {
            if (! array_key_exists($key, $value)) {
                if (($schema['partial'] ?? false) === true) {
                    continue;
                }

                return false;
            }
            if (! self::matches($item, $value[$key], $currencies)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $currencies
     */
    private static function scalar(string $type, mixed $value, array $currencies): bool
    {
        if (str_ends_with($type, '?')) {
            if ($value === null) {
                return true;
            }
            $type = substr($type, 0, -1);
        }

        return match ($type) {
            'id' => is_int($value) && $value >= 1,
            'count' => is_int($value) && $value >= 0,
            'seconds' => (is_int($value) || is_float($value)) && is_finite((float) $value),
            'decimal' => is_string($value) && preg_match(Decimal::PATTERN, $value) === 1,
            'currency' => is_string($value) && in_array($value, $currencies, true),
            'date' => TimeBuckets::validDate($value),
            'datetime' => is_string($value) && preg_match(self::DATETIME, $value, $m) === 1 && TimeBuckets::validDate($m[1]),
            'timezone' => TimeBuckets::validZone($value),
            'key' => is_string($value) && preg_match('/^[a-z][a-z0-9_]{0,63}$/', $value) === 1,
            default => false,
        };
    }
}
