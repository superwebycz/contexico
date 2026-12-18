<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A personal filter of the Dokumenty list ("Moje filtry", milestone 26): a name, the criteria of the list in the
 * canonical form of DocumentListCriteria (never documents) and the sort of a searched text, of one user. Only
 * App\Documents\DocumentFilterLibrary writes it; the API reaches it only through the {documentFilter} binding of the owner.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $name_key
 * @property array<string, string|array<string, array<string, string>>> $criteria
 * @property string|null $sort
 * @property int $sort_order
 */
class DocumentFilter extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['user_id' => 'integer', 'criteria' => 'array', 'sort_order' => 'integer'];
    }
}
