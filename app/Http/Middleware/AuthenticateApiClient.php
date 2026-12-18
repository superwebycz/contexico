<?php

namespace App\Http\Middleware;

use App\Enums\ModuleStatus;
use App\ExtApi\ExtApiException;
use App\Models\ApiClient;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates the external API by a module client token (Bearer ctx_…). User tokens and sessions are never
 * accepted here; the client token is never accepted by the internal API (Sanctum does not know it).
 */
class AuthenticateApiClient
{
    public const ATTRIBUTE = 'api_client';

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();

        if (! str_starts_with($token, 'ctx_')) {
            throw new ExtApiException(401, 'unauthenticated', 'A valid client token is required.');
        }

        $client = ApiClient::query()->with('module')->where('token_hash', hash('sha256', $token))->first();

        if ($client === null || $client->revoked_at !== null || $client->module === null
            || ! in_array($client->module->status, [ModuleStatus::Active, ModuleStatus::NeedsReview, ModuleStatus::Missing], true)) {
            throw new ExtApiException(401, 'unauthenticated', 'A valid client token is required.');
        }

        if ($client->last_used_at === null || $client->last_used_at->lt(Carbon::now()->subMinute())) {
            $client->forceFill(['last_used_at' => Carbon::now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        }

        $request->attributes->set(self::ATTRIBUTE, $client);

        return $next($request);
    }
}
