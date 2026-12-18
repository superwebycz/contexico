<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdateSettingsRequest;
use App\Models\User;
use App\Settings\AppSettings;
use App\Settings\Locales;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;

class SettingsController extends Controller
{
    public function __construct(private readonly AppSettings $settings) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => Arr::undot($this->settings->all()), 'meta' => ['install_locale' => Locales::installLocale()]]);
    }

    public function update(UpdateSettingsRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        if ($request->has('four_eyes')) {
            $this->settings->set($request, $user, AppSettings::FOUR_EYES, (bool) $request->validated('four_eyes'));
        }
        if ($request->has('appearance')) {
            $this->settings->set($request, $user, AppSettings::THEME, (string) $request->validated('appearance.theme'));
        }
        if ($request->has(AppSettings::OUR_COMPANY)) {
            $this->settings->set($request, $user, AppSettings::OUR_COMPANY, (array) $request->validated(AppSettings::OUR_COMPANY));
        }
        if ($request->has(AppSettings::DEFAULT_LOCALE)) {
            $locale = $request->validated(AppSettings::DEFAULT_LOCALE);
            $this->settings->set($request, $user, AppSettings::DEFAULT_LOCALE, is_string($locale) ? $locale : null);
        }

        return $this->show();
    }
}
