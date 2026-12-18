<?php

namespace App\Documents;

use App\Enums\FieldType;
use App\Models\DocumentTypeField;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class MetadataSchema
{
    public const TEXT_MAX = 1000;

    public const NUMBER_LIMIT = 999999999999999;

    /**
     * @param  Collection<int, DocumentTypeField>  $fields
     */
    public function __construct(private readonly Collection $fields) {}

    /**
     * Existing references to an inactive department or user stay valid; new ones must point to active records.
     *
     * @param  list<int>  $keptDepartmentIds
     * @param  list<int>  $keptUserIds
     * @return array<string, array<int, mixed>>
     */
    public function rules(array $keptDepartmentIds = [], array $keptUserIds = []): array
    {
        $rules = [];
        $between = 'between:-'.self::NUMBER_LIMIT.','.self::NUMBER_LIMIT;

        foreach ($this->fields as $field) {
            $attribute = 'metadata.'.$field->key;
            $presence = $field->required ? 'required' : 'nullable';

            $rules[$attribute] = match ($field->data_type) {
                FieldType::Text => [$presence, 'string', 'max:'.self::TEXT_MAX],
                FieldType::Number => [$presence, 'numeric:strict', $between],
                FieldType::Date => [$presence, 'date_format:Y-m-d'],
                FieldType::Amount => [$presence, 'array:value,currency'],
                FieldType::Select => [$presence, 'string', Rule::in($field->options ?? [])],
                FieldType::DepartmentRef => [$presence, 'integer:strict', Rule::exists('departments', 'id')->where(
                    fn (Builder $query) => $query->where('active', true)->orWhereIn('id', $keptDepartmentIds),
                )],
                FieldType::UserRef => [$presence, 'integer:strict', Rule::exists('users', 'id')->where(
                    fn (Builder $query) => $query->where('active', true)->orWhereIn('id', $keptUserIds),
                )],
            };

            if ($field->data_type === FieldType::Amount) {
                $rules[$attribute.'.value'] = ['required_with:'.$attribute, 'numeric:strict', $between];
                $rules[$attribute.'.currency'] = ['required_with:'.$attribute, 'string', 'regex:/^[A-Z]{3}$/', Rule::exists('currencies', 'code')->where('active', true)];
            }
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [];

        foreach ($this->fields as $field) {
            $attributes['metadata.'.$field->key] = $field->name;
            $attributes['metadata.'.$field->key.'.value'] = $field->name;
            $attributes['metadata.'.$field->key.'.currency'] = $field->name;
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function searchText(array $metadata): string
    {
        $parts = [];

        foreach ($this->fields as $field) {
            $value = $metadata[$field->key] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $parts[] = match ($field->data_type) {
                FieldType::Text, FieldType::Select, FieldType::Date => is_scalar($value) ? (string) $value : '',
                FieldType::Number => is_scalar($value) ? (string) $value : '',
                FieldType::Amount => is_array($value) ? trim((string) ($value['value'] ?? '').' '.(string) ($value['currency'] ?? '')) : '',
                FieldType::DepartmentRef, FieldType::UserRef => '',
            };
        }

        return implode(' ', array_filter($parts, fn (string $part) => $part !== ''));
    }

    public function rejectUnknownKeys(Validator $validator, mixed $metadata): void
    {
        if (! is_array($metadata)) {
            return;
        }

        $known = $this->fields->pluck('key')->all();

        foreach (array_keys($metadata) as $key) {
            if (! in_array((string) $key, $known, true)) {
                $validator->errors()->add('metadata.'.$key, __('dms.validation.unknown_metadata_key'));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return list<int>
     */
    public function referencedDepartmentIds(array $metadata): array
    {
        $ids = [];

        foreach ($this->fields as $field) {
            $value = $metadata[$field->key] ?? null;

            if ($field->data_type === FieldType::DepartmentRef && is_int($value)) {
                $ids[] = $value;
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return list<int>
     */
    public function referencedUserIds(array $metadata): array
    {
        $ids = [];

        foreach ($this->fields as $field) {
            $value = $metadata[$field->key] ?? null;

            if ($field->data_type === FieldType::UserRef && is_int($value)) {
                $ids[] = $value;
            }
        }

        return $ids;
    }

    /**
     * @param  array<array-key, mixed>  $metadata
     * @return array<string, mixed>
     */
    public function normalize(array $metadata): array
    {
        $normalized = [];

        foreach ($this->fields as $field) {
            $value = $metadata[$field->key] ?? null;

            if ($value === null) {
                continue;
            }

            $normalized[$field->key] = is_array($value) ? ['value' => $value['value'], 'currency' => $value['currency']] : $value;
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    public static function changedKeys(array $before, array $after): array
    {
        $keys = array_unique([...array_keys($before), ...array_keys($after)]);
        $changed = array_filter($keys, fn (string $key) => ($before[$key] ?? null) !== ($after[$key] ?? null));
        sort($changed);

        return $changed;
    }
}
