<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Settings\AppSettings;
use App\Settings\Locales;
use Illuminate\View\View;

class SettingsPageController extends Controller
{
    public function index(): View
    {
        $locales = array_map(fn (string $code) => ['code' => $code, 'name' => Locales::name($code)], Locales::codes());

        return view('settings.index', ['themes' => AppSettings::THEMES, 'ourCompanyRows' => AppSettings::OUR_COMPANY_ROWS, 'locales' => $locales]);
    }
}
