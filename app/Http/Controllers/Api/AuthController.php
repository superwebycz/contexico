<?php

namespace App\Http\Controllers\Api;

use App\Documents\Counterparties;
use App\Documents\DocumentFilterLibrary;
use App\Enums\InboxItemStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\LoginRequest;
use App\Http\Resources\UserResource;
use App\MailImport\MailboxHealth;
use App\Models\InboxItem;
use App\Models\User;
use App\Modules\ModuleCapabilities;
use App\Settings\AppSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::where('email', $request->validated('email'))->first();

        if (! $user || ! Hash::check($request->validated('password'), $user->password)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        if (! $user->active) {
            return response()->json(['message' => __('dms.auth.deactivated'), 'code' => 'account_deactivated'], 403);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();

            return response()->json(['user' => new UserResource($user)]);
        }

        $token = $user->createToken($request->validated('device_name') ?? 'api')->plainTextToken;

        return response()->json([
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => new UserResource($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'Logged out.']);
    }

    /**
     * The current user; meta.inbox_new feeds the navigation badge so pages need no extra throttled request.
     * meta.reports_available (administrator only, milestone 20): a module offers reports — no question to the module.
     * meta.filter_assistant (every user, milestone 23): a module offers the filter assistant with the switch on; one pass
     * over the active modules for both, none while the module system is off.
     * meta.mailboxes_failing (administrator only, milestone 33, T14): how many switched-on mailboxes do not fetch and
     * the name of the first, for the card of the dashboard.
     */
    public function me(Request $request, AppSettings $settings, Counterparties $counterparties, DocumentFilterLibrary $filters, MailboxHealth $mailboxes): UserResource
    {
        $user = $request->user();
        $new = $user instanceof User && ($user->isAdmin() || $user->role->can_process_inbox) ? InboxItem::query()->visibleTo($user)->where('status', InboxItemStatus::New->value)->count() : 0;

        $admin = $user instanceof User && $user->isAdmin();
        $available = ModuleCapabilities::available($admin ? [ModuleCapabilities::REPORTS, ModuleCapabilities::FILTER_ASSISTANT, ModuleCapabilities::DOCUMENT_ASSISTANT] : [ModuleCapabilities::FILTER_ASSISTANT, ModuleCapabilities::DOCUMENT_ASSISTANT]);
        $adminOnly = $admin ? ['reports_available' => $available[ModuleCapabilities::REPORTS], 'mailboxes_failing' => $mailboxes->failing()] : [];

        return (new UserResource($user))->additional(['meta' => ['inbox_new' => $new, 'appearance' => ['theme' => $settings->theme()], ...$adminOnly, 'locale' => App::getLocale(), 'counterparties_available' => $counterparties->available(), 'filter_assistant' => $available[ModuleCapabilities::FILTER_ASSISTANT], 'document_assistant' => $available[ModuleCapabilities::DOCUMENT_ASSISTANT], 'document_filters' => $user instanceof User ? $filters->forUser($user) : []]]);
    }
}
