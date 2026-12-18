<?php

namespace App\Models;

use App\Enums\FieldType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property FieldType $data_type
 * @property bool $required
 * @property list<string>|null $options
 * @property string $key
 * @property string $name
 * @property int $version
 * @property int $position
 */
#[Fillable(['version', 'name', 'key', 'data_type', 'required', 'position', 'options'])]
class DocumentTypeField extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'position' => 'integer',
            'required' => 'boolean',
            'options' => 'array',
            'data_type' => FieldType::class,
        ];
    }

    /**
     * @return array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}
     */
    public function toDefinition(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'data_type' => $this->data_type->value,
            'required' => $this->required,
            'options' => $this->options,
        ];
    }
}
