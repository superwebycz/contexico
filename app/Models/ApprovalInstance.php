<?php

namespace App\Models;

use App\Enums\ApprovalInstanceStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $document_id
 * @property int $round
 * @property int $department_id
 * @property ApprovalInstanceStatus $status
 * @property int $submitted_by
 * @property Carbon $submitted_at
 * @property Carbon|null $finished_at
 * @property-read Collection<int, ApprovalStep> $steps
 * @property-read User $submitter
 * @property-read Document $document
 */
#[Fillable(['document_id', 'round', 'department_id', 'status', 'submitted_by', 'submitted_at', 'finished_at'])]
class ApprovalInstance extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['round' => 'integer', 'status' => ApprovalInstanceStatus::class, 'submitted_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Document, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return HasMany<ApprovalStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalStep::class)->orderBy('level_order');
    }
}
