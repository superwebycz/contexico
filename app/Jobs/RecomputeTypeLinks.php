<?php

namespace App\Jobs;

use App\Documents\DocumentLinks;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Přepočítat existující doklady (milestone 18, part C): recomputes the numbers, identifiers and links of every document
 * of a type after its Propojení settings changed, and the documents of its target types not recomputed yet — the same
 * service as the detail and contexico:link-documents. Unique only until it starts, so a request during a run queues
 * one more run with the current settings.
 */
class RecomputeTypeLinks implements ShouldBeUniqueUntilProcessing, ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $typeId) {}

    public function uniqueId(): string
    {
        return (string) $this->typeId;
    }

    public function handle(DocumentLinks $links): void
    {
        $links->refreshType($this->typeId);
    }
}
