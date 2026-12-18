<?php

namespace App\Http\Middleware;

use App\ExtApi\ExtApiException;
use App\Models\ApiClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireClientScope
{
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $client = $request->attributes->get(AuthenticateApiClient::ATTRIBUTE);

        if (! $client instanceof ApiClient || ! $client->allows($scope)) {
            throw new ExtApiException(403, 'scope_missing', "The client lacks the scope $scope.");
        }

        return $next($request);
    }
}
