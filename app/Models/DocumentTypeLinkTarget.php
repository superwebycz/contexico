<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One type a document type cites (milestone 18, part C): the fields and the labels in the attachment text whose
 * number is a reference to a document of the target type. A type may cite itself (a credit note, an amendment).
 *
 * @property int $id
 * @property int $document_type_id
 * @property int $target_type_id
 * @property list<string> $fields
 * @property list<string> $labels
 * @property-read DocumentType $target
 */
class DocumentTypeLinkTarget extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['document_type_id', 'target_type_id', 'fields', 'labels'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['fields' => 'array', 'labels' => 'array'];
    }

    /**
     * @return BelongsTo<DocumentType, $this>
     */
    public function target(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class, 'target_type_id');
    }
}
