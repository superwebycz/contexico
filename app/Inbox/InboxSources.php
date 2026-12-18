<?php

namespace App\Inbox;

use App\Models\MailAccount;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the inbox is in operation (milestone 30, T15, R1): the watched folder is switched on, or at least one mailbox
 * of the import from email is. InboxConfig::enabled() keeps meaning the folder alone; an installation with email only
 * runs without INBOX_PATH.
 */
class InboxSources
{
    /**
     * Receives the configuration of the watched folder.
     */
    public function __construct(private readonly InboxConfig $config) {}

    /**
     * The folder is switched on, or a mailbox is.
     */
    public function active(): bool
    {
        return $this->config->enabled() || $this->enabledMailboxes() > 0;
    }

    /**
     * The number of switched-on mailboxes that are not deleted; 0 before the migration of milestone 30.
     */
    public function enabledMailboxes(): int
    {
        return Schema::hasTable('mail_accounts') ? MailAccount::query()->enabled()->count() : 0;
    }
}
