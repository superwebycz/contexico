<?php

namespace App\Jobs;

use App\Documents\DocumentLinks;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Recomputes the numbers and links of one document (milestone 18, part D) after it was saved, got or lost the text of
 * an attachment, or was filed from Příchozí. Dispatched after the commit; unique only until it starts, so a change
 * arriving while it runs queues the next run (with ShouldBeUnique it would be lost). The lock expires, and
 * contexico:link-documents --missing is the safety net.
 */
class RefreshDocumentLinks implements ShouldBeUniqueUntilProcessing, ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    public int $tries = 3;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $documentId) {}

    public function uniqueId(): string
    {
        return (string) $this->documentId;
    }

    public function handle(DocumentLinks $links): void
    {
        $links->refreshId($this->documentId);
    }
}
