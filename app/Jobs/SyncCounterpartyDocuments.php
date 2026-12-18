<?php

namespace App\Jobs;

use App\Documents\DocumentLinks;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * The documents of an action on counterparties when there are more than DocumentLinks::AT_ONCE of them (milestone 22,
 * part A3): for a counterparty (a merge, an identifier added or removed) every document with a row of it (of its target
 * when it was merged meanwhile), synchronized again from the stored identifiers with the checks of its links; for a type
 * (the switch Protistrany) the documents of the type, their automatic counterparties gone when the switch is off, with
 * the checks of their links. The documents are read when it runs, so it follows the latest state. Dispatched after the
 * commit of the action; unique per counterparty or type only until it starts, so a change during a run queues one more
 * run. A run writes only rows that change, so a retry is safe.
 */
class SyncCounterpartyDocuments implements ShouldBeUniqueUntilProcessing, ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    public const COUNTERPARTY = 'counterparty';

    public const TYPE = 'type';

    public int $tries = 3;

    public int $timeout = 3600;

    public int $uniqueFor = 3600;

    public function __construct(public readonly string $scope, public readonly int $id) {}

    public function uniqueId(): string
    {
        return $this->scope.':'.$this->id;
    }

    public function handle(DocumentLinks $links): void
    {
        if ($this->scope === self::TYPE) {
            $links->resyncType($this->id);
        } else {
            $links->resyncCounterparty($this->id);
        }
    }
}
