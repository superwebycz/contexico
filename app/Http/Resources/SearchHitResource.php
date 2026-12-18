<?php

namespace App\Http\Resources;

use App\Documents\Thumbnails;
use App\Search\SearchHit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property SearchHit $resource
 */
class SearchHitResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $document = $this->resource->document;

        return [
            'id' => $document->id,
            'name' => $document->name,
            'status' => $document->status,
            'document_type' => ['id' => $document->type->id, 'name' => $document->type->name, 'color' => $document->type->color, 'icon' => $document->type->icon],
            'department' => ['id' => $document->department->id, 'name' => $document->department->name],
            'author' => ['id' => $document->author->id, 'name' => $document->author->name],
            'first_file' => $document->firstFile === null ? null : ['id' => $document->firstFile->id, 'name' => $document->firstFile->original_name, 'mime_type' => $document->firstFile->mime_type, 'has_thumbnail' => Thumbnails::enabled() && $document->firstFile->thumbnail !== null],
            'matched_in' => $this->resource->matchedIn,
            'snippet' => $this->resource->snippet,
        ];
    }
}
