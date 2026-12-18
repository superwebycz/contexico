<?php

namespace App\Jobs;

use App\Classification\InboxClassifier;
use App\Models\InboxItem;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ClassifyInboxItem implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $itemId, public readonly bool $allowAssign = false) {}

    public function handle(InboxClassifier $classifier): void
    {
        $item = InboxItem::query()->find($this->itemId);

        if ($item !== null) {
            $classifier->classify($item, $this->allowAssign);
        }
    }
}
