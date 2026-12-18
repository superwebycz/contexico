<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property int $department_id
 * @property int $level_order
 * @property string $name
 * @property-read Collection<int, User> $approvers
 */
#[Fillable(['department_id', 'level_order', 'name'])]
class WorkflowLevel extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['level_order' => 'integer'];
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function approvers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'workflow_level_approvers')->withTimestamps()->orderBy('users.name')->orderBy('users.id');
    }
}
