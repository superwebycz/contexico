<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Settings\AppSettings;
use App\Settings\Locales;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * The language of the request (milestone 21), decided in one place: the external API of modules gets the default
 * language of the instance; everybody else gets the own choice of the user, else the language of the cookie, else
 * the default language of the instance. The language of the browser is never read. In the priority list right after
 * the authentication, so a token has its language before the account check, the limits and the model bindings.
 */
class SetRequestLocale
{
    public function __construct(private readonly AppSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $install = Locales::normalized(App::getLocale());
        $request->attributes->set(Locales::INSTALL_ATTRIBUTE, $install);

        App::setLocale($this->resolve($request, $install));

        return $next($request);
    }

    /**
     * Restores the language of the installation: setLocale also writes config('app.locale'), so the next request of
     * a test or a long-running process would start in the language of this one. The instance of the middleware here
     * is a new one, so the language comes from the request.
     */
    public function terminate(Request $request, Response $response): void
    {
        $install = Locales::supported($request->attributes->get(Locales::INSTALL_ATTRIBUTE));
        if ($install !== null) {
            App::setLocale($install);
        }
    }

    private function resolve(Request $request, string $install): string
    {
        if (! $request->is('api/ext/*')) {
            $user = $request->user();
            $chosen = Locales::supported($user instanceof User ? $user->locale : null) ?? Locales::supported($request->cookie(Locales::COOKIE));
            if ($chosen !== null) {
                return $chosen;
            }
        }

        return $this->settings->presentation($request)['default_locale'] ?? $install;
    }
}
