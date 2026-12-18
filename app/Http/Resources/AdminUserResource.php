<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Roles\RoleNames;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A user account for the administration; never the password hash or tokens (P-21).
 *
 * @mixin User
 */
class AdminUserResource extends JsonResource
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
            'active' => $this->active,
            'deactivated_at' => $this->deactivated_at,
            'must_change_password' => $this->must_change_password,
            'last_login_at' => $this->last_login_at,
            'password_changed_at' => $this->password_changed_at,
            'created_at' => $this->created_at,
        ];
    }
}
