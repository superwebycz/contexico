<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

/**
 * The register of counterparties and the page of one (milestone 22, part B): shells that load everything from
 * /api/counterparties (P-1). The id of a page is checked only for its form (an id the API would not take answers 404
 * here as well); whether the counterparty exists and the user sees it is the answer of the API.
 */
class CounterpartyPageController extends Controller
{
    public function index(): View
    {
        return view('counterparties.index');
    }

    public function show(string $counterpartyId): View
    {
        $id = filter_var($counterpartyId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        return view('counterparties.show', ['counterpartyId' => $id]);
    }
}
