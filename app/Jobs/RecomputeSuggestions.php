<?php

namespace App\Jobs;

use App\Classification\InboxClassifier;
use App\Enums\InboxItemStatus;
use App\Enums\SuggestionStatus;
use App\Extraction\InboxTextProcessor;
use App\Models\InboxItem;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Recomputes the suggestions of new items (at most CLASSIFY recompute limit); items without a text record
 * get their text first and are classified afterwards. Assignments are never made or changed here.
 */
class RecomputeSuggestions implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const SUMMARY = 'contexico:classification-recompute';

    public int $tries = 1;

    public int $timeout = 1800;

    public function handle(InboxClassifier $classifier, InboxTextProcessor $texts): void
    {
        $summary = ['started_at' => Carbon::now()->toIso8601String(), 'finished_at' => null, 'items' => 0, 'suggested' => 0, 'none' => 0, 'waiting_for_text' => 0];
        $items = InboxItem::query()->with('mailAccount:id,name,username')->where('status', InboxItemStatus::New->value)->orderBy('id')->limit((int) config('contexico.classification.recompute_limit'))->get();

        foreach ($items as $item) {
            $summary['items']++;

            if ($texts->status($item) === null) {
                $texts->enqueue($item, false);
                $summary['waiting_for_text']++;

                continue;
            }

            $stored = $classifier->classify($item, false);
            $summary[$stored?->status === SuggestionStatus::Suggested ? 'suggested' : 'none']++;
        }

        Cache::forever(self::SUMMARY, ['finished_at' => Carbon::now()->toIso8601String()] + $summary);
    }
}
