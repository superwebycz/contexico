<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A hint of a module that the document mentions another document of the type without a number (milestone 19, part
 * B2): the quote the core checked in the text of the incoming item and cleaned, and the dates written in it. Copied
 * when the item was filed; the candidates are computed on read for the viewer, and a hint never creates a link.
 *
 * @property int $id
 * @property int $document_id
 * @property int $type_id
 * @property string $quote
 * @property list<string> $dates canonical (Y-m-d)
 * @property int|null $document_file_id
 * @property int $client_id
 * @property-read ApiClient $client
 */
class DocumentRelationHint extends Model
{
    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = ['document_id', 'type_id', 'quote', 'dates', 'document_file_id', 'client_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['dates' => 'array'];
    }

    /**
     * @return BelongsTo<ApiClient, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class, 'client_id');
    }
}
