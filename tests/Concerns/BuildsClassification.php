<?php

namespace Tests\Concerns;

use App\Models\ClassificationRule;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\User;

trait BuildsClassification
{
    /**
     * @param  list<array{0: string, 1: string, 2: string, 3?: bool}>  $conditions  [source, operator, value, negate]
     * @param  array<string, mixed>  $attributes
     */
    protected function classificationRule(string $name, array $conditions, array $attributes = []): ClassificationRule
    {
        $rule = new ClassificationRule;
        $rule->forceFill([
            'name' => $name,
            'priority' => (int) ClassificationRule::query()->max('priority') + 1,
            'enabled' => true,
            'document_type_id' => $attributes['document_type_id'] ?? DocumentType::factory()->create()->id,
            'department_id' => $attributes['department_id'] ?? null,
            'assign_to_user_id' => $attributes['assign_to_user_id'] ?? null,
            ...array_diff_key($attributes, array_flip(['document_type_id', 'department_id', 'assign_to_user_id'])),
        ])->save();

        foreach ($conditions as $i => $condition) {
            $rule->conditions()->make()->forceFill(['position' => $i + 1, 'source' => $condition[0], 'operator' => $condition[1], 'value' => $condition[2], 'negate' => $condition[3] ?? false])->save();
        }

        return $rule->refresh();
    }

    /**
     * @return array{type: DocumentType, department: Department, user: User}
     */
    protected function ruleTargets(): array
    {
        return ['type' => DocumentType::factory()->create(), 'department' => Department::factory()->create(), 'user' => User::factory()->create()];
    }
}
