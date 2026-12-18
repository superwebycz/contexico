<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checked on every request, not only at sign-in: a deactivated account loses an open session or token at
 * once, and an account with a temporary password may only change it, sign out and read /api/me.
 */
class EnsureAccountUsable
{
    private const ALLOWED_WITH_TEMPORARY_PASSWORD = ['api/me', 'api/me/password', 'api/me/locale', 'api/logout', 'password', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        if (! $user->active) {
            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return $request->expectsJson() || $request->is('api/*')
                ? response()->json(['message' => __('dms.auth.deactivated'), 'code' => 'account_deactivated'], 401)
                : redirect()->route('login');
        }

        if ($user->must_change_password && ! $request->is(...self::ALLOWED_WITH_TEMPORARY_PASSWORD)) {
            return $request->expectsJson() || $request->is('api/*')
                ? response()->json(['message' => __('dms.auth.password_change_required'), 'code' => 'password_change_required'], 403)
                : redirect()->route('password.edit');
        }

        return $next($request);
    }
}
