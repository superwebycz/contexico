<?php

namespace App\Http\Resources;

use App\Models\DocumentTypeField;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DocumentTypeField
 */
class DocumentTypeFieldResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'key' => $this->key,
            'data_type' => $this->data_type->value,
            'required' => $this->required,
            'position' => $this->position,
            'options' => $this->options,
        ];
    }
}
