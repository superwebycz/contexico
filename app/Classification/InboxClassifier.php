<?php

namespace App\Classification;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Enums\InboxItemStatus;
use App\Enums\SuggestionStatus;
use App\Extraction\InboxTextProcessor;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\InboxItemSuggestion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Computes and stores the classification suggestion of an incoming item. A suggestion is only a
 * suggestion: it never creates a document. An assignment from a rule is made only right after the
 * take-over and only when the item is not assigned yet; a manual assignment is never overwritten.
 */
class InboxClassifier
{
    public function __construct(
        private readonly SuggestionService $suggestions,
        private readonly InboxTextProcessor $texts,
        private readonly AuditLog $audit,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('contexico.classification.enabled');
    }

    public function classify(InboxItem $item, bool $allowAssign = false): ?InboxItemSuggestion
    {
        if (! self::enabled()) {
            return null;
        }

        try {
            $suggestion = $this->suggestions->classification($item, $this->texts->text($item));
        } catch (Throwable $e) {
            Log::warning('Classification failed', ['item_id' => $item->id, 'exception' => $e::class]);
            $suggestion = null;
        }

        return DB::transaction(function () use ($item, $suggestion, $allowAssign) {
            $locked = InboxItem::query()->lockForUpdate()->findOrFail($item->id);
            $stored = InboxItemSuggestion::query()->firstOrNew(['inbox_item_id' => $locked->id]);
            $stored->forceFill([
                'inbox_item_id' => $locked->id,
                'status' => $suggestion === null ? SuggestionStatus::None : SuggestionStatus::Suggested,
                'provider' => $suggestion?->provider,
                'rule_id' => $suggestion?->ruleId,
                'document_type_id' => $suggestion?->documentTypeId,
                'department_id' => $suggestion?->departmentId,
                'assigned_user_id' => $suggestion?->assignedUserId,
                'computed_at' => Carbon::now(),
            ])->save();

            if ($suggestion !== null) {
                $this->audit->recordInbox(null, AuditEventType::InboxItemSuggested, $locked, ['rule_id' => $suggestion->ruleId, 'document_type_id' => $suggestion->documentTypeId, 'provider' => $suggestion->provider]);
            }

            if ($allowAssign && $suggestion?->assignedUserId !== null && $locked->status === InboxItemStatus::New && $locked->assigned_to === null) {
                $locked->forceFill(['assigned_to' => $suggestion->assignedUserId, 'assigned_by' => null, 'assigned_at' => Carbon::now()])->save();
                $this->audit->recordInbox(null, AuditEventType::InboxItemAssigned, $locked, ['assigned_to' => $suggestion->assignedUserId, 'previous_assigned_to' => null, 'rule_id' => $suggestion->ruleId]);
            }

            return $stored;
        });
    }

    /**
     * Field values for the chosen type, computed on request from the text of the item (never stored).
     *
     * @return array<string, array{value: mixed, rule_id: int|null, evidence: string, provider: string}>
     */
    public function fields(InboxItem $item, DocumentType $type): array
    {
        if (! self::enabled()) {
            return [];
        }

        return $this->suggestions->fields($item, $this->texts->text($item), $type);
    }
}
