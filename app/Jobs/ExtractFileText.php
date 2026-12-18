<?php

namespace App\Jobs;

use App\Documents\Thumbnails;
use App\Enums\ExtractionError;
use App\Extraction\FileTextProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

#[Queue(Queues::EXTRACTION)]
class ExtractFileText implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout;

    public function __construct(public readonly int $fileId)
    {
        $this->timeout = (int) config('contexico.extraction.timeout') + 30;
        $this->tries = (int) config('contexico.extraction.tries');
    }

    public function uniqueId(): string
    {
        return (string) $this->fileId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(FileTextProcessor $processor): void
    {
        $processor->process($this->fileId);
        self::thumbnail($this->fileId);
    }

    public function failed(?Throwable $exception = null): void
    {
        app(FileTextProcessor::class)->markFailed($this->fileId, ExtractionError::Unexpected);
        self::thumbnail($this->fileId);
    }

    /**
     * The first-page thumbnail follows the text processing (milestone 17, part F), also after a final failure.
     */
    private static function thumbnail(int $fileId): void
    {
        if (Thumbnails::enabled()) {
            GenerateThumbnail::dispatch(GenerateThumbnail::FILE, $fileId);
        }
    }
}
