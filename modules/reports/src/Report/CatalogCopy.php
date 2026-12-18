<?php

namespace Reports\Report;

/**
 * The module's copy of the active document types (GET /catalog/document-types): id, code, name and the key, name and
 * data type of each field of the current version. Only for the choices and checks of the settings and to find the id
 * of the invoice type; never any document.
 *
 * @phpstan-type Field array{key: string, name: string, data_type: string}
 * @phpstan-type Type array{id: int, code: string, name: string, fields: list<Field>}
 */
final class CatalogCopy
{
    /**
     * @param  array<mixed>  $types  the data of the API answer
     * @return list<Type>
     */
    public static function fromApi(array $types): array
    {
        $copy = [];
        foreach ($types as $type) {
            if (! is_array($type) || ! is_int($type['id'] ?? null) || ! is_string($type['code'] ?? null) || ! is_string($type['name'] ?? null)) {
                continue;
            }
            $fields = [];
            foreach (is_array($type['fields'] ?? null) ? $type['fields'] : [] as $field) {
                if (is_array($field) && is_string($field['key'] ?? null) && is_string($field['data_type'] ?? null)) {
                    $fields[] = ['key' => $field['key'], 'name' => is_string($field['name'] ?? null) ? $field['name'] : $field['key'], 'data_type' => $field['data_type']];
                }
            }
            $copy[] = ['id' => $type['id'], 'code' => $type['code'], 'name' => $type['name'], 'fields' => $fields];
        }

        return $copy;
    }

    /**
     * @param  list<array<string, mixed>>  $types
     * @return Type|null
     */
    public static function type(array $types, ?string $code): ?array
    {
        foreach (self::fromApi($types) as $type) {
            if ($type['code'] === $code) {
                return $type;
            }
        }

        return null;
    }

    /**
     * The fields of a type with one of the data types.
     *
     * @param  Type  $type
     * @param  list<string>  $dataTypes
     * @return list<Field>
     */
    public static function fields(array $type, array $dataTypes): array
    {
        return array_values(array_filter($type['fields'], fn (array $field) => in_array($field['data_type'], $dataTypes, true)));
    }
}
