<?php

namespace App\Models;

use App\Documents\DocumentLinks;
use App\Search\DocumentDates;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $document_id
 * @property string $original_name
 * @property string $storage_key
 * @property string $sha256
 * @property int $size
 * @property string $mime_type
 * @property int $uploaded_by
 * @property Carbon|null $removed_at
 * @property string|null $thumbnail
 * @property-read DocumentFileText|null $text
 * @property-read Document $document
 */
#[Fillable(['original_name', 'storage_key', 'sha256', 'size', 'mime_type', 'uploaded_by'])]
class DocumentFile extends Model
{
    protected static function booted(): void
    {
        static::saved(function (DocumentFile $file) {
            if ($file->wasChanged('removed_at')) {
                $document = $file->document()->firstOrFail();
                app(DocumentDates::class)->refresh($document);
                if ($file->removed_at !== null) {
                    app(DocumentLinks::class)->forgetFile($file->id);
                }
                app(DocumentLinks::class)->queue($document);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['size' => 'integer', 'removed_at' => 'datetime'];
    }

    /**
     * @return HasOne<DocumentFileText, $this>
     */
    public function text(): HasOne
    {
        return $this->hasOne(DocumentFileText::class);
    }

    /**
     * @return BelongsTo<Document, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }
}
