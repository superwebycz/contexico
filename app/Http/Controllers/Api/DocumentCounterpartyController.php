<?php

namespace App\Http\Controllers\Api;

use App\Documents\Counterparties;
use App\Documents\CounterpartyException;
use App\Documents\DocumentLinks;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The counterparties of a document (milestone 22, part A5): what the detail shows and the manual choice. The document
 * comes through the route binding (DocumentAccess::visibleTo, P-14); the order of the answers is 404 for the document,
 * 403 (DocumentPolicy::counterparty), 409 (switch off, Naše firma missing), then 422 for the chosen counterparties.
 * The choice is written by DocumentLinks (Counterparties, then the checks of the links); the document itself is never
 * saved, its metadata, updated_at, version and state stay.
 */
class DocumentCounterpartyController extends Controller
{
    public function __construct(private readonly Counterparties $counterparties, private readonly DocumentLinks $links) {}

    public function show(Request $request, Document $document): JsonResponse
    {
        return $this->answer($this->user($request), $document);
    }

    public function update(Request $request, Document $document): JsonResponse
    {
        $user = $this->user($request);
        abort_unless($user->can('counterparty', $document), 403);
        try {
            $this->counterparties->guard($document);
        } catch (CounterpartyException $refusal) {
            return $this->refused($refusal);
        }

        /** @var array{counterparty_ids: list<int|string>} $data */
        $data = Validator::make($request->all(), [
            'counterparty_ids' => ['present', 'array', 'max:'.Counterparties::MAX_CHOSEN],
            'counterparty_ids.*' => ['integer', 'min:1', 'distinct'],
        ])->validate();
        $ids = array_values(array_map('intval', $data['counterparty_ids']));

        try {
            if ($ids === []) {
                $this->links->restoreCounterparties($request, $document);
            } else {
                $this->links->chooseCounterparties($request, $user, $document, $ids);
            }
        } catch (CounterpartyException $refusal) {
            if ($refusal->status === 409) {
                return $this->refused($refusal);
            }
            throw ValidationException::withMessages(['counterparty_ids' => __('dms.document_counterparty.errors.'.$refusal->errorCode)]);
        }

        return $this->answer($user, $document->fresh() ?? $document);
    }

    private function answer(User $user, Document $document): JsonResponse
    {
        return response()->json(['data' => [...$this->counterparties->ofDocument($user, $document), 'can_change' => $user->can('counterparty', $document)]]);
    }

    private function refused(CounterpartyException $refusal): JsonResponse
    {
        return response()->json(['error' => ['code' => $refusal->errorCode, 'message' => __('dms.document_counterparty.errors.'.$refusal->errorCode)]], $refusal->status);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
