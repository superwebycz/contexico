<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\View\View;

class ClassificationPageController extends Controller
{
    public function index(): View
    {
        return view('classification.index');
    }
}
