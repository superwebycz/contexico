<?php

namespace App\Http\Requests\Api;

use App\Classification\SafeRegex;
use App\Enums\FieldRuleMethod;
use App\Enums\FieldRuleRead;
use App\Models\DocumentType;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FieldExtractionRulesRequest extends FormRequest
{
    public const MAX_LABELS = 10;

    public const MAX_OCCURRENCE = 10;

    public const MAX_SCOPE_LABELS = 5;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'rules' => ['present', 'array', 'list', 'max:'.config('contexico.classification.max_field_rules')],
            'rules.*' => ['required', 'array:field_key,method,labels,read,occurrence,scope_after,scope_before,pattern'],
            'rules.*.field_key' => ['required', 'string', 'max:64', Rule::in($this->fieldKeys())],
            'rules.*.method' => ['required', Rule::enum(FieldRuleMethod::class)],
            'rules.*.labels' => ['exclude_unless:rules.*.method,anchor', 'required', 'array', 'list', 'min:1', 'max:'.self::MAX_LABELS],
            'rules.*.labels.*' => ['required', 'string', 'max:100'],
            'rules.*.read' => ['exclude_unless:rules.*.method,anchor', 'required', Rule::enum(FieldRuleRead::class)],
            'rules.*.occurrence' => ['nullable', 'integer', 'between:-1,'.self::MAX_OCCURRENCE, 'not_in:0'],
            'rules.*.scope_after' => ['nullable', 'array', 'list', 'max:'.self::MAX_SCOPE_LABELS],
            'rules.*.scope_after.*' => ['required', 'string', 'max:100'],
            'rules.*.scope_before' => ['nullable', 'array', 'list', 'max:'.self::MAX_SCOPE_LABELS],
            'rules.*.scope_before.*' => ['required', 'string', 'max:100'],
            'rules.*.pattern' => ['exclude_unless:rules.*.method,regex', 'required', 'string', 'max:'.ClassificationRuleRequest::VALUE_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['rules.*.field_key.in' => __('dms.classification.errors.unknown_field')];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach ((array) $this->input('rules') as $i => $rule) {
                if (! is_array($rule) || ($rule['method'] ?? null) !== FieldRuleMethod::Regex->value || ! is_string($rule['pattern'] ?? null) || $validator->errors()->has("rules.$i.pattern")) {
                    continue;
                }

                $error = SafeRegex::compileError($rule['pattern'], 1);
                if ($error !== null) {
                    $validator->errors()->add("rules.$i.pattern", $error === 'groups' ? __('dms.classification.errors.one_group') : __('dms.classification.errors.regex_invalid', ['error' => $error]));
                }
            }
        }];
    }

    /**
     * @return list<array{field_key: string, method: string, labels: list<string>|null, read: string|null, occurrence: int, scope_after: list<string>|null, scope_before: list<string>|null, pattern: string|null}>
     */
    public function extractionRules(): array
    {
        /** @var list<array{field_key: string, method: string, labels?: list<string>, read?: string, occurrence?: int|null, scope_after?: list<string>|null, scope_before?: list<string>|null, pattern?: string}> $rules */
        $rules = $this->validated('rules');

        return array_map(fn (array $r) => [
            'field_key' => $r['field_key'],
            'method' => $r['method'],
            'labels' => $r['method'] === FieldRuleMethod::Anchor->value ? array_values($r['labels'] ?? []) : null,
            'read' => $r['method'] === FieldRuleMethod::Anchor->value ? ($r['read'] ?? null) : null,
            'occurrence' => (int) ($r['occurrence'] ?? 1),
            'scope_after' => self::labels($r['scope_after'] ?? null),
            'scope_before' => self::labels($r['scope_before'] ?? null),
            'pattern' => $r['method'] === FieldRuleMethod::Regex->value ? ($r['pattern'] ?? null) : null,
        ], $rules);
    }

    /**
     * @param  list<string>|null  $labels
     * @return list<string>|null
     */
    private static function labels(?array $labels): ?array
    {
        $labels = array_values(array_filter(array_map('trim', $labels ?? []), fn (string $label) => $label !== ''));

        return $labels === [] ? null : $labels;
    }

    /**
     * @return list<string>
     */
    private function fieldKeys(): array
    {
        $type = $this->route('documentType');

        return $type instanceof DocumentType ? array_values($type->fieldsAtVersion($type->version)->pluck('key')->all()) : [];
    }
}
