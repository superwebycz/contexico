<?php

namespace App\Http\Requests\Api;

use App\Documents\TypeAppearance;
use App\Enums\FieldType;
use App\Models\DocumentType;
use App\View\Icons;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DocumentTypeRequest extends FormRequest
{
    public const MAX_FIELDS = 100;

    public const MAX_OPTIONS = 100;

    public const MAX_LABELS = 20;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $type = $this->route('documentType');

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => $type instanceof DocumentType
                ? ['sometimes', 'string', Rule::in([$type->code])]
                : ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('document_types', 'code')],
            'active' => ['sometimes', 'boolean'],
            'group_id' => ['sometimes', 'nullable', 'integer', Rule::exists('document_groups', 'id')],
            'color' => ['sometimes', 'numeric', 'integer', Rule::in(TypeAppearance::COLORS)],
            'icon' => ['sometimes', 'string', Rule::in(Icons::DOCUMENT_TYPE)],
            'counterparties' => ['sometimes', 'boolean'],
            'fields' => ['sometimes', 'array', 'max:'.self::MAX_FIELDS],
            'fields.*' => ['array'],
            'fields.*.name' => ['required', 'string', 'max:255'],
            'fields.*.key' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/', 'distinct'],
            'fields.*.data_type' => ['required', Rule::enum(FieldType::class)],
            'fields.*.required' => ['sometimes', 'boolean'],
            'fields.*.options' => ['nullable', 'array', 'max:'.self::MAX_OPTIONS],
            'fields.*.options.*' => ['required', 'string', 'max:100', 'distinct'],
            'linking' => ['sometimes', 'nullable', 'array'],
            'linking.own_fields' => ['sometimes', 'array', 'max:10'],
            'linking.own_fields.*' => ['string', 'max:64', 'distinct'],
            'linking.own_labels' => ['sometimes', 'array', 'max:'.self::MAX_LABELS],
            'linking.own_labels.*' => ['string', 'min:2', 'max:80', 'distinct'],
            'linking.own_from_name' => ['sometimes', 'boolean'],
            'linking.search_words' => ['sometimes', 'array', 'max:40'],
            'linking.search_words.*' => ['string', 'min:2', 'max:40', 'distinct'],
            'linking.targets' => ['sometimes', 'array', 'max:20'],
            'linking.targets.*' => ['array'],
            'linking.targets.*.target_type_id' => ['required', 'numeric', 'integer', 'distinct', Rule::exists('document_types', 'id')],
            'linking.targets.*.fields' => ['sometimes', 'array', 'max:10'],
            'linking.targets.*.fields.*' => ['string', 'max:64', 'distinct'],
            'linking.targets.*.labels' => ['sometimes', 'array', 'max:'.self::MAX_LABELS],
            'linking.targets.*.labels.*' => ['string', 'min:2', 'max:80', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.in' => __('dms.validation.code_immutable'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'fields.*.name' => __('dms.document_types.field_name'),
            'fields.*.key' => __('dms.document_types.field_key'),
            'fields.*.data_type' => __('dms.document_types.field_type'),
            'fields.*.required' => __('dms.document_types.field_required'),
            'fields.*.options' => __('dms.document_types.field_options'),
            'fields.*.options.*' => __('dms.document_types.field_options'),
            'linking.own_fields.*' => __('dms.document_types.linking.own_fields'),
            'linking.own_labels.*' => __('dms.document_types.linking.labels'),
            'linking.search_words.*' => __('dms.document_types.linking.search_words'),
            'linking.targets.*.target_type_id' => __('dms.document_types.linking.target'),
            'linking.targets.*.fields.*' => __('dms.document_types.linking.cited_fields'),
            'linking.targets.*.labels.*' => __('dms.document_types.linking.labels'),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $fields = $this->input('fields');

            foreach (is_array($fields) ? $fields : [] as $index => $field) {
                if (! is_array($field) || $validator->errors()->has("fields.$index.options") || $validator->errors()->has("fields.$index.data_type")) {
                    continue;
                }

                $isSelect = ($field['data_type'] ?? null) === FieldType::Select->value;
                $hasOptions = ! empty($field['options']);

                if ($isSelect && ! $hasOptions) {
                    $validator->errors()->add("fields.$index.options", __('dms.validation.options_required'));
                } elseif (! $isSelect && $hasOptions) {
                    $validator->errors()->add("fields.$index.options", __('dms.validation.options_not_allowed'));
                }
            }

            $this->validateLinkingFields($validator);
        }];
    }

    /**
     * The fields of the linking settings must be text or number fields of the type (as sent, or its current version).
     */
    private function validateLinkingFields(Validator $validator): void
    {
        $linking = $this->input('linking');
        if (! is_array($linking)) {
            return;
        }

        $type = $this->route('documentType');
        $fields = $this->input('fields');
        $usable = is_array($fields)
            ? collect($fields)->filter(fn ($field) => is_array($field) && in_array($field['data_type'] ?? null, [FieldType::Text->value, FieldType::Number->value], true))->pluck('key')->all()
            : ($type instanceof DocumentType ? $type->fieldsAtVersion($type->version)->get()->filter(fn ($field) => in_array($field->data_type, [FieldType::Text, FieldType::Number], true))->pluck('key')->all() : []);

        $lists = ['linking.own_fields' => $linking['own_fields'] ?? []];
        foreach (is_array($linking['targets'] ?? null) ? $linking['targets'] : [] as $index => $target) {
            $lists["linking.targets.$index.fields"] = is_array($target) ? ($target['fields'] ?? []) : [];
        }
        foreach ($lists as $attribute => $keys) {
            foreach (is_array($keys) ? $keys : [] as $position => $key) {
                if (is_string($key) && ! in_array($key, $usable, true)) {
                    $validator->errors()->add("$attribute.$position", __('dms.document_types.linking.unknown_field', ['key' => $key]));
                }
            }
        }
    }

    /**
     * @return array{own_fields?: list<string>, own_labels?: list<string>, own_from_name?: bool, search_words?: list<string>, targets?: list<array{target_type_id: int, fields?: list<string>, labels?: list<string>}>}|null
     */
    public function linking(): ?array
    {
        /** @var array{own_fields?: list<string>, own_labels?: list<string>, own_from_name?: bool, search_words?: list<string>, targets?: list<array{target_type_id: int, fields?: list<string>, labels?: list<string>}>}|null $linking */
        $linking = $this->validated('linking');

        return $linking;
    }

    /**
     * @return list<array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}>|null
     */
    public function fieldDefinitions(): ?array
    {
        if (! $this->has('fields')) {
            return null;
        }

        $definitions = [];

        /** @var array<int, array<string, mixed>> $fields */
        $fields = $this->validated('fields', []);

        foreach ($fields as $field) {
            $isSelect = $field['data_type'] === FieldType::Select->value;
            /** @var list<string> $options */
            $options = $isSelect ? array_values((array) $field['options']) : [];

            $definitions[] = [
                'key' => (string) $field['key'],
                'name' => (string) $field['name'],
                'data_type' => (string) $field['data_type'],
                'required' => (bool) ($field['required'] ?? false),
                'options' => $isSelect ? $options : null,
            ];
        }

        return $definitions;
    }
}
