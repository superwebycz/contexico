<?php

namespace App\Http\Resources;

use App\Models\DocumentGroup;
use App\Models\DocumentType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DocumentGroup
 */
class DocumentGroupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'sort_order' => $this->sort_order,
            'document_types' => $this->types()->orderBy('name')->get(['id', 'name', 'active'])
                ->map(fn (DocumentType $type) => ['id' => $type->id, 'name' => $type->name, 'active' => $type->active])->values()->all(),
        ];
    }
}
