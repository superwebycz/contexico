<?php

namespace AiSuggest\Catalog;

use AiSuggest\Text\Folding;

/**
 * The part of the Contexico catalogue the model may choose from (GET /catalog/document-types and
 * /catalog/departments): codes, names and fields of active document types, names of active departments, and the
 * codes of the types whose numbers a type cites (linking, Contexico 0.18; empty from an older core).
 *
 * @phpstan-type Field array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}
 * @phpstan-type DocumentType array{id: int, code: string, name: string, fields: list<Field>, linking: list<string>}
 * @phpstan-type Department array{id: int, name: string}
 */
final class Catalog
{
    /**
     * @param  list<DocumentType>  $types
     * @param  list<Department>  $departments
     */
    public function __construct(public readonly array $types, public readonly array $departments) {}

    /**
     * Builds the catalogue from the two API responses, ignoring anything malformed.
     *
     * @param  array<mixed>  $typesResponse
     * @param  array<mixed>  $departmentsResponse
     */
    public static function fromApi(array $typesResponse, array $departmentsResponse): self
    {
        $types = [];
        foreach ((array) ($typesResponse['data'] ?? []) as $type) {
            if (! is_array($type) || ! is_int($type['id'] ?? null) || ! is_string($type['code'] ?? null) || ! is_string($type['name'] ?? null)) {
                continue;
            }
            $fields = [];
            foreach ((array) ($type['fields'] ?? []) as $field) {
                if (is_array($field) && is_string($field['key'] ?? null) && is_string($field['data_type'] ?? null)) {
                    $options = is_array($field['options'] ?? null) ? array_values(array_filter($field['options'], 'is_string')) : null;
                    $fields[] = ['key' => $field['key'], 'name' => (string) ($field['name'] ?? $field['key']), 'data_type' => $field['data_type'], 'required' => (bool) ($field['required'] ?? false), 'options' => $options];
                }
            }
            $linking = is_array($type['linking'] ?? null) ? array_values(array_unique(array_filter($type['linking'], 'is_string'))) : [];
            $types[] = ['id' => $type['id'], 'code' => $type['code'], 'name' => $type['name'], 'fields' => $fields, 'linking' => $linking];
        }

        $departments = [];
        foreach ((array) ($departmentsResponse['data'] ?? []) as $department) {
            if (is_array($department) && is_int($department['id'] ?? null) && is_string($department['name'] ?? null)) {
                $departments[] = ['id' => $department['id'], 'name' => $department['name']];
            }
        }

        return new self($types, $departments);
    }

    /**
     * @return DocumentType|null
     */
    public function type(string $code): ?array
    {
        foreach ($this->types as $type) {
            if ($type['code'] === $code) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Whether any type cites numbers of other documents (Contexico 0.18 with Propojení settings).
     */
    public function hasLinking(): bool
    {
        foreach ($this->types as $type) {
            if ($type['linking'] !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Department by name, ignoring case and diacritics; null when none or more than one matches.
     *
     * @return Department|null
     */
    public function department(string $name): ?array
    {
        $wanted = Folding::normalize($name);
        $found = array_values(array_filter($this->departments, fn (array $department) => $wanted !== '' && Folding::normalize($department['name']) === $wanted));

        return count($found) === 1 ? $found[0] : null;
    }
}
