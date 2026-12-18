<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\RoleRequest;
use App\Http\Resources\RoleResource;
use App\Models\Role;
use App\Roles\RoleAdministration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Roles (milestone 14), administrator only: the system role Správce first, then the system role Uživatel,
 * then the others by name.
 */
class RoleController extends Controller
{
    public function __construct(private readonly RoleAdministration $roles) {}

    public function index(): AnonymousResourceCollection
    {
        return RoleResource::collection(Role::query()->withCount('users')->orderByDesc('is_admin')->orderByDesc('is_system')->orderBy('name')->orderBy('id')->get());
    }

    public function store(RoleRequest $request): JsonResponse
    {
        $role = $this->roles->create($request, $request->role());

        return (new RoleResource($role->loadCount('users')))->response()->setStatusCode(201);
    }

    public function show(Role $role): RoleResource
    {
        return new RoleResource($role->loadCount('users'));
    }

    public function update(RoleRequest $request, Role $role): RoleResource
    {
        return new RoleResource($this->roles->update($request, $role, $request->role($role))->loadCount('users'));
    }

    public function makeDefault(Request $request, Role $role): RoleResource
    {
        return new RoleResource($this->roles->makeDefault($request, $role)->loadCount('users'));
    }

    public function destroy(Request $request, Role $role): JsonResponse|Response
    {
        if ($role->is_default) {
            return response()->json(['message' => __('dms.roles.errors.is_default'), 'code' => 'role_is_default'], 409);
        }
        $users = $this->roles->delete($request, $role);

        if ($users > 0) {
            return response()->json([
                'message' => trans_choice('dms.roles.errors.has_users', $users, ['count' => $users]),
                'code' => 'role_has_users',
                'users_count' => $users,
                'users_url' => route('users.index', ['role_id' => $role->id]),
            ], 409);
        }

        return response()->noContent();
    }
}
