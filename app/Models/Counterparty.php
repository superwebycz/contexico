<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A counterparty (milestone 22, part A2): a company in the archive with an optional name and its identifiers. It comes
 * only from the identifiers of documents and from approved remembered names, never from a register, the network or a
 * similar name. The name, a merge and an identifier a person added are decisions of people the automatic assignment
 * never overwrites; a merged counterparty points to the one it went into. Written by App\Documents\Counterparties only.
 *
 * @property int $id
 * @property string|null $name null until someone names it or a document proposes a name (part A3b)
 * @property string|null $name_source where the name comes from (NAME_FROM_DOCUMENT, NAME_FROM_PERSON, NAME_FROM_SYSTEM), null without a name
 * @property int|null $named_by
 * @property int|null $merged_into_id the counterparty it was merged into
 * @property int|null $merged_by
 * @property Carbon|null $merged_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Counterparty|null $mergedInto
 */
#[Fillable(['name', 'name_source', 'named_by', 'merged_into_id', 'merged_by', 'merged_at'])]
class Counterparty extends Model
{
    /**
     * At most this many characters of a name.
     */
    public const MAX = 150;

    /**
     * Where the name comes from (milestone 22, part A3b, the decision of the user of 2026-11-13): a proposal the
     * automatic assignment took from the name field of a document, waiting for a person to confirm or correct it; a
     * name a person gave; the name of the demo data. Only a proposal may change without the administrator.
     */
    public const NAME_FROM_DOCUMENT = 'document';

    public const NAME_FROM_PERSON = 'person';

    public const NAME_FROM_SYSTEM = 'system';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['named_by' => 'integer', 'merged_into_id' => 'integer', 'merged_by' => 'integer', 'merged_at' => 'datetime'];
    }

    /**
     * Whether the name is only a proposal of a document (part A3b): for who may name it, such a counterparty is unnamed.
     */
    public function nameProposed(): bool
    {
        return $this->name !== null && $this->name_source === self::NAME_FROM_DOCUMENT;
    }

    /**
     * The identifiers of the counterparty (not identifiers(): that name belongs to the identifiers of documents).
     *
     * @return HasMany<CounterpartyIdentifier, $this>
     */
    public function counterpartyIdentifiers(): HasMany
    {
        return $this->hasMany(CounterpartyIdentifier::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<Counterparty, $this>
     */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class, 'merged_into_id');
    }

    /**
     * The rows of the documents that have the counterparty, automatic and manual; which of the documents a user sees
     * is decided by DocumentAccess.
     *
     * @return HasMany<DocumentCounterparty, $this>
     */
    public function documentRows(): HasMany
    {
        return $this->hasMany(DocumentCounterparty::class);
    }
}
