<?php

namespace App\Http\Controllers\Ext;

use App\ExtApi\ClientContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $client = ClientContext::of($request);

        return response()->json(['data' => [
            'client_id' => $client->id,
            'module' => ['id' => $client->module?->slug, 'name' => $client->module?->displayName(), 'version' => $client->module?->version],
            'scopes' => $client->scopes,
            'events' => $client->module->granted_events ?? [],
            'api_version' => 'v1',
        ]]);
    }
}
