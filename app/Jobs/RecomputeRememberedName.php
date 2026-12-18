<?php

namespace App\Jobs;

use App\Documents\DocumentLinks;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * After a remembered name was approved, created or deleted (milestone 19, part B3): recomputes only the documents whose
 * text contains the name (found as a phrase in the full text when the change was made) through
 * DocumentLinks::refreshMany — their identifiers, links and the checks of the links. Dispatched after the commit of the
 * change; a recomputation writes only rows that change, so a retry is safe.
 */
class RecomputeRememberedName implements ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    public int $tries = 3;

    public int $timeout = 3600;

    /**
     * @param  list<int>  $documentIds
     */
    public function __construct(public readonly array $documentIds) {}

    public function handle(DocumentLinks $links): void
    {
        if ($this->documentIds !== []) {
            $links->refreshMany(documentIds: $this->documentIds);
        }
    }
}
