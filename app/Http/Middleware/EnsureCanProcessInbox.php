<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Příchozí (milestone 14): only the administrator and the roles that process incoming items. An incoming
 * file has no type yet, so the role's types cannot decide; checked before the item is looked up, so the
 * answer never reveals whether an item exists.
 */
class EnsureCanProcessInbox
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User && ($user->isAdmin() || $user->role->can_process_inbox), 403, 'This action is unauthorized.');

        return $next($request);
    }
}
