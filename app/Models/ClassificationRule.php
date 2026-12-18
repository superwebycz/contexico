<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Deterministic classification rule: all conditions must hold (AND); the first enabled rule in
 * priority order wins.
 *
 * @property int $id
 * @property string $name
 * @property int $priority
 * @property bool $enabled
 * @property int $document_type_id
 * @property int|null $department_id
 * @property int|null $assign_to_user_id
 * @property int $matched_count
 * @property Carbon|null $last_matched_at
 * @property string|null $last_error
 * @property Carbon|null $last_error_at
 * @property-read DocumentType $documentType
 * @property-read Department|null $department
 * @property-read User|null $assignee
 * @property-read Collection<int, ClassificationRuleCondition> $conditions
 */
class ClassificationRule extends Model
{
    /**
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['priority' => 'integer', 'enabled' => 'boolean', 'matched_count' => 'integer', 'last_matched_at' => 'datetime', 'last_error_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<DocumentType, $this>
     */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assign_to_user_id');
    }

    /**
     * @return HasMany<ClassificationRuleCondition, $this>
     */
    public function conditions(): HasMany
    {
        return $this->hasMany(ClassificationRuleCondition::class)->orderBy('position');
    }
}
