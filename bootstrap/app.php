<?php

use App\Documents\DocumentBatchException;
use App\ExtApi\ExtApiErrors;
use App\ExtApi\ExtApiException;
use App\Http\Middleware\AuthenticateApiClient;
use App\Http\Middleware\EnsureAccountUsable;
use App\Http\Middleware\EnsureCanProcessInbox;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\FirstSetup;
use App\Http\Middleware\RequireClientScope;
use App\Http\Middleware\ResolveClientDocument;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetRequestLocale;
use App\Settings\Locales;
use App\Storage\StoredFileMissing;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->append(SecurityHeaders::class);
        $middleware->web(append: SetRequestLocale::class);
        $middleware->api(append: SetRequestLocale::class);
        $middleware->encryptCookies(except: [Locales::COOKIE]);
        $middleware->trimStrings(except: ['secret']);
        $middleware->alias(['admin' => EnsureUserIsAdmin::class, 'account' => EnsureAccountUsable::class, 'ext.client' => AuthenticateApiClient::class, 'ext.scope' => RequireClientScope::class, 'ext.own-document' => ResolveClientDocument::class, 'inbox' => EnsureCanProcessInbox::class, 'first-setup' => FirstSetup::class]);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureUserIsAdmin::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureCanProcessInbox::class);
        $middleware->prependToPriorityList(before: EnsureUserIsAdmin::class, prepend: EnsureAccountUsable::class);
        $middleware->appendToPriorityList(after: AuthenticatesRequests::class, append: SetRequestLocale::class);
        $middleware->redirectUsersTo('/dashboard');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(ExtApiException::class);
        $exceptions->dontReport(StoredFileMissing::class);
        $exceptions->dontReport(DocumentBatchException::class);
        $exceptions->render(fn (Throwable $e, Request $request) => $request->is('api/ext/*') ? ExtApiErrors::render($e) : null);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
