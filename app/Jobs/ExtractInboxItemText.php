<?php

namespace App\Jobs;

use App\Documents\Thumbnails;
use App\Enums\ExtractionError;
use App\Extraction\InboxTextProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Text extraction of an incoming item; whatever the final state, the classification runs afterwards.
 */
#[Queue(Queues::EXTRACTION)]
class ExtractInboxItemText implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout;

    public function __construct(public readonly int $itemId, public readonly bool $allowAssign = true)
    {
        $this->timeout = (int) config('contexico.extraction.timeout') + 30;
        $this->tries = (int) config('contexico.extraction.tries');
    }

    public function uniqueId(): string
    {
        return 'inbox-'.$this->itemId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(InboxTextProcessor $processor): void
    {
        if ($processor->process($this->itemId)) {
            ClassifyInboxItem::dispatch($this->itemId, $this->allowAssign);
            self::thumbnail($this->itemId);
        }
    }

    public function failed(?Throwable $exception = null): void
    {
        app(InboxTextProcessor::class)->markFailed($this->itemId, ExtractionError::Unexpected);
        ClassifyInboxItem::dispatch($this->itemId, $this->allowAssign);
        self::thumbnail($this->itemId);
    }

    /**
     * The first-page thumbnail of the incoming item follows its text processing (milestone 17, part F).
     */
    private static function thumbnail(int $itemId): void
    {
        if (Thumbnails::enabled()) {
            GenerateThumbnail::dispatch(GenerateThumbnail::INBOX, $itemId);
        }
    }
}
