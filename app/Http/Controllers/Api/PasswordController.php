<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ChangePasswordRequest;
use App\Models\User;
use App\Users\UserAccounts;
use Illuminate\Http\JsonResponse;

class PasswordController extends Controller
{
    public function __construct(private readonly UserAccounts $accounts) {}

    public function update(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $this->accounts->changePassword($request, $user, (string) $request->validated('password'));

        return response()->json(['message' => __('dms.users.password_changed')]);
    }
}
