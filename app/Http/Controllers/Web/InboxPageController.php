<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class InboxPageController extends Controller
{
    public function index(): View
    {
        return view('inbox.index');
    }

    public function show(int $itemId): View
    {
        return view('inbox.show', ['itemId' => $itemId]);
    }

    public function import(): View
    {
        return view('inbox.import');
    }

    public function microsoft(Request $request): Response
    {
        $request->query->replace();
        $request->server->set('QUERY_STRING', '');

        return response()->view('inbox.microsoft', [], 200, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
