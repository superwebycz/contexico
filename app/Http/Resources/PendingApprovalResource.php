<?php

namespace App\Http\Resources;

use App\Models\ApprovalStep;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ApprovalStep
 */
class PendingApprovalResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $document = $this->instance->document;

        return [
            'document' => [
                'id' => $document->id,
                'name' => $document->name,
                'status' => $document->status,
                'document_type' => ['id' => $document->type->id, 'name' => $document->type->name, 'color' => $document->type->color, 'icon' => $document->type->icon],
                'department' => ['id' => $document->department->id, 'name' => $document->department->name],
                'author' => ['id' => $document->author->id, 'name' => $document->author->name],
            ],
            'step' => [
                'id' => $this->id,
                'level_order' => $this->level_order,
                'name' => $this->name,
                'activated_at' => $this->activated_at,
            ],
            'round' => $this->instance->round,
        ];
    }
}
