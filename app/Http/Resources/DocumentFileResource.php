<?php

namespace App\Http\Resources;

use App\Documents\Thumbnails;
use App\Models\DocumentFile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DocumentFile
 */
class DocumentFileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->original_name,
            'size' => $this->size,
            'mime_type' => $this->mime_type,
            'has_thumbnail' => Thumbnails::enabled() && $this->thumbnail !== null,
            'sha256' => $this->sha256,
            'text_status' => $this->text?->status->value,
            'text_method' => $this->text?->method?->value,
            'error_code' => $this->text?->error_code?->value,
            'has_text' => $this->text !== null && (bool) $this->text->getAttribute('has_text'),
            'content_truncated' => $this->text !== null && $this->text->content_truncated,
            'created_at' => $this->created_at,
        ];
    }
}
