<?php

namespace App\Http\Controllers\Web;

use App\Documents\TypeAppearance;
use App\Http\Controllers\Controller;
use App\View\Icons;
use Illuminate\Contracts\View\View;

class DocumentTypePageController extends Controller
{
    public function index(): View
    {
        return view('document-types.index');
    }

    public function create(): View
    {
        return view('document-types.form', ['documentTypeId' => null, 'colors' => TypeAppearance::COLORS, 'icons' => Icons::DOCUMENT_TYPE]);
    }

    public function edit(int $documentType): View
    {
        return view('document-types.form', ['documentTypeId' => $documentType, 'colors' => TypeAppearance::COLORS, 'icons' => Icons::DOCUMENT_TYPE]);
    }
}
