<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The linking settings of a document type (milestone 18, part C): where its own number is (fields, labels in the
 * attachment text, the document name), the words people call the type in search, and the types it cites
 * (targets). Not part of the type's version (P-11); only an administrator changes it.
 *
 * @property int $document_type_id
 * @property list<string> $own_fields
 * @property list<string> $own_labels
 * @property bool $own_from_name
 * @property list<string> $search_words
 * @property-read Collection<int, DocumentTypeLinkTarget> $targets
 */
class DocumentTypeLinking extends Model
{
    protected $table = 'document_type_linking';

    protected $primaryKey = 'document_type_id';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['document_type_id', 'own_fields', 'own_labels', 'own_from_name', 'search_words'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['own_fields' => 'array', 'own_labels' => 'array', 'own_from_name' => 'boolean', 'search_words' => 'array'];
    }

    /**
     * @return BelongsTo<DocumentType, $this>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class, 'document_type_id');
    }

    /**
     * @return HasMany<DocumentTypeLinkTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(DocumentTypeLinkTarget::class, 'document_type_id', 'document_type_id')->orderBy('id');
    }
}
