<?php

namespace App\Http\Resources;

use App\Classification\RuleEngine;
use App\Models\ClassificationRule;
use App\Models\ClassificationRuleCondition;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ClassificationRule
 */
class ClassificationRuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'priority' => $this->priority,
            'enabled' => $this->enabled,
            'document_type' => ['id' => $this->documentType->id, 'name' => $this->documentType->name, 'active' => $this->documentType->active],
            'department' => $this->department === null ? null : ['id' => $this->department->id, 'name' => $this->department->name, 'active' => $this->department->active],
            'assign_to' => $this->assignee === null ? null : ['id' => $this->assignee->id, 'name' => $this->assignee->name],
            'conditions' => $this->conditions->map(fn (ClassificationRuleCondition $c) => [
                'source' => $c->source->value,
                'operator' => $c->operator->value,
                'value' => $c->value,
                'negate' => $c->negate,
            ])->values(),
            'skip_reason' => RuleEngine::skipReason($this->resource),
            'last_error' => $this->last_error,
            'last_error_at' => $this->last_error_at,
            'matched_count' => $this->matched_count,
            'last_matched_at' => $this->last_matched_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
