<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The old Search page (milestone 24): searching moved into the Dokumenty list, so an address /search?… (a bookmark, a
 * link) goes to the list with everything the page read from its address; anything else (type_words, which the page
 * only sent, per_page, unknown parameters) is left out.
 */
class SearchPageController extends Controller
{
    /**
     * The parameters of the old page that the list reads, in this order.
     */
    public const KEPT = ['q', 'document_type_id', 'department_id', 'status', 'literal', 'only_type', 'context_document', 'related_to', 'page'];

    public function index(Request $request): RedirectResponse
    {
        $kept = [];
        foreach (self::KEPT as $key) {
            $value = $request->query($key);
            if (is_string($value) && trim($value) !== '') {
                $kept[$key] = $value;
            }
        }

        return redirect()->to(route('documents.index').($kept === [] ? '' : '?'.http_build_query($kept, '', '&', PHP_QUERY_RFC3986)));
    }
}
