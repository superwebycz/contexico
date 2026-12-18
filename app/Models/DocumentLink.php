<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A link between two documents (milestone 18): one row per pair (document_a_id < document_b_id) whatever the
 * direction. Direction a_to_b means document A cites B; a link a person added has no direction. A removal by a person
 * is logical (removed_at) so that automatic linking never brings the link back. Milestone 19: a link a person added keeps
 * its basis (a cited number, or a suggestion with its quote) with the origin manual, and every active link the fixed
 * checks of the counterparty and the currency (A4); an automatic link whose counterparty differs is marked for review
 * until a person keeps it with those identifiers.
 *
 * @property int $id
 * @property int $document_a_id
 * @property int $document_b_id
 * @property string|null $direction
 * @property string $origin
 * @property string|null $number
 * @property string|null $source
 * @property string|null $source_key
 * @property int|null $created_by
 * @property int|null $client_id
 * @property int|null $source_document_id
 * @property int|null $review_document_id
 * @property list<int>|null $kept_candidates
 * @property Carbon|null $needs_review_at
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property int|null $removed_by
 * @property Carbon|null $removed_at
 * @property Carbon|null $created_at
 * @property string|null $basis number (a cited number the core checked) or hint (a suggestion with its quote)
 * @property string|null $basis_number
 * @property string|null $basis_source
 * @property string|null $basis_source_key
 * @property int|null $basis_document_id the document citing the number
 * @property string|null $basis_quote
 * @property string|null $counterparty_check same, different or unknown; null while Naše firma is empty
 * @property array{a: list<array{kind: string, value: string}>, b: list<array{kind: string, value: string}>}|null $counterparty_compared
 * @property Carbon|null $counterparty_review_at
 * @property int|null $counterparty_kept_by
 * @property Carbon|null $counterparty_kept_at
 * @property array{a: list<array{kind: string, value: string}>, b: list<array{kind: string, value: string}>}|null $counterparty_kept
 * @property string|null $currency_check same, different or unknown
 * @property-read User|null $author
 * @property-read ApiClient|null $client
 */
class DocumentLink extends Model
{
    public const ORIGIN_RULE = 'rule';

    public const ORIGIN_MODULE = 'module';

    public const ORIGIN_MANUAL = 'manual';

    public const A_TO_B = 'a_to_b';

    public const B_TO_A = 'b_to_a';

    public const BOTH = 'both';

    public const BASIS_NUMBER = 'number';

    public const BASIS_HINT = 'hint';

    public const SAME = 'same';

    public const DIFFERENT = 'different';

    public const UNKNOWN = 'unknown';

    /**
     * The longest quote of a suggestion kept as the basis of a link.
     */
    public const QUOTE_MAX = 200;

    /**
     * @var list<string>
     */
    protected $fillable = ['document_a_id', 'document_b_id', 'direction', 'origin', 'number', 'source', 'source_key', 'created_by', 'client_id', 'source_document_id', 'review_document_id', 'kept_candidates', 'needs_review_at', 'confirmed_by', 'confirmed_at', 'removed_by', 'removed_at',
        'basis', 'basis_number', 'basis_source', 'basis_source_key', 'basis_document_id', 'basis_quote',
        'counterparty_check', 'counterparty_compared', 'counterparty_review_at', 'counterparty_kept_by', 'counterparty_kept_at', 'counterparty_kept', 'currency_check'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['needs_review_at' => 'datetime', 'confirmed_at' => 'datetime', 'removed_at' => 'datetime', 'kept_candidates' => 'array', 'source_document_id' => 'integer', 'review_document_id' => 'integer',
            'basis_document_id' => 'integer', 'counterparty_compared' => 'array', 'counterparty_review_at' => 'datetime', 'counterparty_kept_at' => 'datetime', 'counterparty_kept' => 'array'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<ApiClient, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class, 'client_id');
    }

    public function other(int $documentId): int
    {
        return $this->document_a_id === $documentId ? $this->document_b_id : $this->document_a_id;
    }

    /**
     * Whether the document cites the other one: the direction seen from the document.
     */
    public function cites(int $documentId): bool
    {
        return $this->direction === self::BOTH || $this->direction === ($this->document_a_id === $documentId ? self::A_TO_B : self::B_TO_A);
    }

    public function isAutomatic(): bool
    {
        return $this->origin !== self::ORIGIN_MANUAL;
    }

    /**
     * Whether the link waits for review because the counterparty differs (k ověření (jiná protistrana)).
     */
    public function counterpartyInConflict(): bool
    {
        return $this->counterparty_review_at !== null;
    }

    /**
     * @return array{0: int, 1: int}
     */
    public static function pair(int $first, int $second): array
    {
        return $first < $second ? [$first, $second] : [$second, $first];
    }

    public static function directionFrom(int $citing, int $cited): string
    {
        return $citing < $cited ? self::A_TO_B : self::B_TO_A;
    }
}
