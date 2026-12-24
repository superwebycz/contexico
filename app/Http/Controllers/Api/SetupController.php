<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SetupRequest;
use App\Http\Resources\UserResource;
use App\Users\UserAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The first setup of a fresh installation. Only the page of this instance may send it (a session, so the CSRF token is
 * checked too): without a session a foreign page open in the same browser could create the administrator.
 */
class SetupController extends Controller
{
    public function store(SetupRequest $request, UserAccounts $accounts): JsonResponse
    {
        if (! $request->hasSession()) {
            return response()->json(['message' => __('dms.setup.browser_only'), 'code' => 'setup_in_browser_only'], 403);
        }

        try {
            $user = $accounts->createFirstAdministrator((string) $request->validated('name'), (string) $request->validated('email'), (string) $request->validated('password'), $request, (string) $request->validated('locale'));
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'already_set_up'], 409);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['user' => new UserResource($user)], 201);
    }
}
