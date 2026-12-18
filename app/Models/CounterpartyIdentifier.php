<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An identifier of a counterparty (milestone 22, part A2): kind company or vat with the value normalized by
 * CompanyIdentifiers, unique by kind and value, so one identifier belongs to one counterparty. Taken from a document
 * (added_by null) or added by an administrator (a decision of people the automatic assignment keeps). Written by
 * App\Documents\Counterparties only.
 *
 * @property int $id
 * @property int $counterparty_id
 * @property string $kind
 * @property string $value
 * @property int|null $added_by null when it came from a document
 * @property Carbon|null $created_at
 * @property-read Counterparty $counterparty
 */
#[Fillable(['counterparty_id', 'kind', 'value', 'added_by'])]
class CounterpartyIdentifier extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['counterparty_id' => 'integer', 'added_by' => 'integer'];
    }

    /**
     * @return BelongsTo<Counterparty, $this>
     */
    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
    }
}
