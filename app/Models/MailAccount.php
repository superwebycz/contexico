<?php

namespace App\Models;

use Database\Factories\MailAccountFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * A mailbox the administrator added for the import from email (milestone 30, T2). The secret (a password, an app
 * password, or the refresh token of the sign-in with Microsoft 365 of milestone 33) is stored encrypted with APP_KEY, is
 * hidden from every array and is read only through secretState() and plainSecret() of this model (T3). The first model with soft deletes: a deleted
 * mailbox keeps its row, without the secret, for the labels of its items, the audit and its records (refinement 11).
 *
 * @property int $id
 * @property string $name
 * @property bool $enabled
 * @property string $auth
 * @property string $host
 * @property int $port
 * @property string $encryption
 * @property bool $private_network
 * @property string $username
 * @property string|null $secret
 * @property int $epoch
 * @property string $folder
 * @property string $after_action
 * @property string|null $processed_folder
 * @property Carbon $fetch_from
 * @property Carbon|null $fetch_requested_at
 * @property Carbon|null $last_run_at
 * @property Carbon|null $last_success_at
 * @property Carbon|null $last_error_at
 * @property string|null $last_error
 * @property array<string, int>|null $last_summary
 * @property string|null $notice
 * @property string|null $ms_client_id
 * @property string|null $ms_tenant
 * @property string|null $ms_account
 * @property Carbon|null $ms_connected_at
 * @property int $created_by
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $creator
 */
class MailAccount extends Model
{
    /** @use HasFactory<MailAccountFactory> */
    use HasFactory, SoftDeletes;

    public const AUTH_PASSWORD = 'password';

    public const AUTH_MICROSOFT = 'microsoft';

    public const AUTHS = [self::AUTH_PASSWORD, self::AUTH_MICROSOFT];

    public const ENCRYPTION_SSL = 'ssl';

    public const ENCRYPTION_STARTTLS = 'starttls';

    public const ENCRYPTION_NONE = 'none';

    public const ENCRYPTIONS = [self::ENCRYPTION_SSL, self::ENCRYPTION_STARTTLS, self::ENCRYPTION_NONE];

    public const AFTER_MOVE = 'move';

    public const AFTER_SEEN = 'seen';

    public const AFTER_ACTIONS = [self::AFTER_MOVE, self::AFTER_SEEN];

    public const DEFAULT_FOLDER = 'INBOX';

    public const SECRET_NONE = 'none';

    public const SECRET_SET = 'set';

    public const SECRET_UNREADABLE = 'unreadable';

    public const CONNECTION_NOT_CONNECTED = 'not_connected';

    public const CONNECTION_CONNECTED = 'connected';

    public const CONNECTION_RECONNECT = 'reconnect_required';

    public const RECONNECT_EXPIRED = 'expired';

    public const RECONNECT_UNREADABLE = 'unreadable';

    /**
     * The fixed keys of last_summary (T2): messages that gave at least one item, messages without a usable attachment,
     * new items and failed items of the last run.
     */
    public const SUMMARY_KEYS = ['messages', 'no_attachment', 'items', 'failed'];

    /**
     * Columns are written only by the mailbox services, never mass-assigned from a request.
     *
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * @var list<string>
     */
    protected $hidden = ['secret'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'port' => 'integer',
            'private_network' => 'boolean',
            'secret' => 'encrypted',
            'epoch' => 'integer',
            'fetch_from' => 'date',
            'fetch_requested_at' => 'datetime',
            'last_run_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_error_at' => 'datetime',
            'last_summary' => 'array',
            'ms_connected_at' => 'datetime',
        ];
    }

    /**
     * The administrator who added the mailbox.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The records of the messages taken from the watched folder, kept after the mailbox is deleted.
     *
     * @return HasMany<MailMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(MailMessage::class);
    }

    /**
     * The incoming items that came from this mailbox.
     *
     * @return HasMany<InboxItem, $this>
     */
    public function inboxItems(): HasMany
    {
        return $this->hasMany(InboxItem::class);
    }

    /**
     * Only the mailboxes the administrator switched on.
     *
     * @param  Builder<MailAccount>  $query
     * @return Builder<MailAccount>
     */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('mail_accounts.enabled', true);
    }

    /**
     * The state of the stored secret, from a trial decryption of the stored value (T3): none, set, or unreadable when
     * it cannot be decrypted any more (APP_KEY lost or changed). The value itself never leaves this method, and an
     * unreadable secret never throws, so lists, the detail, the doctor and the status page answer with the state.
     */
    public function secretState(): string
    {
        if ($this->getRawOriginal('secret') === null) {
            return self::SECRET_NONE;
        }

        try {
            $this->decryptStoredSecret();
        } catch (DecryptException) {
            return self::SECRET_UNREADABLE;
        }

        return self::SECRET_SET;
    }

    public function connectionState(): ?string
    {
        if ($this->auth !== self::AUTH_MICROSOFT) {
            return null;
        }

        return match ($this->secretState()) {
            self::SECRET_SET => self::CONNECTION_CONNECTED,
            self::SECRET_UNREADABLE => self::CONNECTION_RECONNECT,
            default => $this->ms_connected_at === null ? self::CONNECTION_NOT_CONNECTED : self::CONNECTION_RECONNECT,
        };
    }

    public function reconnectReason(): ?string
    {
        return match ($this->connectionState()) {
            self::CONNECTION_RECONNECT => $this->secretState() === self::SECRET_UNREADABLE ? self::RECONNECT_UNREADABLE : self::RECONNECT_EXPIRED,
            default => null,
        };
    }

    /**
     * Whether the stored secret has a character outside ASCII (P0-R4), for the hint to a refused login: only yes or no,
     * the secret and any part of it stay in this method. No secret or an unreadable one is no.
     */
    public function secretHasNonAscii(): bool
    {
        $secret = $this->plainSecret();

        return $secret !== null && self::hasNonAscii($secret);
    }

    /**
     * Whether a secret has a character outside ASCII (P0-R4): the stored one through secretHasNonAscii(), the one typed
     * into the form for Test connection directly. Only yes or no.
     */
    public static function hasNonAscii(#[SensitiveParameter] string $secret): bool
    {
        return preg_match('/[\x80-\xFF]/', $secret) === 1;
    }

    /**
     * The stored secret in readable form for a connection, or null when there is none or it is unreadable;
     * secretState() tells the two apart. The result is never logged, audited, cached or returned.
     */
    public function plainSecret(): ?string
    {
        try {
            return $this->decryptStoredSecret();
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * A new secret is compared with the stored one as stored text, never decrypted, so a secret typed again after
     * APP_KEY was lost saves instead of failing on the unreadable old value.
     *
     * @param  string  $key
     */
    public function originalIsEquivalent($key): bool
    {
        if ($key === 'secret') {
            return array_key_exists($key, $this->original) && ($this->attributes[$key] ?? null) === $this->original[$key];
        }

        return parent::originalIsEquivalent($key);
    }

    /**
     * Decrypts the stored value with the encrypter the cast uses; throws DecryptException when it cannot.
     */
    private function decryptStoredSecret(): ?string
    {
        $stored = $this->getRawOriginal('secret');
        if ($stored === null) {
            return null;
        }
        if (! is_string($stored)) {
            throw new DecryptException('The stored secret is not a string.');
        }
        $secret = static::currentEncrypter()->decrypt($stored, false);

        return is_string($secret) ? $secret : throw new DecryptException('The stored secret is not a string.');
    }
}
