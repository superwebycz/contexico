<?php

namespace App\Models;

use App\Enums\ApprovalStepStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $approval_instance_id
 * @property int $level_order
 * @property string $name
 * @property ApprovalStepStatus $status
 * @property Carbon|null $activated_at
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $comment
 * @property-read ApprovalInstance $instance
 * @property-read User|null $decider
 * @property-read Collection<int, User> $approvers
 */
#[Fillable(['approval_instance_id', 'level_order', 'name', 'status', 'activated_at', 'decided_by', 'decided_at', 'comment'])]
class ApprovalStep extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['level_order' => 'integer', 'status' => ApprovalStepStatus::class, 'activated_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<ApprovalInstance, $this>
     */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(ApprovalInstance::class, 'approval_instance_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function approvers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'approval_step_approvers')->withPivot('added_by')->withTimestamps()->orderBy('users.name')->orderBy('users.id');
    }
}
