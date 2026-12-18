<?php

namespace App\Http\Controllers\Api;

use App\Documents\DocumentFilterLibrary;
use App\Documents\DocumentListCriteria;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DocumentFilterRequest;
use App\Http\Requests\Api\ReorderDocumentFiltersRequest;
use App\Models\DocumentFilter;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The personal filters of the Dokumenty list ("Moje filtry", milestone 26): only the own filters of the user, a filter
 * through the {documentFilter} binding of the owner (a foreign and a missing filter answer the same 404). The detail
 * carries the problems of the stored criteria for the user now; opening a filter is the ordinary GET /api/documents with
 * its criteria and the zone of the browser.
 */
class DocumentFilterController extends Controller
{
    public function __construct(private readonly DocumentFilterLibrary $filters) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->filters->forUser($this->owner($request))]);
    }

    public function show(Request $request, DocumentFilter $documentFilter): JsonResponse
    {
        return $this->detail($documentFilter, DocumentListCriteria::problems($documentFilter->criteria, $this->owner($request)));
    }

    /**
     * A new filter; stored criteria have no problem.
     */
    public function store(DocumentFilterRequest $request): JsonResponse
    {
        $filter = $this->filters->create($this->owner($request), (string) $request->validated('name'), $request->criteria(), $request->sort());

        return $this->detail($filter, [])->setStatusCode(201);
    }

    /**
     * New criteria (always with the sort), a new name, or both at once; a filter only renamed keeps its problems.
     */
    public function update(DocumentFilterRequest $request, DocumentFilter $documentFilter): JsonResponse
    {
        $user = $this->owner($request);
        $name = $request->has('name') ? (string) $request->validated('name') : null;
        if ($request->has('criteria')) {
            return $this->detail($this->filters->update($user, $documentFilter, $request->criteria(), $request->sort(), $name), []);
        }
        $filter = $this->filters->rename($user, $documentFilter, (string) $name);

        return $this->detail($filter, DocumentListCriteria::problems($filter->criteria, $user));
    }

    public function destroy(Request $request, DocumentFilter $documentFilter): Response
    {
        $this->filters->delete($this->owner($request), $documentFilter);

        return response()->noContent();
    }

    public function reorder(ReorderDocumentFiltersRequest $request): JsonResponse
    {
        $user = $this->owner($request);
        $this->filters->reorder($user, $request->ids());

        return response()->json(['data' => $this->filters->forUser($user)]);
    }

    private function owner(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /**
     * @param  list<array{key: string, code: string, message: string}>  $problems
     */
    private function detail(DocumentFilter $filter, array $problems): JsonResponse
    {
        return response()->json(['data' => ['id' => $filter->id, 'name' => $filter->name, 'criteria' => $filter->criteria, 'sort' => $filter->sort, 'problems' => $problems]]);
    }
}
