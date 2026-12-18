<?php

namespace App\Http\Controllers\Api;

use App\Documents\Counterparties;
use App\Documents\DocumentAssistantScope;
use App\Documents\DocumentCreator;
use App\Documents\DocumentLinks;
use App\Documents\DocumentListCriteria;
use App\Documents\DocumentUpdater;
use App\Documents\ListStatementCap;
use App\Documents\Summary;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ListDocumentsRequest;
use App\Http\Requests\Api\StoreDocumentRequest;
use App\Http\Requests\Api\UpdateDocumentRequest;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
use App\Models\User;
use App\Search\DocumentSearch;
use App\Search\LinkedSearch;
use App\Search\SearchFilters;
use App\Search\SearchHit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class DocumentController extends Controller
{
    private const RELATIONS = ['type:id,name,code,active,color,icon', 'department:id,name,active', 'author:id,name'];

    private const FIRST_FILE = 'firstFile:document_files.id,document_files.document_id,original_name,mime_type,thumbnail';

    public function __construct(private readonly DocumentCreator $creator, private readonly DocumentUpdater $updater, private readonly DocumentLinks $links, private readonly Counterparties $counterparties, private readonly ListStatementCap $cap, private readonly LinkedSearch $search, private readonly DocumentAssistantScope $assistant) {}

    public function index(ListDocumentsRequest $request): AnonymousResourceCollection
    {
        [$column, $direction] = $request->sort();

        $user = $this->user($request);
        $criteria = DocumentListCriteria::fromParams($request->filters(), $user, $request->filled('tz') ? $request->string('tz')->toString() : null);
        $page = function () use ($criteria, $request, $user, $column, $direction): array {
            if ($criteria->text() !== null) {
                return $this->searchPage($request, $user, $criteria, $request->filled('sort') ? [$column, $direction] : null);
            }
            $documents = $criteria->query()
                ->with([...self::RELATIONS, self::FIRST_FILE])
                ->orderBy($column, $direction)
                ->orderBy('id', $direction)
                ->paginate($request->perPage())
                ->withQueryString();

            return [$this->summarized($request, $user, $documents), null];
        };

        [$documents, $search] = $criteria->hasFieldFilters() ? $this->cap->run($page) : $page();
        $collection = DocumentResource::collection($documents);

        return $search === null ? $collection : $collection->additional($search);
    }

    public function store(StoreDocumentRequest $request): JsonResponse
    {
        $document = $this->creator->create($request, $this->user($request), $request->documentType(), $request->integer('department_id'), (string) $request->validated('name'), $request->metadata(), summary: $request->summary());

        return $this->detail($request, $document->load([...self::RELATIONS, 'activeFiles']))->response()->setStatusCode(201);
    }

    public function show(Request $request, Document $document): DocumentResource
    {
        return $this->detail($request, $document->load([...self::RELATIONS, 'activeFiles']));
    }

    public function update(UpdateDocumentRequest $request, Document $document): DocumentResource
    {
        $this->updater->update($request, $document, (string) $request->validated('name'), $request->integer('department_id'), $request->metadata(), summary: $request->summary());

        return $this->detail($request, $document->refresh()->load([...self::RELATIONS, 'activeFiles']));
    }

    /**
     * PUT /api/documents/{document}/summary (milestone 25, decision 1A): the administrator or the author saves the summary,
     * or clears it with an empty one, in every state of the document; nothing else of the document changes.
     */
    public function summary(Request $request, Document $document): DocumentResource
    {
        abort_unless($this->user($request)->can('summary', $document), 403);
        /** @var array{summary: string|null} $data */
        $data = $request->validate(['summary' => ['present', 'nullable', 'string', 'max:'.Summary::MAX]]);
        $this->updater->updateSummary($request, $document, $data['summary']);

        return $this->detail($request, $document->refresh()->load([...self::RELATIONS, 'activeFiles']));
    }

    /**
     * One document with what its detail shows besides the list row: the document assistant (milestone 25) when a module
     * offers it. Rows of the list never compute it.
     */
    private function detail(Request $request, Document $document): DocumentResource
    {
        return (new DocumentResource($document))->withAssistant($this->assistant->state($this->user($request), $document));
    }

    /**
     * A page of the list with a searched text (milestone 24): the hits of the search within the criteria of the list,
     * best first unless the user chose an order, as rows of the list (the same relations and extras) with where the
     * text was found and the snippet; besides the page what the Search page showed (the blocks Propojené s and Nalezeno
     * přes souvislost, the chips and offers of type words). A text with nothing to search answers 422 like the search.
     *
     * @param  array{0: string, 1: 'asc'|'desc'}|null  $order
     * @return array{0: LengthAwarePaginator<int, Document>, 1: array<string, mixed>}
     *
     * @throws ValidationException
     */
    private function searchPage(ListDocumentsRequest $request, User $user, DocumentListCriteria $criteria, ?array $order): array
    {
        $params = $criteria->toParams();
        $text = (string) $criteria->text();
        $hard = isset($params['related_to']) ? $this->links->openable($user, (int) $params['related_to']) : null;
        $soft = $criteria->contextDocument() === null ? null : $this->links->openable($user, $criteria->contextDocument());
        $type = isset($params['document_type_id']) ? (int) $params['document_type_id'] : null;
        $readsTypes = ! $criteria->literal() && $type === null && $hard === null && ! str_contains($text, '"');
        $result = $this->search->hasSomethingToSearch($user, $text, $readsTypes, $criteria->contextDocument() !== null, $criteria)
            ? $this->search->run($user, $text, $hard, $soft, new SearchFilters($type, criteria: $criteria, order: $order), $request->perPage(), max(1, $request->integer('page', 1)), true,
                $criteria->literal(), $criteria->onlyType())
            : null;
        if ($result === null) {
            throw ValidationException::withMessages(['q' => __('dms.search.errors.no_usable_term', ['min' => DocumentSearch::minTokenSize()])]);
        }

        $hits = $result['hits'];
        $documents = array_map(fn (SearchHit $hit) => $hit->document, $hits->items());
        foreach ($hits->items() as $hit) {
            $hit->document->setAttribute('matched_in', $hit->matchedIn);
            $hit->document->setAttribute('snippet', $hit->snippet);
        }
        $page = (new LengthAwarePaginator($documents, $hits->total(), $hits->perPage(), $hits->currentPage(), ['path' => LengthAwarePaginator::resolveCurrentPath()]))->withQueryString();

        return [$this->summarized($request, $user, $page), [
            'linked' => $result['linked'], 'context' => $result['context'], 'context_needed' => $result['context_needed'], 'searched_text' => $result['searched_text'],
            'type_chips' => $result['type_chips'], 'type_offers' => $result['type_offers'], 'found_through' => $result['found_through'],
        ]];
    }

    /**
     * The extras of a page of the list the request asks for (with): the related documents and the business partners.
     *
     * @param  LengthAwarePaginator<int, Document>  $documents
     * @return LengthAwarePaginator<int, Document>
     */
    private function summarized(ListDocumentsRequest $request, User $user, LengthAwarePaginator $documents): LengthAwarePaginator
    {
        if ($request->includes('related')) {
            $summaries = $this->links->summaries($user, array_values(array_map(fn (Document $document) => $document->id, $documents->items())));
            foreach ($documents->items() as $document) {
                $document->setAttribute('related_summary', $summaries[$document->id] ?? []);
            }
        }
        if ($request->includes('counterparty')) {
            $parties = $this->counterparties->forDocuments($user, array_values(array_map(fn (Document $document) => $document->id, $documents->items())));
            foreach ($documents->items() as $document) {
                $document->setAttribute('counterparty_summary', $parties[$document->id] ?? []);
            }
        }

        return $documents;
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
