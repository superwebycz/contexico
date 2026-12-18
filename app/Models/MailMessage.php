<?php

namespace App\Models;

use Database\Factories\MailMessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The record of one message of a watched folder (milestone 30, T2 and T6), keyed by mailbox, epoch, folder,
 * UIDVALIDITY and UID, so every message is taken over once, also after an outage. The SHA-256 of the normalized
 * Message-ID recognizes a message again after the server renumbered the folder, the folder changed or the mailbox was
 * pointed at another account. Records are never deleted by the application.
 *
 * @property int $id
 * @property int $mail_account_id
 * @property int $epoch
 * @property string $folder
 * @property int $uidvalidity
 * @property int $uid
 * @property string|null $message_id_hash
 * @property string $outcome
 * @property int $items
 * @property string $action
 * @property int $attempts
 * @property Carbon|null $received_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read MailAccount|null $mailAccount
 */
class MailMessage extends Model
{
    /** @use HasFactory<MailMessageFactory> */
    use HasFactory;

    public const OUTCOME_PROCESSING = 'processing';

    public const OUTCOME_IMPORTED = 'imported';

    public const OUTCOME_FAILED = 'failed';

    public const OUTCOME_NO_ATTACHMENT = 'no_attachment';

    /**
     * A message that was not read to the end and can no longer be (renumbered folder, another folder, another account,
     * a message gone from the server, a deleted mailbox); its items that were being taken over failed as message_gone
     * (T6).
     */
    public const OUTCOME_GONE = 'gone';

    /**
     * The outcomes of a message that is done: its UID is left out of the next runs (T6). A message being processed
     * is taken again, and a gone one never counts as taken over.
     */
    public const FINAL_OUTCOMES = [self::OUTCOME_IMPORTED, self::OUTCOME_FAILED, self::OUTCOME_NO_ATTACHMENT];

    public const ACTION_NONE = 'none';

    public const ACTION_DONE = 'done';

    public const ACTION_FAILED = 'failed';

    /**
     * The action of the mailbox is not to be done: no usable attachment, a message recognized by its Message-ID, a
     * closed message, or a changed UIDVALIDITY, folder or account (T2, T8).
     */
    public const ACTION_SKIPPED = 'skipped';

    /**
     * Columns are written only by the fetch of the mailbox, never mass-assigned from a request.
     *
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'epoch' => 'integer',
            'uidvalidity' => 'integer',
            'uid' => 'integer',
            'items' => 'integer',
            'attempts' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    /**
     * The mailbox of the record, also when it was deleted.
     *
     * @return BelongsTo<MailAccount, $this>
     */
    public function mailAccount(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class)->withTrashed();
    }

    /**
     * The incoming items the message gave.
     *
     * @return HasMany<InboxItem, $this>
     */
    public function inboxItems(): HasMany
    {
        return $this->hasMany(InboxItem::class);
    }
}
