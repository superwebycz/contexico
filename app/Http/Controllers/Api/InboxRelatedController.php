<?php

namespace App\Http\Controllers\Api;

use App\Documents\DocumentLinks;
use App\Documents\ModuleReferences;
use App\Extraction\InboxTextProcessor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\FieldSuggestionsRequest;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * Příchozí, "Po zatřídění se propojí s:" (milestone 18): what filing the item as the chosen type would link,
 * informative only; the item's text through InboxTextProcessor (P-20), the documents through DocumentLinks and
 * DocumentAccess::listedFor of the filing user. Nothing is stored and the workflow is unchanged. Milestone 19 (part B2):
 * the mentions of other documents without a number that active modules found, with their possible candidates.
 */
class InboxRelatedController extends Controller
{
    public function __construct(private readonly DocumentLinks $links, private readonly InboxTextProcessor $texts, private readonly ModuleReferences $moduleReferences) {}

    public function show(FieldSuggestionsRequest $request, InboxItem $inboxItem): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $type = DocumentType::query()->findOrFail($request->integer('document_type_id'));
        $text = $this->texts->text($inboxItem);

        return response()->json(['data' => [
            'document_type_id' => $type->id,
            'related' => $this->links->preview($user, $text, $type, $this->moduleReferences->forPreview($inboxItem, $type->id)),
            'hints' => $this->links->hintsPreview($user, $text, $this->moduleReferences->relationsForPreview($inboxItem, $type->id)),
        ]]);
    }
}
