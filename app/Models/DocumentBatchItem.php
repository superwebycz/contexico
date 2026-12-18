<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One document of a bulk change (milestone 31, T1): its place in the order of processing (ascending by the id of the
 * document), what happened to it (pending, changed, unchanged, skipped with a reason of DocumentBatchReason), the value
 * before and the value written (the id of a department, the value of a field in its stored form with null for a
 * missing one, {source, ids} of the business partners) and the audit event of the change. The values serve only the
 * undo; the API never returns them. The document is read only through App\Documents\DocumentBatches (P-23), so the
 * model has no relation to it.
 *
 * @property int $id
 * @property int $document_batch_id
 * @property int $document_id
 * @property int $position
 * @property string $outcome
 * @property string|null $reason
 * @property mixed $previous_value
 * @property mixed $written_value
 * @property int|null $audit_event_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read DocumentBatch $batch
 */
class DocumentBatchItem extends Model
{
    public const PENDING = 'pending';

    public const CHANGED = 'changed';

    public const UNCHANGED = 'unchanged';

    public const SKIPPED = 'skipped';

    /**
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'document_batch_id' => 'integer',
            'document_id' => 'integer',
            'position' => 'integer',
            'previous_value' => 'json',
            'written_value' => 'json',
            'audit_event_id' => 'integer',
        ];
    }

    /**
     * The change the item belongs to.
     *
     * @return BelongsTo<DocumentBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(DocumentBatch::class, 'document_batch_id');
    }
}
