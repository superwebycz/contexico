<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserSummaryResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class UserController extends Controller
{
    /**
     * Users to pick in forms: only active ones. With include_inactive=1 also deactivated users (marked), for
     * showing names on existing records. Never e-mails (P-21 / M8).
     */
    public function index(Request $request): AnonymousResourceCollection|JsonResponse
    {
        $request->validate(['include_inactive' => ['nullable', 'in:0,1']]);

        if ($request->input('include_inactive') === '1') {
            return response()->json(['data' => User::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'active'])
                ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'active' => $user->active])->values()]);
        }

        return UserSummaryResource::collection(User::query()->where('active', true)->orderBy('name')->orderBy('id')->get(['id', 'name']));
    }
}
