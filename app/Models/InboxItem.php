<?php

namespace App\Models;

use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * An incoming file taken over from the watched folder or, since milestone 30, from an attachment of a message of a
 * mailbox (source_kind), waiting to be filed as a document.
 *
 * @property int $id
 * @property InboxItemStatus $status
 * @property string $original_name
 * @property string $source_name
 * @property string $source_fingerprint
 * @property string|null $archive_kind
 * @property string|null $archive_path
 * @property string|null $mime_type
 * @property string|null $thumbnail
 * @property int|null $size_bytes
 * @property string|null $sha256
 * @property string|null $storage_key
 * @property InboxError|null $error_code
 * @property int $attempts
 * @property int|null $assigned_to
 * @property int|null $assigned_by
 * @property Carbon|null $assigned_at
 * @property int|null $document_id
 * @property int|null $converted_by
 * @property Carbon|null $converted_at
 * @property int|null $duplicate_of_item_id
 * @property Carbon|null $imported_at
 * @property string $source_kind
 * @property int|null $mail_account_id
 * @property int|null $mail_message_id
 * @property string|null $mail_from_address
 * @property string|null $mail_from_name
 * @property string|null $mail_forwarded_by
 * @property string|null $mail_subject
 * @property Carbon|null $mail_date
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $assignee
 * @property-read InboxItemText|null $text
 * @property-read InboxItemSuggestion|null $suggestion
 * @property-read MailAccount|null $mailAccount
 * @property-read MailMessage|null $mailMessage
 */
class InboxItem extends Model
{
    public const ARCHIVE_PROCESSED = 'processed';

    public const ARCHIVE_REJECTED = 'rejected';

    /**
     * The source of an item (milestone 30, T2): the watched folder, or an attachment of a message of a mailbox.
     */
    public const SOURCE_FOLDER = 'folder';

    public const SOURCE_MAIL = 'mail';

    /**
     * Columns are written only by the inbox services, never mass-assigned from a request.
     *
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * @var list<string>
     */
    protected $hidden = ['source_name', 'source_fingerprint', 'archive_kind', 'archive_path', 'storage_key', 'mail_from_address', 'mail_from_name', 'mail_forwarded_by', 'mail_subject'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InboxItemStatus::class,
            'error_code' => InboxError::class,
            'size_bytes' => 'integer',
            'attempts' => 'integer',
            'assigned_at' => 'datetime',
            'converted_at' => 'datetime',
            'imported_at' => 'datetime',
            'mail_date' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * The mailbox an item from email came from, also when the mailbox was deleted, so the label and the detail keep
     * its name (milestone 30, T2).
     *
     * @return BelongsTo<MailAccount, $this>
     */
    public function mailAccount(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class)->withTrashed();
    }

    /**
     * The record of the message an item from email came from.
     *
     * @return BelongsTo<MailMessage, $this>
     */
    public function mailMessage(): BelongsTo
    {
        return $this->belongsTo(MailMessage::class);
    }

    /**
     * Where the item came from, for the administration (milestone 30, T13, refinement 14): the watched folder, or a
     * mailbox with the sender and the subject of the message the attachment lay in and the name of the mailbox, also
     * of a deleted one. Personal data of third persons: only for who sees the item, never for modules or the audit.
     *
     * @return array{kind: string, from?: array{address: string|null, name: string|null}, subject?: string|null, mailbox?: array{id: int, name: string}|null}
     */
    public function sourceDetails(): array
    {
        if ($this->source_kind !== self::SOURCE_MAIL) {
            return ['kind' => self::SOURCE_FOLDER];
        }
        $mailbox = $this->mailAccount;

        return [
            'kind' => self::SOURCE_MAIL,
            'from' => ['address' => $this->mail_from_address, 'name' => $this->mail_from_name],
            'subject' => $this->mail_subject,
            'mailbox' => $mailbox === null ? null : ['id' => $mailbox->id, 'name' => $mailbox->name],
        ];
    }

    /**
     * Status of the extracted text, without the text itself.
     *
     * @return HasOne<InboxItemText, $this>
     */
    public function text(): HasOne
    {
        return $this->hasOne(InboxItemText::class)->select(['id', 'inbox_item_id', 'status', 'error_code']);
    }

    /**
     * @return HasOne<InboxItemSuggestion, $this>
     */
    public function suggestion(): HasOne
    {
        return $this->hasOne(InboxItemSuggestion::class);
    }

    /**
     * Admin sees every item, a user only the items assigned to them; others get 404.
     *
     * @param  Builder<InboxItem>  $query
     * @return Builder<InboxItem>
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        return $user->isAdmin() ? $query : $query->where('inbox_items.assigned_to', $user->id);
    }

    public function isAssignedTo(User $user): bool
    {
        return $this->assigned_to === $user->id;
    }
}
