<?php

namespace Reports\Tests\Support;

/**
 * The verification set of the core (tests/Fixtures/reports, milestone 20): expected.json with the answers of the
 * summary statistics and the results R1–R3 the core expects from a module. Keys of the set (F01, T1, U1, D1 …) become
 * ids here; the catalogue of the set's two types is built from fixtures.json.
 */
final class Fixtures
{
    public const NOW = 1794218400;

    public const INVOICE_CODE = 'fa_sada_reportu';

    /**
     * @return array<string, mixed>
     */
    public static function expected(): array
    {
        return (array) self::ids(self::read('expected.json'));
    }

    /**
     * The answer of GET /catalog/document-types for the set (fields of the current version).
     *
     * @return array<string, mixed>
     */
    public static function catalog(): array
    {
        $types = [];
        foreach ((array) (self::read('fixtures.json')['document_types'] ?? []) as $type) {
            $type = (array) $type;
            $fields = array_map(fn ($field) => [...(array) $field, 'required' => false, 'options' => null], (array) ($type['versions'][(string) $type['version']] ?? []));
            $types[] = ['id' => self::id((string) $type['key']), 'name' => $type['name'], 'code' => $type['code'], 'version' => $type['version'], 'fields' => $fields, 'linking' => []];
        }

        return ['data' => $types];
    }

    /**
     * The settings of the set as Contexico sends them with a question.
     *
     * @return array<string, mixed>
     */
    public static function settings(): array
    {
        return ['reports_enabled' => true, 'invoice_type' => self::INVOICE_CODE, 'due_date_field' => 'due_date', 'amount_field' => 'amount_due', 'timezone' => 'Europe/Prague', 'days_ahead' => 7, 'approvals_report' => true];
    }

    public static function id(string $key): int
    {
        $bases = ['T' => 0, 'D' => 10, 'U' => 20, 'F' => 100, 'S' => 200];

        return $bases[$key[0]] + (int) substr($key, 1);
    }

    private static function ids(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::ids(...), $value);
        }

        return is_string($value) && preg_match('/^([FS]\d{2}|[TUD]\d)$/', $value) === 1 ? self::id($value) : $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function read(string $file): array
    {
        $path = dirname(__DIR__, 4).'/tests/Fixtures/reports/'.$file;
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }
}
