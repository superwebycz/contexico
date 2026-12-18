<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Roles\DocumentGroups;
use App\Roles\RoleNames;
use App\Settings\Locales;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => ['id' => $this->role->id, 'name' => RoleNames::display($this->role)],
            'is_admin' => $this->role->is_admin,
            'can_process_inbox' => $this->role->is_admin || $this->role->can_process_inbox,
            'navigation' => ['document_groups' => app(DocumentGroups::class)->forRole($this->role)],
            'must_change_password' => (bool) $this->must_change_password,
            'locale' => Locales::supported($this->locale),
        ];
    }
}
