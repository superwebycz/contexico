<?php

namespace App\Http\Controllers\Api;

use App\Documents\DocumentLinks;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SearchRequest;
use App\Http\Resources\SearchHitResource;
use App\Models\User;
use App\Search\DocumentSearch;
use App\Search\LinkedSearch;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * Search of the application (milestones 5, 7, 16, 18, 19): full text, dates, and document numbers with their linked
 * documents; type words read as a filter and documents found through a link only when the Search page asks for them
 * (type_words, literal; only_type applies an offered type like a chip). A hard context (related_to, Najít
 * související) the user may not open answers 404 like a missing document; a soft context (context_document, the search
 * field in the header of a detail) is simply not used.
 */
class SearchController extends Controller
{
    public function __construct(private readonly LinkedSearch $search, private readonly DocumentLinks $links) {}

    public function __invoke(SearchRequest $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $hard = $request->filled('related_to') ? $this->links->openable($user, $request->integer('related_to')) : null;
        abort_if($request->filled('related_to') && $hard === null, 404);
        $soft = $request->filled('context_document') ? $this->links->openable($user, $request->integer('context_document')) : null;

        $result = $this->search->run($user, (string) $request->input('q', ''), $hard, $soft, $request->filters(), $request->perPage(), $request->page(), $request->boolean('type_words'), $request->boolean('literal'),
            $request->filled('only_type') ? $request->integer('only_type') : null);
        if ($result === null) {
            throw ValidationException::withMessages(['q' => __('dms.search.errors.no_usable_term', ['min' => DocumentSearch::minTokenSize()])]);
        }

        return SearchHitResource::collection($result['hits']->withQueryString())
            ->additional(['linked' => $result['linked'], 'context' => $result['context'], 'context_needed' => $result['context_needed'], 'searched_text' => $result['searched_text'],
                'type_chips' => $result['type_chips'], 'type_offers' => $result['type_offers'], 'found_through' => $result['found_through']]);
    }
}
