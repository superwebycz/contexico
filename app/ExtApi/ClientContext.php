<?php

namespace App\ExtApi;

use App\Http\Middleware\AuthenticateApiClient;
use App\Models\ApiClient;
use App\Models\Module;
use Illuminate\Http\Request;

final class ClientContext
{
    public static function of(Request $request): ApiClient
    {
        $client = $request->attributes->get(AuthenticateApiClient::ATTRIBUTE);

        if (! $client instanceof ApiClient) {
            throw new ExtApiException(401, 'unauthenticated', 'A valid client token is required.');
        }

        return $client;
    }

    public static function module(Request $request): Module
    {
        return self::of($request)->module ?? throw new ExtApiException(401, 'unauthenticated', 'A valid client token is required.');
    }
}
