<?php

namespace App\Http\Controllers\Api;

use App\Documents\DocumentLinks;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ProposeRememberedNameRequest;
use App\Http\Requests\Api\StoreRememberedNameRequest;
use App\Models\Document;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Remembered names of counterparties (milestone 19, part B3). An author proposes a name at the offer the answer of
 * Propojit gave: the other document must be one the user may open with an active link the user added (404 otherwise,
 * like a missing one), the user must still be allowed to link the two (403), then the offer and the name are checked
 * (422): the document has no counterparty, the other one has the counterparty of one company, never ours, and the text
 * of the document contains the name. Only an administrator lists, adds (approved at once), approves and deletes names;
 * approving or deleting recomputes the documents whose text contains the name. Everything through DocumentLinks (P-26).
 */
class RememberedNameController extends Controller
{
    public function __construct(private readonly DocumentLinks $links) {}

    public function propose(ProposeRememberedNameRequest $request, Document $document): JsonResponse
    {
        $user = $this->user($request);
        $other = $this->links->openable($user, $request->integer('document_id'));
        abort_if($other === null || ! $this->links->linkAddedBy($user, $document, $other), 404);
        abort_unless($this->links->mayLink($user, $document, $other), 403);
        $offer = $this->links->rememberOffer($user, $document, $other);
        if ($offer === null) {
            throw ValidationException::withMessages(['document_id' => __('dms.settings.remembered_names.errors.no_offer')]);
        }
        $name = $request->string('name')->toString();
        $problem = $this->links->nameProblem($name, $document);
        if ($problem !== null) {
            throw ValidationException::withMessages(['name' => __('dms.settings.remembered_names.errors.'.$problem)]);
        }

        $remembered = $this->links->proposeName($request, $user, $document, $offer, $name);
        if ($remembered === null) {
            throw ValidationException::withMessages(['name' => __('dms.settings.remembered_names.errors.taken')]);
        }

        return response()->json(['data' => ['id' => $remembered->id, 'name' => $remembered->name, 'identifiers' => $remembered->givenIdentifiers(), 'approved' => false]], 201);
    }

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->links->rememberedNames()]);
    }

    public function store(StoreRememberedNameRequest $request): JsonResponse
    {
        $remembered = $this->links->createName($request, $this->user($request), $request->string('name')->toString(), $request->ico(), $request->dic());
        if ($remembered === null) {
            throw ValidationException::withMessages(['name' => __('dms.settings.remembered_names.errors.taken')]);
        }

        return response()->json(['data' => $this->links->rememberedNames()], 201);
    }

    public function approve(Request $request, int $rememberedName): JsonResponse
    {
        $name = $this->links->rememberedName($rememberedName);
        abort_if($name === null, 404);
        if ($this->links->nameIsOurs($name)) {
            throw ValidationException::withMessages(['name' => __('dms.settings.remembered_names.errors.ours')]);
        }
        $this->links->approveName($request, $this->user($request), $name);

        return $this->index();
    }

    public function destroy(Request $request, int $rememberedName): JsonResponse
    {
        $name = $this->links->rememberedName($rememberedName);
        abort_if($name === null, 404);
        $this->links->deleteName($request, $this->user($request), $name);

        return $this->index();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
