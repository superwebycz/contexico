<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A counterparty of a document (milestone 22, part A2), one row per pair: automatic (derived from the identifiers of
 * the document and recomputed) or manual (chosen by a person; the manual rows of a document replace the automatic ones
 * as a whole). The document itself never changes. Written by App\Documents\Counterparties only.
 *
 * @property int $id
 * @property int $document_id
 * @property int $counterparty_id
 * @property string $source auto or manual
 * @property int|null $set_by who chose it (manual)
 * @property Carbon|null $created_at
 * @property-read Counterparty $counterparty
 */
#[Fillable(['document_id', 'counterparty_id', 'source', 'set_by'])]
class DocumentCounterparty extends Model
{
    public const AUTO = 'auto';

    public const MANUAL = 'manual';

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['document_id' => 'integer', 'counterparty_id' => 'integer', 'set_by' => 'integer'];
    }

    /**
     * @return BelongsTo<Counterparty, $this>
     */
    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
    }
}
