<?php

namespace App\Http\Controllers\Api;

use App\Documents\CompanyIdentifiers;
use App\Documents\Counterparties;
use App\Documents\CounterpartyException;
use App\Documents\DocumentLinks;
use App\Http\Controllers\Controller;
use App\Models\Counterparty;
use App\Models\User;
use App\Search\DocumentSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The register of counterparties (milestone 22, part A6): the list, the page of a counterparty and its name for whoever
 * sees it, the merge and the identifiers for the administrator (routes under /api/admin, P-10). {counterparty} is read
 * through Counterparties::visibleFor (no implicit binding): a hidden counterparty answers 404 exactly like a missing one
 * and a merged id gives its target when the user sees the target. Reads and names go to Counterparties; a merge and a
 * change of identifiers go through DocumentLinks, which also rechecks the links of the documents concerned (P-26) and
 * tells whether that went to the queue (meta.queued). A refusal answers {error: {code, message}} with its status,
 * taken also with the id of the counterparty holding the identifier, so the screen can offer a merge.
 */
class CounterpartyController extends Controller
{
    public function __construct(private readonly Counterparties $counterparties, private readonly DocumentLinks $links) {}

    /**
     * The register: by name (unnamed last), then id, per_page at most Counterparties::MAX_PER_PAGE; empty while Naše
     * firma is empty (meta.our_company_missing). Only the administrator asks for those without documents.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        /** @var array{q?: string|null, page?: int|string|null, per_page?: int|string|null} $data */
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.Counterparties::MAX_PER_PAGE],
            'without_documents' => ['nullable', 'boolean'],
        ], [], $this->fields());

        try {
            $page = $this->counterparties->listFor($user, $data['q'] ?? null, (int) ($data['per_page'] ?? Counterparties::PER_PAGE),
                $request->boolean('without_documents'), isset($data['page']) ? (int) $data['page'] : null);
        } catch (CounterpartyException $refusal) {
            return $this->refused($refusal);
        }

        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
                'our_company_missing' => $this->counterparties->ourCompanyMissing()],
        ]);
    }

    public function show(Request $request, string $counterparty): JsonResponse
    {
        $user = $this->user($request);
        $id = self::id($counterparty);

        return $this->answer($user, $this->visible($user, $id), $id);
    }

    /**
     * Names the counterparty: an unnamed one or one with only a name a document proposed (confirmed by the same name)
     * anyone who sees it, a name of a person or the system only the administrator (403 before the name is checked).
     */
    public function update(Request $request, string $counterparty): JsonResponse
    {
        $user = $this->user($request);
        $id = self::id($counterparty);
        $found = $this->visible($user, $id);
        if ($found->name !== null && ! $found->nameProposed() && ! $user->isAdmin()) {
            return $this->refused(new CounterpartyException('not_allowed', 403));
        }
        /** @var array{name: string} $data */
        $data = $request->validate(['name' => ['required', 'string', 'max:'.Counterparty::MAX]], [], $this->fields());

        try {
            $named = $this->counterparties->name($request, $user, $found, $data['name']);
        } catch (CounterpartyException $refusal) {
            return $this->refused($refusal);
        }

        return $this->answer($user, $named, $id);
    }

    /**
     * Merges the counterparty into into_id (irreversible). Neither side may be merged already, a merged id included
     * (merged: the screen shows a page that is out of date), and the target must exist (not_found); the answer is the
     * page of the target.
     */
    public function merge(Request $request, string $counterparty): JsonResponse
    {
        $user = $this->user($request);
        $id = self::id($counterparty);
        $source = $this->visible($user, $id);
        /** @var array{into_id: int|string} $data */
        $data = $request->validate(['into_id' => ['required', 'integer', 'min:1']], [], $this->fields());
        $intoId = (int) $data['into_id'];
        $target = $this->counterparties->visibleFor($user, $intoId);

        try {
            if ($target === null) {
                throw new CounterpartyException('not_found');
            }
            if ($source->id !== $id || $target->id !== $intoId) {
                throw new CounterpartyException('merged');
            }
            $done = $this->links->mergeCounterparties($request, $user, $source, $target);
        } catch (CounterpartyException $refusal) {
            return $this->refused($refusal);
        }

        return $this->answer($user, $this->visible($user, $target->id), $id, ['queued' => $done['queued']]);
    }

    /**
     * Adds an identifier (company or vat, normalized as the reader does) to the counterparty; 201 with its page.
     */
    public function addIdentifier(Request $request, string $counterparty): JsonResponse
    {
        $user = $this->user($request);
        $id = self::id($counterparty);
        $found = $this->visible($user, $id);
        /** @var array{kind: string, value: string} $data */
        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in([CompanyIdentifiers::COMPANY, CompanyIdentifiers::VAT])],
            'value' => ['required', 'string', 'max:40'],
        ], [], $this->fields());

        try {
            $done = $this->links->addCounterpartyIdentifier($request, $user, $found, $data['kind'], $data['value']);
        } catch (CounterpartyException $refusal) {
            return $this->refused($refusal);
        }

        return $this->answer($user, $this->visible($user, $found->id), $id, ['queued' => $done['queued']], 201);
    }

    /**
     * Removes an identifier of the counterparty (404 for an identifier it does not hold, like a missing one). Its
     * documents with automatic rows are synchronized again, so a counterparty that keeps nothing then (no document, no
     * name, no identifier of a person, no remembered name) goes as an orphan of the synchronization: data is null.
     */
    public function removeIdentifier(Request $request, string $counterparty, string $identifier): JsonResponse
    {
        $user = $this->user($request);
        $id = self::id($counterparty);
        $found = $this->visible($user, $id);
        $identifierId = self::id($identifier);

        try {
            $done = $this->links->removeCounterpartyIdentifier($request, $user, $found, $identifierId);
        } catch (CounterpartyException $refusal) {
            return $this->refused($refusal);
        }
        $kept = $this->counterparties->visibleFor($user, $found->id);

        return $kept === null ? response()->json(['data' => null, 'meta' => ['requested_id' => $id, 'queued' => $done['queued']]])
            : $this->answer($user, $kept, $id, ['queued' => $done['queued']]);
    }

    /**
     * The page of the counterparty with its other names (approved remembered names, from DocumentLinks, P-26) and the
     * id the request asked for (a merged one differs from data.id).
     *
     * @param  array<string, mixed>  $meta
     */
    private function answer(User $user, Counterparty $counterparty, int $requestedId, array $meta = [], int $status = 200): JsonResponse
    {
        $detail = $this->counterparties->detailFor($user, $counterparty);

        return response()->json(['data' => [
            'id' => $detail['id'],
            'name' => $detail['name'],
            'name_proposed' => $detail['name_proposed'],
            'identifiers' => $detail['identifiers'],
            'other_names' => $this->links->otherNames($detail['id']),
            'documents_count' => $detail['documents_count'],
            'by_type' => $detail['by_type'],
            'can_name' => $detail['can_name'],
            'can_rename' => $detail['can_rename'],
            'can_manage' => $detail['can_manage'],
        ], 'meta' => ['requested_id' => $requestedId, ...$meta]], $status);
    }

    /**
     * The id of the route (digits only, whereNumber), or 404 like a missing one when it is no id at all (0, a leading
     * zero, beyond the range of an integer).
     */
    private static function id(string $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        return $id;
    }

    /**
     * The counterparty of the id the user sees (a merged one as its visible target), or 404 like a missing one.
     */
    private function visible(User $user, int $id): Counterparty
    {
        return $this->counterparties->visibleFor($user, $id) ?? abort(404);
    }

    /**
     * A refusal of Counterparties: 404 exactly like a missing counterparty, otherwise its code and message with its
     * status (taken with the counterparty holding the identifier, when it is another one).
     */
    private function refused(CounterpartyException $refusal): JsonResponse
    {
        abort_if($refusal->status === 404, 404);
        $error = ['code' => $refusal->errorCode, 'message' => __('dms.counterparties.errors.'.$refusal->errorCode, $refusal->errorCode === 'query_too_short' ? ['min' => DocumentSearch::minTokenSize()] : [])];
        if ($refusal->counterpartyId !== null) {
            $error['counterparty_id'] = $refusal->counterpartyId;
        }

        return response()->json(['error' => $error], $refusal->status);
    }

    /**
     * @return array<string, string>
     */
    private function fields(): array
    {
        return array_map(fn (string $field) => __('dms.counterparties.fields.'.$field), ['name' => 'name', 'into_id' => 'into_id', 'kind' => 'kind', 'value' => 'value', 'without_documents' => 'without_documents']);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
