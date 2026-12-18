<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A company or tax identifier the document gives (milestone 19, part A3): kind company (IČO, Company ID, …) or vat
 * (DIČ, VAT ID, …), the value normalized by CompanyIdentifiers, read from a text field, an attachment text or the name,
 * or (part B3) given by an approved remembered name found in an attachment text. Derived and recomputed by
 * DocumentLinks; the counterparty is these without our company, computed on read.
 *
 * @property int $id
 * @property int $document_id
 * @property string $kind
 * @property string $value
 * @property string $source
 * @property string|null $source_key the key of the field it came from
 * @property int|null $document_file_id
 * @property int|null $remembered_name_id the remembered name that gave it (source remembered)
 */
class DocumentIdentifier extends Model
{
    public const FROM_FIELD = 'field';

    public const FROM_TEXT = 'text';

    public const FROM_NAME = 'name';

    public const FROM_REMEMBERED = 'remembered';

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = ['document_id', 'kind', 'value', 'source', 'source_key', 'document_file_id', 'remembered_name_id'];

    /**
     * @return BelongsTo<Document, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
