<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A number in the register (milestone 18): one of the document's own numbers (kind own, type_id = its type) or a
 * number it cites (kind reference, type_id = the cited type). Rows from fields, attachment texts and the name are
 * derived and recomputed; rows a module sent (source module) are stored input and survive a recomputation.
 *
 * @property int $id
 * @property int $document_id
 * @property string $kind
 * @property int $type_id
 * @property string $number
 * @property string $canonical
 * @property string $source
 * @property string|null $source_key
 * @property int|null $document_file_id
 * @property int|null $client_id
 * @property bool $suppressed a number from a module set aside (equal to an own number or identifier, or no longer a link target)
 */
class DocumentReference extends Model
{
    public const OWN = 'own';

    public const REFERENCE = 'reference';

    public const FROM_FIELD = 'field';

    public const FROM_TEXT = 'text';

    public const FROM_NAME = 'name';

    public const FROM_MODULE = 'module';

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = ['document_id', 'kind', 'type_id', 'number', 'canonical', 'source', 'source_key', 'document_file_id', 'client_id', 'suppressed'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['suppressed' => 'boolean'];
    }

    /**
     * @return BelongsTo<Document, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
