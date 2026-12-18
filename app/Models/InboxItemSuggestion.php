<?php

namespace App\Models;

use App\Enums\SuggestionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Stored classification suggestion of an incoming item (stable, shown without recomputing).
 *
 * @property int $id
 * @property int $inbox_item_id
 * @property SuggestionStatus $status
 * @property string|null $provider
 * @property int|null $rule_id
 * @property int|null $document_type_id
 * @property int|null $department_id
 * @property int|null $assigned_user_id
 * @property Carbon|null $computed_at
 * @property-read ClassificationRule|null $rule
 * @property-read DocumentType|null $documentType
 * @property-read Department|null $department
 * @property-read User|null $assignedUser
 */
class InboxItemSuggestion extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['inbox_item_id', 'status', 'provider', 'rule_id', 'document_type_id', 'department_id', 'assigned_user_id', 'computed_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['status' => SuggestionStatus::class, 'computed_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<ClassificationRule, $this>
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(ClassificationRule::class);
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
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }
}
