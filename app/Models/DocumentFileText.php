<?php

namespace App\Models;

use App\Documents\DocumentLinks;
use App\Enums\ExtractionError;
use App\Enums\ExtractionMethod;
use App\Enums\ExtractionStatus;
use App\Search\DocumentDates;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $document_file_id
 * @property ExtractionStatus $status
 * @property ExtractionMethod|null $method
 * @property int|null $pages
 * @property string|null $content
 * @property bool $content_truncated
 * @property ExtractionError|null $error_code
 * @property int $attempts
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property-read DocumentFile $file
 */
#[Fillable(['document_file_id', 'status', 'method', 'pages', 'content', 'content_truncated', 'error_code', 'attempts', 'started_at', 'finished_at'])]
class DocumentFileText extends Model
{
    protected static function booted(): void
    {
        static::saved(function (DocumentFileText $text) {
            $done = $text->status === ExtractionStatus::Done;
            if (($done && ($text->wasRecentlyCreated || $text->wasChanged(['status', 'content']))) || (! $done && $text->getOriginal('status') === ExtractionStatus::Done)) {
                $document = $text->file()->first()?->document()->first();
                if ($document !== null) {
                    app(DocumentDates::class)->refresh($document);
                    if (! in_array($text->status, [ExtractionStatus::Pending, ExtractionStatus::Processing], true)) {
                        app(DocumentLinks::class)->queue($document);
                    }
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ExtractionStatus::class,
            'method' => ExtractionMethod::class,
            'error_code' => ExtractionError::class,
            'pages' => 'integer',
            'content_truncated' => 'boolean',
            'attempts' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<DocumentFile, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(DocumentFile::class, 'document_file_id');
    }
}
