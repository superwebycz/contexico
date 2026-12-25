<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CurrencyResource;
use App\Models\Currency;
use App\Settings\AppSettings;
use App\Settings\Locales;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CurrencyController extends Controller
{
    public function index(Request $request, AppSettings $settings): AnonymousResourceCollection
    {
        $default = Locales::format('currency', $settings->presentation($request)['default_locale'] ?? Locales::installLocale());

        return CurrencyResource::collection(Currency::query()->where('active', true)->orderByRaw('code = ? DESC', [$default])->orderBy('position')->get());
    }
}
