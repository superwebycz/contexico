<?php

namespace App\Http\Middleware;

use App\Users\UserAccounts;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While nobody has an account, the sign-in page leads to the first setup (/setup); once the first administrator exists,
 * the setup is closed for good: the page leads to the sign-in page and the API refuses.
 */
class FirstSetup
{
    public function __construct(private readonly UserAccounts $accounts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $open = $this->accounts->noneExist();

        if ($request->is('api/*')) {
            return $open ? $next($request) : response()->json(['message' => __('dms.setup.done'), 'code' => 'already_set_up'], 409);
        }
        if ($request->routeIs('setup')) {
            return $open ? $next($request) : redirect()->route('login');
        }

        return $open ? redirect()->route('setup') : $next($request);
    }
}
