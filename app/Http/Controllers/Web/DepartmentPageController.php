<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

class DepartmentPageController extends Controller
{
    public function index(): View
    {
        return view('departments.index');
    }
}
