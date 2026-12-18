<?php

namespace App\Models;

use App\Enums\FieldRuleMethod;
use App\Enums\FieldRuleRead;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * How to find the value of one field of a document type. Not part of the type version (changing these
 * rules never creates a new version); bound to the type and the field key of its current version.
 *
 * @property int $id
 * @property int $document_type_id
 * @property string $field_key
 * @property int $priority
 * @property FieldRuleMethod $method
 * @property list<string>|null $labels
 * @property FieldRuleRead|null $read
 * @property int $occurrence
 * @property list<string>|null $scope_after
 * @property list<string>|null $scope_before
 * @property string|null $pattern
 * @property string|null $last_error
 * @property Carbon|null $last_error_at
 */
class FieldExtractionRule extends Model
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
        return ['method' => FieldRuleMethod::class, 'read' => FieldRuleRead::class, 'occurrence' => 'integer', 'scope_after' => 'array', 'scope_before' => 'array', 'labels' => 'array', 'priority' => 'integer', 'last_error_at' => 'datetime'];
    }
}
