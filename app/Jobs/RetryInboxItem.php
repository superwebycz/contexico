<?php

namespace App\Jobs;

use App\Enums\InboxItemStatus;
use App\Inbox\InboxImporter;
use App\Inbox\InboxScanner;
use App\Models\InboxItem;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Manual retry of a failed item, run in the queue worker; continues by the crash-recovery rules under the scan lock.
 * When the lock is busy the item stays "importing" and the next scan recovers it.
 */
class RetryInboxItem implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $itemId) {}

    public function handle(InboxImporter $importer): void
    {
        try {
            InboxScanner::lock()->block((int) config('contexico.inbox.retry_lock_wait_seconds'), function () use ($importer) {
                $item = InboxItem::query()->find($this->itemId);

                if ($item?->status === InboxItemStatus::Importing && $item->source_kind === InboxItem::SOURCE_FOLDER) {
                    $importer->resume($item);
                }
            });
        } catch (LockTimeoutException) {
            return;
        }
    }
}
