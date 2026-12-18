<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $code
 * @property int $position
 * @property bool $active
 */
#[Fillable(['code', 'position', 'active'])]
class Currency extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['active' => 'boolean', 'position' => 'integer'];
    }

    public function label(): string
    {
        return __('currencies.'.$this->code.'.name');
    }

    public function symbol(): string
    {
        return __('currencies.'.$this->code.'.symbol');
    }
}
