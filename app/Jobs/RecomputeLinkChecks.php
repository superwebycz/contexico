<?php

namespace App\Jobs;

use App\Documents\DocumentLinks;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * The checks of every active link after Naše firma changed (milestone 19, part A4): the counterparty depends on our
 * company, so DocumentLinks compares all links again from the stored identifiers and the metadata (no text is read),
 * with one audit event for the run. Dispatched after the commit of the setting; unique only until it starts, so a
 * change during a run queues one more run with the current setting. A run writes only rows that change, so a run that
 * failed half way is tried again and brings every link to the current setting.
 */
class RecomputeLinkChecks implements ShouldBeUniqueUntilProcessing, ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    public int $tries = 3;

    public int $timeout = 3600;

    public int $uniqueFor = 3600;

    public function uniqueId(): string
    {
        return 'all';
    }

    public function handle(DocumentLinks $links): void
    {
        $links->recomputeChecks();
    }
}
