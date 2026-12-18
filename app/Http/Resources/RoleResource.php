<?php

namespace App\Http\Resources;

use App\Models\DocumentType;
use App\Models\Role;
use App\Roles\DocumentGroups;
use App\Roles\RoleNames;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A role for the administration; of its members only their number (the members are in Users).
 *
 * @mixin Role
 */
class RoleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => RoleNames::display($this->resource),
            'description' => $this->description,
            'is_system' => $this->is_system,
            'is_admin' => $this->is_admin,
            'is_default' => $this->is_default,
            'all_types' => $this->all_types,
            'sees_all_documents' => $this->sees_all_documents,
            'can_process_inbox' => $this->can_process_inbox,
            'users_count' => (int) ($this->users_count ?? $this->users()->count()),
            'document_types' => $this->all_types ? [] : $this->documentTypes()->orderBy('name')->get(['document_types.id', 'document_types.name'])
                ->map(fn (DocumentType $type) => ['id' => $type->id, 'name' => $type->name])->values()->all(),
            'menu' => array_column(app(DocumentGroups::class)->forRole($this->resource), 'name'),
        ];
    }
}
