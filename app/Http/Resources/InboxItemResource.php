<?php

namespace App\Http\Resources;

use App\Classification\ExternalSuggestionProvider;
use App\Classification\InboxClassifier;
use App\Documents\Thumbnails;
use App\Enums\InboxItemStatus;
use App\Models\InboxItem;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * Never exposes archive paths, the source name on disk or the storage key; original_name is user content.
 *
 * @mixin InboxItem
 */
class InboxItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $admin = $user instanceof User && $user->isAdmin();
        $new = $this->status === InboxItemStatus::New;

        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'original_name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'size' => $this->size_bytes,
            'error_code' => $this->error_code?->value,
            'attempts' => $this->attempts,
            'assigned_to' => $this->assignee === null ? null : ['id' => $this->assignee->id, 'name' => $this->assignee->name],
            'assigned_at' => $this->assigned_at,
            'document_id' => $this->document_id,
            'converted_at' => $this->converted_at,
            'duplicate_of_item_id' => $this->duplicate_of_item_id,
            'has_file' => $this->storage_key !== null,
            'has_thumbnail' => Thumbnails::enabled() && $this->thumbnail !== null,
            'text_status' => $this->text?->status->value,
            'suggestion' => ! InboxClassifier::enabled() || $this->suggestion === null ? null : [
                'status' => $this->suggestion->status->value,
                'rule_name' => $this->suggestion->rule?->name,
                'module_name' => ExternalSuggestionProvider::moduleName($this->suggestion->provider),
                'module_note' => ExternalSuggestionProvider::moduleNote($this->resource, $this->suggestion->provider, $user instanceof User ? $user : null),
                'summary' => ExternalSuggestionProvider::summary($this->resource),
                'document_type' => $this->suggestion->documentType === null ? null : ['id' => $this->suggestion->documentType->id, 'name' => $this->suggestion->documentType->name, 'color' => $this->suggestion->documentType->color, 'icon' => $this->suggestion->documentType->icon],
                'department' => $this->suggestion->department === null ? null : ['id' => $this->suggestion->department->id, 'name' => $this->suggestion->department->name],
            ],
            'imported_at' => $this->imported_at,
            'created_at' => $this->created_at,
            'source' => $this->source(),
            'permissions' => [
                'convert' => $new && $user instanceof User && $user->can('convert', $this->resource),
                'assign' => $new && $admin,
                'discard' => $new && $admin,
                'retry' => $admin && $this->status === InboxItemStatus::Failed && $this->error_code?->isRetryable() === true && $this->source_kind === InboxItem::SOURCE_FOLDER,
            ],
        ];
    }

    /**
     * Where the item came from (milestone 30, T13): the watched folder (also an upload), or a mailbox with the sender
     * and the subject of the message the attachment lay in, its date, who forwarded it (refinement 7) and the mailbox,
     * also a deleted one. Personal data of third persons for whoever sees the item (refinement 6); modules get only the
     * kind (P-22).
     *
     * @return array{kind: string, from?: array{address: string|null, name: string|null}, subject?: string|null, date?: string|null, forwarded_by?: string|null, mailbox?: array{id: int, name: string}|null}
     */
    private function source(): array
    {
        if ($this->source_kind !== InboxItem::SOURCE_MAIL) {
            return ['kind' => InboxItem::SOURCE_FOLDER];
        }

        $mailbox = $this->mail_account_id === null ? null : $this->mailAccount;

        return [
            'kind' => InboxItem::SOURCE_MAIL,
            'from' => ['address' => $this->mail_from_address, 'name' => $this->mail_from_name],
            'subject' => $this->mail_subject,
            'date' => $this->mail_date === null ? null : Carbon::parse($this->mail_date)->toJSON(),
            'forwarded_by' => $this->mail_forwarded_by,
            'mailbox' => $mailbox === null ? null : ['id' => $mailbox->id, 'name' => $mailbox->name],
        ];
    }
}
