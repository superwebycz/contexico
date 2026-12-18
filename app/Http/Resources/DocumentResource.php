<?php

namespace App\Http\Resources;

use App\Documents\Thumbnails;
use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Document
 */
class DocumentResource extends JsonResource
{
    /**
     * @var array{summary: bool, questions: bool, reason: string|null}|null
     */
    private ?array $assistant = null;

    /**
     * The document assistant of the detail (milestone 25, DocumentAssistantScope::state): only a detail sets it, and
     * without a module offering the capability the key is left out.
     *
     * @param  array{summary: bool, questions: bool, reason: string|null}|null  $assistant
     */
    public function withAssistant(?array $assistant): static
    {
        $this->assistant = $assistant;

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
            'status' => $this->status,
            'document_type' => $this->whenLoaded('type', fn () => [
                'id' => $this->type->id,
                'name' => $this->type->name,
                'code' => $this->type->code,
                'active' => $this->type->active,
                'color' => $this->type->color,
                'icon' => $this->type->icon,
            ]),
            'type_version' => $this->type_version,
            'department' => $this->whenLoaded('department', fn () => [
                'id' => $this->department->id,
                'name' => $this->department->name,
                'active' => $this->department->active,
            ]),
            'author' => $this->whenLoaded('author', fn () => [
                'id' => $this->author->id,
                'name' => $this->author->name,
            ]),
            'metadata' => (object) $this->metadata,
            'summary' => $this->summary,
            'assistant' => $this->when($this->assistant !== null, fn () => $this->assistant),
            'files' => DocumentFileResource::collection($this->whenLoaded('activeFiles')),
            'first_file' => $this->whenLoaded('firstFile', fn () => $this->firstFile === null ? null : ['id' => $this->firstFile->id, 'name' => $this->firstFile->original_name, 'mime_type' => $this->firstFile->mime_type, 'has_thumbnail' => Thumbnails::enabled() && $this->firstFile->thumbnail !== null]),
            'related' => $this->when(array_key_exists('related_summary', $this->resource->getAttributes()), fn () => $this->resource->getAttribute('related_summary')),
            'counterparties' => $this->when(array_key_exists('counterparty_summary', $this->resource->getAttributes()), fn () => $this->resource->getAttribute('counterparty_summary')),
            'matched_in' => $this->when(array_key_exists('matched_in', $this->resource->getAttributes()), fn () => $this->resource->getAttribute('matched_in')),
            'snippet' => $this->when(array_key_exists('snippet', $this->resource->getAttributes()), fn () => $this->resource->getAttribute('snippet')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
