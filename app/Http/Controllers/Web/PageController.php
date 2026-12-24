<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

class PageController extends Controller
{
    public function login(): View
    {
        return view('login');
    }

    public function setup(): View
    {
        return view('setup');
    }

    public function logout(): View
    {
        return view('logout');
    }

    public function password(): View
    {
        return view('password');
    }

    public function users(): View
    {
        return view('users.index');
    }

    public function roles(): View
    {
        return view('roles.index');
    }

    public function audit(): View
    {
        return view('audit.index');
    }

    public function modules(): View
    {
        return view('modules.index');
    }

    public function reports(): View
    {
        return view('reports.index');
    }

    public function systemStatus(): View
    {
        return view('system.index');
    }

    public function dashboard(): View
    {
        return view('dashboard');
    }
}
