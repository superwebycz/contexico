<?php

namespace App\Models;

use App\Documents\TypeAppearance;
use Database\Factories\DocumentTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $version
 * @property bool $active
 * @property int|null $group_id
 * @property int $color
 * @property string $icon
 * @property bool $counterparties
 */
#[Fillable(['name', 'code', 'version', 'active', 'group_id', 'color', 'icon', 'counterparties'])]
class DocumentType extends Model
{
    /** @use HasFactory<DocumentTypeFactory> */
    use HasFactory;

    /**
     * A type created anywhere (administration, demo data, seeders) gets the next colour and an icon matching its name
     * unless they are given (milestone 17, part D).
     */
    protected static function booted(): void
    {
        static::creating(function (DocumentType $type) {
            $type->color ??= TypeAppearance::nextColor();
            $type->icon ??= TypeAppearance::defaultIcon((string) $type->name, (string) $type->code);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['version' => 'integer', 'active' => 'boolean', 'color' => 'integer', 'counterparties' => 'boolean'];
    }

    /**
     * @return BelongsTo<DocumentGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(DocumentGroup::class, 'group_id');
    }

    /**
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_document_types');
    }

    /**
     * @return HasMany<DocumentTypeField, $this>
     */
    public function fields(): HasMany
    {
        return $this->hasMany(DocumentTypeField::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return HasMany<DocumentTypeField, $this>
     */
    public function fieldsAtVersion(int $version): HasMany
    {
        return $this->fields()->where('version', $version);
    }

    public function loadFieldsAtVersion(int $version): static
    {
        return $this->setRelation('fields', $this->fieldsAtVersion($version)->get());
    }

    /**
     * @param  list<array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}>  $definitions
     */
    public function defineFields(array $definitions): void
    {
        foreach ($definitions as $position => $definition) {
            $this->fields()->create($definition + ['version' => $this->version, 'position' => $position]);
        }
    }

    /**
     * Replaces the field definition. A structural change (fields added/removed, data type, required flag
     * or select options changed) creates a new version and keeps the previous version's rows untouched;
     * a cosmetic change (name, order of fields, order of select options) updates the current version in place.
     *
     * @param  list<array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}>  $definitions
     */
    public function replaceFields(array $definitions): void
    {
        $current = $this->fieldsAtVersion($this->version)->get();

        if (self::signature($current->map(fn (DocumentTypeField $field) => $field->toDefinition())->all()) !== self::signature($definitions)) {
            $this->version++;
            $this->save();
            $this->defineFields($definitions);

            return;
        }

        foreach ($definitions as $position => $definition) {
            $current->firstWhere('key', $definition['key'])?->update(['name' => $definition['name'], 'position' => $position, 'options' => $definition['options']]);
        }
    }

    /**
     * @param  array<int, array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}>  $definitions
     * @return array<string, array{string, bool, list<string>|null}>
     */
    private static function signature(array $definitions): array
    {
        $signature = [];

        foreach ($definitions as $definition) {
            $options = $definition['options'];
            if ($options !== null) {
                sort($options);
            }
            $signature[$definition['key']] = [$definition['data_type'], $definition['required'], $options];
        }

        ksort($signature);

        return $signature;
    }
}
