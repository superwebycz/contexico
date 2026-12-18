<?php

namespace App\Models;

use App\Documents\DocumentLinks;
use App\Enums\DocumentStatus;
use App\Search\DocumentDates;
use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $document_type_id
 * @property int $type_version
 * @property int $department_id
 * @property string $name
 * @property string $status
 * @property array<string, mixed> $metadata
 * @property string|null $search_text
 * @property string|null $summary
 * @property int $created_by
 * @property int|null $created_via_client_id
 * @property-read DocumentType $type
 * @property-read Department $department
 * @property-read User $author
 */
#[Fillable(['document_type_id', 'type_version', 'department_id', 'name', 'metadata', 'search_text', 'summary', 'created_by'])]
class Document extends Model
{
    protected static function booted(): void
    {
        static::saved(function (Document $document) {
            if ($document->wasRecentlyCreated || $document->wasChanged(['name', 'summary', 'search_text'])) {
                app(DocumentDates::class)->refresh($document);
            }
            if ($document->wasRecentlyCreated || $document->wasChanged(['name', 'metadata'])) {
                app(DocumentLinks::class)->queue($document);
            }
        });
    }

    /** @use HasFactory<DocumentFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => 'draft'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['type_version' => 'integer', 'metadata' => 'array'];
    }

    /**
     * @return BelongsTo<DocumentType, $this>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class, 'document_type_id');
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<DocumentFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(DocumentFile::class);
    }

    /**
     * The first active attachment: its thumbnail and file type stand for the document in lists (milestone 17, part F).
     *
     * @return HasOne<DocumentFile, $this>
     */
    public function firstFile(): HasOne
    {
        return $this->hasOne(DocumentFile::class)->ofMany(['id' => 'min'], fn ($query) => $query->whereNull('removed_at'));
    }

    /**
     * @return HasMany<DocumentFile, $this>
     */
    public function activeFiles(): HasMany
    {
        return $this->files()->whereNull('removed_at')->with(['text' => fn ($text) => $text->select(['id', 'document_file_id', 'status', 'method', 'pages', 'content_truncated', 'error_code', 'attempts', 'started_at', 'finished_at'])->selectRaw('(content IS NOT NULL) AS has_text')])->orderBy('id');
    }

    /**
     * @return HasMany<ApprovalInstance, $this>
     */
    public function approvalInstances(): HasMany
    {
        return $this->hasMany(ApprovalInstance::class)->orderBy('round');
    }

    public function isEditable(): bool
    {
        return DocumentStatus::tryFrom($this->status)?->isEditable() ?? false;
    }
}
