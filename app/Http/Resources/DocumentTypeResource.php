<?php

namespace App\Http\Resources;

use App\Models\DocumentType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DocumentType
 */
class DocumentTypeResource extends JsonResource
{
    /**
     * @var array{settings: array<string, mixed>|null, recommendation: array<string, mixed>|null, documents: int}|null
     */
    private ?array $linking = null;

    public function __construct(DocumentType $resource, private readonly ?int $fieldsVersion = null)
    {
        parent::__construct($resource);
    }

    /**
     * The Propojení settings and the recommendation (milestone 18), only in responses for the administrator.
     *
     * @param  array<string, mixed>|null  $settings
     * @param  array<string, mixed>|null  $recommendation
     */
    public function withLinking(?array $settings, ?array $recommendation, int $documents): static
    {
        $this->linking = ['settings' => $settings, 'recommendation' => $recommendation, 'documents' => $documents];

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'version' => $this->version,
            'active' => $this->active,
            'color' => $this->color,
            'icon' => $this->icon,
            'counterparties' => (bool) $this->counterparties,
            'group' => $this->group_id === null ? null : ['id' => $this->group_id, 'name' => $this->group?->name],
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'fields_version' => $this->when($this->fieldsVersion !== null, $this->fieldsVersion),
            'fields' => DocumentTypeFieldResource::collection($this->whenLoaded('fields')),
            'linking' => $this->when($this->linking !== null, fn () => $this->linking['settings'] ?? null),
            'linking_recommendation' => $this->when($this->linking !== null, fn () => $this->linking['recommendation'] ?? null),
            'linking_documents' => $this->when($this->linking !== null, fn () => $this->linking['documents'] ?? 0),
        ];
    }
}
