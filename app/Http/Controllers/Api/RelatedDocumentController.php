<?php

namespace App\Http\Controllers\Api;

use App\Documents\DocumentLinks;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\HintCandidateRequest;
use App\Http\Requests\Api\StoreRelatedDocumentRequest;
use App\Models\Document;
use App\Models\DocumentRelationHint;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Související doklady of a document (milestone 18): the links and cited numbers the user may see, and links added,
 * removed or kept by people. Both documents come through DocumentAccess::visibleTo (the {document} and
 * {relatedDocument} bindings, the body through DocumentLinks::openable), so a document the user may not open
 * answers 404 like a missing one; 403 only when the user sees both but may not change the link. Milestone 19: the
 * counterparty the document itself gives, and for the administrator whether Naše firma is still to be filled in; a
 * link added at a cited number keeps it as its basis once the core checked it (422 otherwise, after 404 and 403); an
 * automatic link waiting for review because of another counterparty is kept by its own action. Part B2: the hints of
 * modules with their candidates for the user; Propojit and Není to ono act on a hint bound to the document (a hint of
 * another document answers 404 like a missing one, before the input is checked) and on a candidate the core computes
 * again for the user (404 otherwise), then 403 like a link added by hand. Part B3: the answer of Propojit (by hand or at a
 * hint) offers the person who added the link to remember the name of the counterparty (remember, null when there is no
 * offer); nothing is stored for it.
 */
class RelatedDocumentController extends Controller
{
    public function __construct(private readonly DocumentLinks $links) {}

    public function index(Request $request, Document $document): JsonResponse
    {
        return $this->related($this->user($request), $document);
    }

    public function store(StoreRelatedDocumentRequest $request, Document $document): JsonResponse
    {
        $user = $this->user($request);
        $other = $this->links->openable($user, $request->integer('document_id'));
        abort_if($other === null, 404);
        if ($other->id === $document->id) {
            throw ValidationException::withMessages(['document_id' => __('dms.related.errors.self')]);
        }
        abort_unless($this->links->mayLink($user, $document, $other), 403);
        $basis = null;
        if ($request->filled('reference')) {
            $basis = $this->links->referenceBasis($document, $other, $request->string('reference')->toString());
            if ($basis === null) {
                throw ValidationException::withMessages(['reference' => __('dms.related.errors.reference')]);
            }
        }

        $this->links->link($request, $user, $document, $other, $basis);

        return $this->related($user, $document, 201, $this->links->rememberOffer($user, $document, $other));
    }

    public function destroy(Request $request, Document $document, Document $relatedDocument): JsonResponse
    {
        $user = $this->user($request);
        abort_if($this->links->activeLink($document, $relatedDocument) === null, 404);
        abort_unless($this->links->mayLink($user, $document, $relatedDocument), 403);

        $this->links->remove($request, $user, $document, $relatedDocument);

        return $this->related($user, $document);
    }

    public function confirm(Request $request, Document $document, Document $relatedDocument): JsonResponse
    {
        $user = $this->user($request);
        $link = $this->links->activeLink($document, $relatedDocument);
        abort_if($link === null || ! $this->links->needsReviewFor($user, $link, $document, $relatedDocument), 404);
        abort_unless($this->links->mayLink($user, $document, $relatedDocument), 403);

        $this->links->confirm($request, $user, $document, $relatedDocument);

        return $this->related($user, $document);
    }

    public function keepCounterparty(Request $request, Document $document, Document $relatedDocument): JsonResponse
    {
        $user = $this->user($request);
        $link = $this->links->activeLink($document, $relatedDocument);
        abort_if($link === null || ! $this->links->counterpartyReview($link), 404);
        abort_unless($this->links->mayLink($user, $document, $relatedDocument), 403);

        $this->links->keepCounterparty($request, $user, $document, $relatedDocument);

        return $this->related($user, $document);
    }

    public function linkHint(HintCandidateRequest $request, Document $document, int $hint): JsonResponse
    {
        $user = $this->user($request);
        [$found, $candidate] = $this->hintCandidate($request, $user, $document, $hint);

        $this->links->linkFromHint($request, $user, $document, $candidate, $found);

        return $this->related($user, $document, 201, $this->links->rememberOffer($user, $document, $candidate));
    }

    public function rejectHint(HintCandidateRequest $request, Document $document, int $hint): JsonResponse
    {
        $user = $this->user($request);
        [$found, $candidate] = $this->hintCandidate($request, $user, $document, $hint);

        $this->links->rejectHintCandidate($request, $user, $document, $candidate, $found);

        return $this->related($user, $document);
    }

    /**
     * The hint of the document and the candidate of the request, only when the detail offers it to the user now (404
     * otherwise), and only to who may link the two documents (403).
     *
     * @return array{0: DocumentRelationHint, 1: Document}
     */
    private function hintCandidate(HintCandidateRequest $request, User $user, Document $document, int $hintId): array
    {
        $hint = $this->links->shownHint($user, $document, $hintId);
        $candidate = $this->links->openable($user, $request->integer('document_id'));
        abort_if($hint === null || $candidate === null || ! $this->links->isHintCandidate($user, $document, $hint, $candidate), 404);
        abort_unless($this->links->mayLink($user, $document, $candidate), 403);

        return [$hint, $candidate];
    }

    /**
     * @param  array{document_id: int, identifiers: list<array{kind: string, value: string}>}|false|null  $remember  the offer of part B3 (null: none), only in the answer of Propojit
     */
    private function related(User $user, Document $document, int $status = 200, array|false|null $remember = false): JsonResponse
    {
        return response()->json(['data' => [
            ...$this->links->relatedFor($user, $document),
            'hints' => $this->links->hintsFor($user, $document),
            'can_link' => $this->links->mayLinkFrom($user, $document),
            'linking_enabled' => $this->links->settingsFor($document->document_type_id) !== null,
            'counterparty' => $this->links->counterparty($document),
            'our_company_missing' => $this->links->ourCompanyMissing($user, $document),
            ...($remember === false ? [] : ['remember' => $remember]),
        ]], $status);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
