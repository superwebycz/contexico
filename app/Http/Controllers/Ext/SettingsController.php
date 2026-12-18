<?php

namespace App\Http\Controllers\Ext;

use App\ExtApi\ClientContext;
use App\ExtApi\ExtApiException;
use App\Http\Controllers\Controller;
use App\Modules\ModuleSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/ext/v1/settings (milestone 12): the settings the administrator entered for this module, secrets
 * included — only to the module that owns them (its own token, no other scope); a module never gets another
 * module's settings. Not cached by intermediaries.
 */
class SettingsController extends Controller
{
    public function __construct(private readonly ModuleSettings $settings) {}

    public function __invoke(Request $request): JsonResponse
    {
        $module = ClientContext::of($request)->module;
        if ($module === null) {
            throw new ExtApiException(404, 'not_found', 'This client has no module.');
        }

        return response()->json(['data' => ['values' => (object) $this->settings->forModule($module), 'updated_at' => $module->settings_updated_at?->toJSON(), 'secrets_blocked' => ModuleSettings::secretsBlocked($module)]])
            ->header('Cache-Control', 'no-store');
    }
}
