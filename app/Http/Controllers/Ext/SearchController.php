<?php

namespace App\Http\Controllers\Ext;

use App\ExtApi\Cursor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ext\ClientSearchRequest;
use App\Search\DocumentSearch;
use App\Search\SearchHit;
use Illuminate\Http\JsonResponse;

/**
 * Fulltext search of the whole system for modules (search:read), the same engine as the web search.
 */
class SearchController extends Controller
{
    public function __construct(private readonly DocumentSearch $search) {}

    public function __invoke(ClientSearchRequest $request): JsonResponse
    {
        $limit = (int) ($request->validated('limit') ?? config('contexico.ext_api.page_default'));
        $page = Cursor::decode($request->validated('cursor')) ?? 1;
        $result = $this->search->paginate(null, $request->searchQuery(), $request->filters(), $limit, $page);

        return response()->json([
            'data' => collect($result->items())->map(fn (SearchHit $hit) => [
                'id' => $hit->document->id,
                'name' => $hit->document->name,
                'status' => $hit->document->status,
                'document_type' => ['id' => $hit->document->type->id, 'name' => $hit->document->type->name],
                'department' => ['id' => $hit->document->department->id, 'name' => $hit->document->department->name],
                'matched_in' => $hit->matchedIn,
                'snippet' => $hit->snippet,
            ])->values(),
            'next_cursor' => $result->hasMorePages() ? Cursor::encode($page + 1) : null,
        ]);
    }
}
