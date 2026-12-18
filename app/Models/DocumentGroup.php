<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of documents (milestone 14): a named item of the menu under Dokumenty that holds document types; a
 * type is in at most one group. The users see a group when their role allows at least one of its types.
 *
 * @property int $id
 * @property string $name
 * @property string $name_key
 * @property int $sort_order
 */
#[Fillable(['name', 'name_key', 'sort_order'])]
class DocumentGroup extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    /**
     * @return HasMany<DocumentType, $this>
     */
    public function types(): HasMany
    {
        return $this->hasMany(DocumentType::class, 'group_id');
    }
}
