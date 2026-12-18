<?php

namespace App\Http\Requests\Api;

use App\Classification\RuleText;
use App\Classification\SafeRegex;
use App\Enums\ConditionOperator;
use App\Enums\ConditionSource;
use App\Models\ClassificationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ClassificationRuleRequest extends FormRequest
{
    public const VALUE_MAX = 500;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rule = $this->route('classificationRule');

        return [
            'name' => ['required', 'string', 'max:120', Rule::unique('classification_rules', 'name')->ignore($rule instanceof ClassificationRule ? $rule->id : null)],
            'enabled' => ['required', 'boolean:strict'],
            'document_type_id' => ['required', 'numeric', 'integer', Rule::exists('document_types', 'id')->where('active', true)],
            'department_id' => ['nullable', 'numeric', 'integer', Rule::exists('departments', 'id')->where('active', true)],
            'assign_to_user_id' => ['nullable', 'numeric', 'integer', Rule::exists('users', 'id')->where('active', true)],
            'conditions' => ['required', 'array', 'list', 'min:1', 'max:'.config('contexico.classification.max_conditions')],
            'conditions.*' => ['required', 'array:source,operator,value,negate'],
            'conditions.*.source' => ['required', Rule::enum(ConditionSource::class)],
            'conditions.*.operator' => ['required', Rule::enum(ConditionOperator::class)],
            'conditions.*.value' => ['required', 'string', 'max:'.self::VALUE_MAX],
            'conditions.*.negate' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $conditions = $this->input('conditions');

            if (! is_array($conditions) || $validator->errors()->has('conditions')) {
                return;
            }

            foreach ($conditions as $i => $condition) {
                if (! is_array($condition) || ! is_string($condition['value'] ?? null) || $validator->errors()->has("conditions.$i.value")) {
                    continue;
                }

                if (($condition['operator'] ?? null) === ConditionOperator::Regex->value) {
                    $error = SafeRegex::compileError($condition['value']);
                    if ($error !== null) {
                        $validator->errors()->add("conditions.$i.value", __('dms.classification.errors.regex_invalid', ['error' => $error]));
                    }
                } elseif (RuleText::expressions($condition['value']) === []) {
                    $validator->errors()->add("conditions.$i.value", __('dms.classification.errors.no_expression'));
                }
            }
        }];
    }

    /**
     * @return list<array{source: string, operator: string, value: string, negate: bool}>
     */
    public function conditions(): array
    {
        /** @var list<array{source: string, operator: string, value: string, negate?: bool}> $conditions */
        $conditions = $this->validated('conditions');

        return array_map(fn (array $c) => ['source' => $c['source'], 'operator' => $c['operator'], 'value' => $c['value'], 'negate' => (bool) ($c['negate'] ?? false)], $conditions);
    }
}
