<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ListUsersRequest;
use App\Http\Requests\Api\StoreUserRequest;
use App\Http\Requests\Api\UpdateUserRequest;
use App\Http\Resources\AdminUserResource;
use App\Models\User;
use App\Search\TextFolder;
use App\Users\UserAccounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Administration of user accounts. A temporary password is returned only once, in the response that
 * created it, and never cached (P-21).
 */
class UserAdminController extends Controller
{
    public function __construct(private readonly UserAccounts $accounts) {}

    public function index(ListUsersRequest $request): AnonymousResourceCollection
    {
        $q = trim((string) $request->validated('q'));

        $users = User::query()->with('role')
            ->when($q !== '', fn (Builder $query) => $query->whereRaw('(users.name REGEXP ? OR users.email REGEXP ?)', [TextFolder::pattern([$q]), TextFolder::pattern([$q])]))
            ->when($request->filled('role_id'), fn (Builder $query) => $query->where('role_id', (int) $request->validated('role_id')))
            ->when($request->filled('active'), fn (Builder $query) => $query->where('active', $request->validated('active') === '1'))
            ->orderBy('name')->orderBy('id')
            ->paginate((int) ($request->validated('per_page') ?? config('contexico.users.per_page')));

        return AdminUserResource::collection($users);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $created = $this->accounts->create($request, $request->account());

        return (new AdminUserResource($created['user']))
            ->additional(['meta' => ['temporary_password' => $created['temporary_password']]])
            ->response()->setStatusCode(201)->header('Cache-Control', 'no-store');
    }

    public function show(User $user): AdminUserResource
    {
        return new AdminUserResource($user);
    }

    public function update(UpdateUserRequest $request, User $user): AdminUserResource
    {
        return new AdminUserResource($this->accounts->update($request, $user, $request->account()));
    }

    public function impact(User $user): JsonResponse
    {
        return response()->json(['data' => $this->accounts->impact($user)]);
    }

    public function deactivate(Request $request, User $user): AdminUserResource
    {
        return new AdminUserResource($this->accounts->deactivate($request, $user, $this->admin($request)));
    }

    public function reactivate(Request $request, User $user): AdminUserResource
    {
        return new AdminUserResource($this->accounts->reactivate($request, $user));
    }

    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $temporary = $this->accounts->resetPassword($request, $user, $this->admin($request));

        return (new AdminUserResource($user->refresh()))
            ->additional(['meta' => ['temporary_password' => $temporary]])
            ->response()->header('Cache-Control', 'no-store');
    }

    private function admin(Request $request): User
    {
        $admin = $request->user();
        abort_unless($admin instanceof User, 401);

        return $admin;
    }
}
