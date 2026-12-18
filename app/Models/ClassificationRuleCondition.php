<?php

namespace App\Models;

use App\Enums\ConditionOperator;
use App\Enums\ConditionSource;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $classification_rule_id
 * @property int $position
 * @property ConditionSource $source
 * @property ConditionOperator $operator
 * @property string $value
 * @property bool $negate
 */
class ClassificationRuleCondition extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['source' => ConditionSource::class, 'operator' => ConditionOperator::class, 'negate' => 'boolean', 'position' => 'integer'];
    }
}
