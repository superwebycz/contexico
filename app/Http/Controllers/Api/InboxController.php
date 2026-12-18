<?php

namespace App\Http\Controllers\Api;

use App\Approvals\ApprovalService;
use App\Audit\AuditLog;
use App\Classification\ExternalSuggestionProvider;
use App\Classification\InboxClassifier;
use App\Documents\AttachmentStore;
use App\Documents\DocumentCreator;
use App\Documents\DocumentLinks;
use App\Documents\ModuleReferences;
use App\Documents\Summary;
use App\Documents\Thumbnails;
use App\Enums\AuditEventType;
use App\Enums\InboxItemStatus;
use App\Extraction\FileTextQueue;
use App\Extraction\InboxTextProcessor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AssignInboxItemRequest;
use App\Http\Requests\Api\ConvertInboxItemRequest;
use App\Http\Requests\Api\ListInboxRequest;
use App\Http\Resources\InboxItemResource;
use App\Jobs\GenerateThumbnail;
use App\Jobs\RetryInboxItem;
use App\Models\Document;
use App\Models\InboxItem;
use App\Models\InboxItemExternalSuggestion;
use App\Models\InboxItemSuggestion;
use App\Models\User;
use App\Storage\DocumentStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InboxController extends Controller
{
    private const RELATIONS = ['assignee:id,name', 'text', 'suggestion.rule:id,name', 'suggestion.documentType:id,name,color,icon', 'suggestion.department:id,name', 'mailAccount:id,name'];

    public function __construct(
        private readonly AuditLog $audit,
        private readonly DocumentStorage $storage,
        private readonly DocumentCreator $creator,
        private readonly AttachmentStore $attachments,
        private readonly FileTextQueue $texts,
        private readonly InboxTextProcessor $inboxTexts,
        private readonly InboxClassifier $classifier,
        private readonly ApprovalService $approvals,
        private readonly ModuleReferences $moduleReferences,
        private readonly DocumentLinks $links,
    ) {}

    public function index(ListInboxRequest $request): AnonymousResourceCollection
    {
        $items = InboxItem::query()
            ->visibleTo($this->user($request))
            ->with(self::RELATIONS)
            ->where('status', $request->status()->value)
            ->when($request->filled('assigned_to'), fn ($query) => $query->where('assigned_to', $request->integer('assigned_to')))
            ->orderByDesc('id')
            ->paginate($request->perPage())
            ->withQueryString();

        return InboxItemResource::collection($items);
    }

    public function show(InboxItem $inboxItem): InboxItemResource
    {
        return new InboxItemResource($inboxItem->load(self::RELATIONS));
    }

    public function file(InboxItem $inboxItem): StreamedResponse
    {
        abort_if($inboxItem->storage_key === null, 404);

        $stream = $this->storage->readStream($inboxItem->storage_key);

        return response()->streamDownload(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, $inboxItem->original_name, [
            'Content-Type' => (string) $inboxItem->mime_type,
            'Content-Length' => (string) $inboxItem->size_bytes,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function assign(AssignInboxItemRequest $request, InboxItem $inboxItem): InboxItemResource
    {
        Gate::authorize('manage', $inboxItem);

        $item = DB::transaction(function () use ($request, $inboxItem) {
            $locked = $this->lockNew($inboxItem);
            $previous = $locked->assigned_to;

            $locked->forceFill(['assigned_to' => $request->userId(), 'assigned_by' => $this->user($request)->id, 'assigned_at' => now()])->save();
            $this->audit->recordInbox($request, AuditEventType::InboxItemAssigned, $locked, ['assigned_to' => $request->userId(), 'previous_assigned_to' => $previous]);

            return $locked;
        });

        return new InboxItemResource($item->load(self::RELATIONS));
    }

    public function convert(ConvertInboxItemRequest $request, InboxItem $inboxItem): JsonResponse
    {
        $user = $this->user($request);
        $suggestionCounts = $this->suggestionCounts($inboxItem, $request);

        [$item, $file, $copied] = DB::transaction(function () use ($request, $inboxItem, $user, $suggestionCounts) {
            $locked = $this->lockNew($inboxItem);
            abort_unless($user->can('convert', $locked), 403, 'This action is unauthorized.');
            abort_if($locked->storage_key === null || $locked->sha256 === null || $locked->size_bytes === null, 409, 'The incoming item has no file.');

            $created = $this->creator->create($request, $user, $request->documentType(), $request->integer('department_id'), (string) $request->validated('name'), $request->metadata(), summary: $request->summary());
            $document = Document::query()->lockForUpdate()->findOrFail($created->id);
            $file = $this->attachments->attach($document, ['storage_key' => $locked->storage_key, 'sha256' => $locked->sha256, 'size' => $locked->size_bytes], $locked->original_name, (string) $locked->mime_type, $user->id);

            $this->audit->record($request, AuditEventType::FileUploaded, $document, [
                'file_id' => $file->id,
                'original_name' => $file->original_name,
                'mime_type' => $file->mime_type,
                'size' => $file->size,
                'inbox_item_id' => $locked->id,
            ]);

            $locked->forceFill(['status' => InboxItemStatus::Converted, 'document_id' => $document->id, 'converted_by' => $user->id, 'converted_at' => now()])->save();
            $copied = $this->inboxTexts->copyTo($locked, $file);
            $this->inboxTexts->remove($locked);
            $references = $this->moduleReferences->copy($locked, $file, $document->document_type_id);
            $hints = $this->links->copyHints($locked, $file, $document->document_type_id);
            $this->audit->recordInbox($request, AuditEventType::InboxItemConverted, $locked, ['document_id' => $document->id, ...$suggestionCounts,
                ...(array_sum($references) > 0 ? $references : []), ...(array_sum($hints) > 0 ? $hints : [])]);
            InboxItemExternalSuggestion::query()->where('inbox_item_id', $locked->id)->delete();

            if ($request->boolean('submit')) {
                abort_unless($user->can('submit', $document), 403, 'This action is unauthorized.');
                $this->approvals->submit($request, $document, $user);
            }

            return [$locked, $file, $copied];
        });

        if (! $copied) {
            rescue(fn () => $this->texts->enqueue($file));
        } elseif (Thumbnails::enabled()) {
            rescue(fn () => GenerateThumbnail::dispatch(GenerateThumbnail::FILE, $file->id));
        }

        return (new InboxItemResource($item->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    public function discard(Request $request, InboxItem $inboxItem): InboxItemResource
    {
        Gate::authorize('manage', $inboxItem);

        $item = DB::transaction(function () use ($request, $inboxItem) {
            $locked = $this->lockNew($inboxItem);
            $locked->forceFill(['status' => InboxItemStatus::Discarded])->save();
            $this->inboxTexts->remove($locked);
            $this->audit->recordInbox($request, AuditEventType::InboxItemDiscarded, $locked);
            InboxItemExternalSuggestion::query()->where('inbox_item_id', $locked->id)->delete();

            return $locked;
        });

        return new InboxItemResource($item->load(self::RELATIONS));
    }

    public function retry(Request $request, InboxItem $inboxItem): JsonResponse
    {
        Gate::authorize('manage', $inboxItem);

        $item = DB::transaction(function () use ($request, $inboxItem) {
            $locked = InboxItem::query()->lockForUpdate()->findOrFail($inboxItem->id);
            abort_if($locked->source_kind !== InboxItem::SOURCE_FOLDER, 409, 'An item from email is taken again only when the message is sent again.');
            abort_unless($locked->status === InboxItemStatus::Failed && $locked->error_code?->isRetryable() === true, 409, 'Only items that failed with a retryable error can be retried.');

            $locked->forceFill(['status' => InboxItemStatus::Importing, 'attempts' => 0, 'error_code' => null])->save();
            $this->audit->recordInbox($request, AuditEventType::InboxItemRetryRequested, $locked);

            return $locked;
        });

        RetryInboxItem::dispatch($item->id);

        return (new InboxItemResource($item->load(self::RELATIONS)))->response()->setStatusCode(202);
    }

    /**
     * What the person did with the suggestion: only the rule id and counts are audited, never values.
     *
     * @return array{rule_id: int|null, suggested_fields: int, accepted_fields: int, changed_fields: int, summary: string}
     */
    private function suggestionCounts(InboxItem $item, ConvertInboxItemRequest $request): array
    {
        $suggested = $this->classifier->fields($item, $request->documentType());
        $metadata = $request->metadata();
        $accepted = 0;

        foreach ($suggested as $key => $field) {
            $value = $metadata[$key] ?? null;
            $wanted = $field['value'];

            if (is_array($wanted) && is_array($value)) {
                $same = (float) $wanted['value'] === (float) ($value['value'] ?? null) && ($wanted['currency'] === null || $wanted['currency'] === ($value['currency'] ?? null));
            } else {
                $same = is_scalar($value) && is_scalar($wanted) && (string) $value === (string) $wanted;
            }

            $accepted += $same ? 1 : 0;
        }

        return [
            'rule_id' => InboxItemSuggestion::query()->where('inbox_item_id', $item->id)->value('rule_id'),
            'suggested_fields' => count($suggested),
            'accepted_fields' => $accepted,
            'changed_fields' => count($suggested) - $accepted,
            'summary' => self::summaryOutcome(ExternalSuggestionProvider::summary($item)['text'] ?? null, Summary::clean($request->summary())),
        ];
    }

    /**
     * What happened to the module's summary: none suggested, accepted as is, changed, removed — or written by the person.
     */
    private static function summaryOutcome(?string $suggested, ?string $saved): string
    {
        return match (true) {
            $suggested === null => $saved === null ? 'none' : 'written',
            $saved === null => 'removed',
            $saved === $suggested => 'accepted',
            default => 'changed',
        };
    }

    private function lockNew(InboxItem $item): InboxItem
    {
        $locked = InboxItem::query()->lockForUpdate()->findOrFail($item->id);
        abort_unless($locked->status === InboxItemStatus::New, 409, 'Only new incoming items can be changed.');

        return $locked;
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
