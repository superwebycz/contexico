<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditLog;
use App\Classification\ExternalSuggestionProvider;
use App\Classification\InboxClassifier;
use App\Enums\AuditEventType;
use App\Enums\ExtractionStatus;
use App\Enums\InboxItemStatus;
use App\Extraction\InboxTextProcessor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\FieldSuggestionsRequest;
use App\Jobs\ClassifyInboxItem;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\InboxItemSuggestion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class InboxSuggestionController extends Controller
{
    public function __construct(private readonly InboxClassifier $classifier, private readonly InboxTextProcessor $texts, private readonly AuditLog $audit) {}

    /**
     * The stored suggestion; reading it never computes anything.
     */
    public function show(InboxItem $inboxItem): JsonResponse
    {
        if (! InboxClassifier::enabled()) {
            return response()->json(['data' => null]);
        }

        $suggestion = InboxItemSuggestion::query()->with(['rule:id,name', 'documentType:id,name', 'department:id,name', 'assignedUser:id,name'])->where('inbox_item_id', $inboxItem->id)->first();

        return response()->json(['data' => self::summary($suggestion)]);
    }

    public function fields(FieldSuggestionsRequest $request, InboxItem $inboxItem): JsonResponse
    {
        $type = DocumentType::query()->findOrFail($request->integer('document_type_id'));

        return response()->json(['data' => [
            'document_type_id' => $type->id,
            'fields' => collect($this->classifier->fields($inboxItem, $type))->map(fn (array $f) => ['value' => $f['value'], 'evidence' => $f['evidence'], 'rule_id' => $f['rule_id'], 'module_name' => ExternalSuggestionProvider::moduleName($f['provider'] ?? null), 'confidence' => $f['confidence'] ?? null])->all(),
        ]]);
    }

    public function reclassify(Request $request, InboxItem $inboxItem): JsonResponse
    {
        Gate::authorize('manage', $inboxItem);
        abort_unless($inboxItem->status === InboxItemStatus::New, 409, 'Only new incoming items can be classified.');

        $this->audit->recordInbox($request, AuditEventType::InboxItemReclassifyRequested, $inboxItem);

        if ($this->texts->status($inboxItem) === null) {
            $this->texts->enqueue($inboxItem, false);
        } else {
            ClassifyInboxItem::dispatch($inboxItem->id, false);
        }

        return response()->json(['data' => ['item_id' => $inboxItem->id, 'text_status' => $this->texts->status($inboxItem)->value ?? ExtractionStatus::Pending->value]], 202);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function summary(?InboxItemSuggestion $suggestion): ?array
    {
        return $suggestion === null ? null : [
            'status' => $suggestion->status->value,
            'provider' => $suggestion->provider,
            'rule' => $suggestion->rule === null ? null : ['id' => $suggestion->rule->id, 'name' => $suggestion->rule->name],
            'document_type' => $suggestion->documentType === null ? null : ['id' => $suggestion->documentType->id, 'name' => $suggestion->documentType->name],
            'department' => $suggestion->department === null ? null : ['id' => $suggestion->department->id, 'name' => $suggestion->department->name],
            'assigned_user' => $suggestion->assignedUser === null ? null : ['id' => $suggestion->assignedUser->id, 'name' => $suggestion->assignedUser->name],
            'computed_at' => $suggestion->computed_at,
        ];
    }
}
