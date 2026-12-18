<?php

namespace App\Jobs;

use App\Documents\Thumbnails;
use App\Models\DocumentFile;
use App\Models\InboxItem;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Renders the thumbnail of an attachment or an incoming item after its text was processed (milestone 17, part F).
 * One attempt: a failure only leaves the file icon in the interface.
 */
#[Queue(Queues::EXTRACTION)]
class GenerateThumbnail implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    public const FILE = 'file';

    public const INBOX = 'inbox';

    public int $tries = 1;

    public int $timeout;

    public function __construct(public readonly string $kind, public readonly int $id)
    {
        $this->timeout = (int) config('contexico.thumbnails.timeout') * 2 + 30;
    }

    public function uniqueId(): string
    {
        return $this->kind.':'.$this->id;
    }

    public function handle(Thumbnails $thumbnails): void
    {
        if ($this->kind === self::FILE) {
            $file = DocumentFile::query()->find($this->id);
            if ($file !== null) {
                $thumbnails->forFile($file);
            }

            return;
        }
        $item = InboxItem::query()->find($this->id);
        if ($item !== null) {
            $thumbnails->forInboxItem($item);
        }
    }
}
