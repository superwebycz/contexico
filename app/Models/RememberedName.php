<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A remembered name of a counterparty (milestone 19, part B3): the name as written in a document and the IČO and DIČ
 * taken from the other document of a link. Proposed by an author, it gives documents whose text contains it an
 * identifier only once an administrator approved it; the counterparty uses it only for a document without one from a
 * label or a field. Written by DocumentLinks only.
 *
 * @property int $id
 * @property string $name
 * @property string $folded the name folded for the comparison (CompanyIdentifiers::nameKey), unique
 * @property string|null $ico
 * @property string|null $dic
 * @property int|null $counterparty_id the counterparty of an approved name (milestone 22, written by DocumentLinks)
 * @property int|null $document_id the document the name was proposed at
 * @property int|null $source_document_id the document the identifiers came from
 * @property int|null $proposed_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at null while it waits for an administrator
 * @property Carbon|null $created_at
 * @property-read User|null $proposer
 * @property-read User|null $approver
 */
class RememberedName extends Model
{
    /**
     * At most this many characters of a name.
     */
    public const MAX = 150;

    /**
     * @var list<string>
     */
    protected $fillable = ['name', 'folded', 'ico', 'dic', 'document_id', 'source_document_id', 'proposed_by', 'approved_by', 'approved_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['approved_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * The identifiers the name gives, company identifier first.
     *
     * @return list<array{kind: string, value: string}>
     */
    public function givenIdentifiers(): array
    {
        return array_values(array_filter([
            $this->ico === null ? null : ['kind' => 'company', 'value' => $this->ico],
            $this->dic === null ? null : ['kind' => 'vat', 'value' => $this->dic],
        ]));
    }
}
