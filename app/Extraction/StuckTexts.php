<?php

namespace App\Extraction;

use App\Enums\ExtractionStatus;
use App\Enums\InboxItemStatus;
use App\Jobs\ExtractFileText;
use App\Jobs\ExtractInboxItemText;
use App\Jobs\Queues;
use App\Models\DocumentFile;
use App\Models\DocumentFileText;
use App\Models\InboxItem;
use App\Models\InboxItemText;
use App\System\QueueHealth;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\Eloquent\Builder as ModelQuery;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The one definition of stuck and unprocessed texts (milestone 29, refinements 7 and 8, T11), for active attachments
 * and for new incoming items with a stored file. Unprocessed: a type with text (ToolExtractor::readsText) and no
 * record of the text at all. Stuck: the record is processing for more than an hour, or pending for more than an hour
 * while no attachment job waits in the attachment queue (a large batch waits legitimately; a waiting job of the
 * archive check never counts). The time runs from the last change of the record (queued or put back). Done, failed,
 * skipped (all three reasons) and removed texts, and removed attachments, never count.
 */
class StuckTexts
{
    /**
     * A text is stuck after this long: a job takes at most 330 s and comes back after 400 s when its worker crashed.
     */
    public const AFTER_SECONDS = 3600;

    /**
     * Up to this many waiting jobs of the attachment queue are read one by one; a chain of archive batches has two
     * waiting rows after a crash of a batch (its retry and its successor), one more is a reserve.
     */
    private const READ_WAITING = 3;

    /**
     * Columns of a stuck text row put back in the queue, as PackageTextBackfill and contexico:index-files leave one.
     */
    private const PENDING = ['status' => ExtractionStatus::Pending->value, 'attempts' => 0, 'error_code' => null, 'started_at' => null, 'finished_at' => null];

    /** Reads the attachment queue through $queues; queues attachments through $files and incoming items through $inbox. */
    public function __construct(private readonly QueueHealth $queues, private readonly FileTextQueue $files, private readonly InboxTextProcessor $inbox) {}

    /**
     * @return array{attachments: array{stuck: int, unprocessed: int}, inbox_items: array{stuck: int, unprocessed: int}}
     */
    public function counts(): array
    {
        $rows = $this->rows($this->attachmentJobsWait());

        return [
            'attachments' => ['stuck' => $rows['attachments']['stuck']->count(), 'unprocessed' => self::withText($rows['attachments']['unprocessed'], 'document_files.mime_type')],
            'inbox_items' => ['stuck' => $rows['inbox_items']['stuck']->count(), 'unprocessed' => self::withText($rows['inbox_items']['unprocessed'], 'inbox_items.mime_type')],
        ];
    }

    /**
     * Queues the stuck and unprocessed texts again (milestone 29, refinements 8 and 9, T11): at most $limit records
     * in total (null = all, the terminal), attachments first, then new incoming items, by id, $chunk ids per read.
     * Whether a pending text counts as stuck is decided once at the start, because the queued texts fill the
     * attachment queue. A stuck text goes back to pending only while its state and its time are unchanged, an
     * unprocessed one only while it still has no record; a record another process changed in the meantime is left
     * alone. Right before its job is queued, the unique lock of exactly that job is released: a lock left by a job
     * that disappeared from the queue by hand would drop the job silently for up to a day. An incoming item is queued
     * without automatic assignment; its usual suggestion follows the new text.
     *
     * @return array{queued: array{attachments: int, inbox_items: int}, remaining: int} how many were queued and how many stuck and unprocessed records are left
     */
    public function requeue(?int $limit = null, int $chunk = 200): array
    {
        $rows = $this->rows($this->attachmentJobsWait());
        $sources = [
            ['attachments', $rows['attachments']['stuck']->select(['document_files.id as id', 'document_file_texts.status as text_status', 'document_file_texts.updated_at as text_updated_at']), fn (stdClass $row) => $this->stuckAttachment($row)],
            ['attachments', self::ofTypesWithText($rows['attachments']['unprocessed'], 'document_files.mime_type')->select(['document_files.id as id']), fn (stdClass $row) => $this->unprocessedAttachment((int) $row->id)],
            ['inbox_items', $rows['inbox_items']['stuck']->select(['inbox_items.id as id', 'inbox_item_texts.status as text_status', 'inbox_item_texts.updated_at as text_updated_at']), fn (stdClass $row) => $this->stuckItem($row)],
            ['inbox_items', self::ofTypesWithText($rows['inbox_items']['unprocessed'], 'inbox_items.mime_type')->select(['inbox_items.id as id']), fn (stdClass $row) => $this->unprocessedItem((int) $row->id)],
        ];

        $total = 0;
        foreach ($sources as [, $query]) {
            $total += (clone $query)->count();
        }

        $left = $limit ?? PHP_INT_MAX;
        $seen = 0;
        $queued = ['attachments' => 0, 'inbox_items' => 0];
        foreach ($sources as [$kind, $query, $queue]) {
            $queued[$kind] += $this->each($query, $kind === 'attachments' ? 'document_files.id' : 'inbox_items.id', $left, $seen, max(1, $chunk), $queue);
        }

        return ['queued' => $queued, 'remaining' => max(0, $total - $seen)];
    }

    /**
     * Whether an attachment job waits in the attachment queue. Nothing waits when no row waits; up to READ_WAITING
     * waiting rows are told apart by the name of their job (read in PHP, never with LIKE, P-18); more always include an
     * attachment job.
     */
    public function attachmentJobsWait(): bool
    {
        $waiting = $this->queues->snapshot()['extraction']['waiting'];
        if ($waiting === 0) {
            return false;
        }
        if ($waiting > self::READ_WAITING) {
            return true;
        }

        $expired = Carbon::now()->getTimestamp() - (int) config('queue.connections.database.retry_after');
        $payloads = DB::table('jobs')->where('queue', Queues::EXTRACTION)->where(fn (Builder $query) => $query->whereNull('reserved_at')->orWhere('reserved_at', '<=', $expired))
            ->orderBy('id')->limit(self::READ_WAITING + 1)->pluck('payload');

        foreach ($payloads as $payload) {
            $job = json_decode((string) $payload, true);
            if (! is_array($job) || ! in_array($job['displayName'] ?? null, Queues::ARCHIVE_JOBS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rows of types with text, counted by type in the database and chosen in PHP (ToolExtractor::readsText).
     */
    private static function withText(Builder $query, string $mimeColumn): int
    {
        $count = 0;
        foreach ($query->select($mimeColumn.' as mime_type')->selectRaw('count(*) as total')->groupBy($mimeColumn)->get() as $row) {
            $count += ToolExtractor::readsText(is_string($row->mime_type) ? $row->mime_type : null) ? (int) $row->total : 0;
        }

        return $count;
    }

    /**
     * The stuck and the unprocessed records of active attachments and of new incoming items with a stored file; a
     * pending text is stuck only when no attachment job waits ($jobsWait false). The unprocessed ones are not yet
     * limited to the types with text.
     *
     * @return array{attachments: array{stuck: Builder, unprocessed: Builder}, inbox_items: array{stuck: Builder, unprocessed: Builder}}
     */
    private function rows(bool $jobsWait): array
    {
        $statuses = $jobsWait ? [ExtractionStatus::Processing->value] : [ExtractionStatus::Processing->value, ExtractionStatus::Pending->value];
        $since = Carbon::now()->subSeconds(self::AFTER_SECONDS);

        $files = fn () => DB::table('document_files')->whereNull('document_files.removed_at');
        $items = fn () => DB::table('inbox_items')->where('inbox_items.status', InboxItemStatus::New->value)->whereNotNull('inbox_items.storage_key');

        return [
            'attachments' => [
                'stuck' => $files()->join('document_file_texts', 'document_file_texts.document_file_id', '=', 'document_files.id')
                    ->whereIn('document_file_texts.status', $statuses)->where('document_file_texts.updated_at', '<', $since),
                'unprocessed' => $files()->leftJoin('document_file_texts', 'document_file_texts.document_file_id', '=', 'document_files.id')->whereNull('document_file_texts.id'),
            ],
            'inbox_items' => [
                'stuck' => $items()->join('inbox_item_texts', 'inbox_item_texts.inbox_item_id', '=', 'inbox_items.id')
                    ->whereIn('inbox_item_texts.status', $statuses)->where('inbox_item_texts.updated_at', '<', $since),
                'unprocessed' => $items()->leftJoin('inbox_item_texts', 'inbox_item_texts.inbox_item_id', '=', 'inbox_items.id')->whereNull('inbox_item_texts.id'),
            ],
        ];
    }

    /**
     * Limits $query to the types with text, chosen in PHP (ToolExtractor::readsText) from the types it holds.
     */
    private static function ofTypesWithText(Builder $query, string $mimeColumn): Builder
    {
        $types = (clone $query)->distinct()->pluck($mimeColumn)->filter(fn (mixed $type) => is_string($type) && ToolExtractor::readsText($type))->values()->all();

        return $query->whereIn($mimeColumn, $types);
    }

    /**
     * Calls $queue for the rows of $query in ascending order of $id while $left is above zero; $left drops by every
     * success, $seen grows by every row.
     *
     * @param  callable(stdClass): bool  $queue
     */
    private function each(Builder $query, string $id, int &$left, int &$seen, int $chunk, callable $queue): int
    {
        $queued = 0;
        $after = 0;

        while ($left > 0) {
            $rows = (clone $query)->where($id, '>', $after)->orderBy($id)->limit(min($chunk, $left))->get();
            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $after = (int) $row->id;
                $seen++;
                if ($queue($row)) {
                    $queued++;
                    $left--;
                }
            }
        }

        return $queued;
    }

    /** Puts the stuck text of an active attachment back to pending and queues it; false when it changed meanwhile. */
    private function stuckAttachment(stdClass $row): bool
    {
        $id = (int) $row->id;
        $updated = DocumentFileText::query()->where('document_file_id', $id)->where('status', $row->text_status)->where('updated_at', $row->text_updated_at)
            ->whereIn('document_file_id', DocumentFile::query()->select('id')->whereKey($id)->whereNull('removed_at'))
            ->update(self::PENDING);

        return $updated > 0 && $this->queueAttachment(DocumentFile::query()->findOrFail($id));
    }

    /** Queues the text of an active attachment that still has no record of its text. */
    private function unprocessedAttachment(int $id): bool
    {
        $file = DocumentFile::query()->whereKey($id)->whereNull('removed_at')->whereDoesntHave('text')->first();

        return $file !== null && $this->queueAttachment($file);
    }

    /** Releases the unique lock of exactly this attachment's text job (refinement 9) and queues the text. */
    private function queueAttachment(DocumentFile $file): bool
    {
        Cache::lock(UniqueLock::getKey(new ExtractFileText($file->id)))->forceRelease();
        $this->files->enqueue($file);

        return true;
    }

    /** Puts the stuck text of a new incoming item back to pending and queues it; false when it changed meanwhile. */
    private function stuckItem(stdClass $row): bool
    {
        $id = (int) $row->id;
        $updated = InboxItemText::query()->where('inbox_item_id', $id)->where('status', $row->text_status)->where('updated_at', $row->text_updated_at)
            ->whereIn('inbox_item_id', self::newItems()->select('id')->whereKey($id))
            ->update(self::PENDING);

        return $updated > 0 && $this->queueItem(InboxItem::query()->findOrFail($id));
    }

    /** Queues the text of a new incoming item that still has no record of its text. */
    private function unprocessedItem(int $id): bool
    {
        $item = self::newItems()->whereKey($id)->whereDoesntHave('text')->first();

        return $item !== null && $this->queueItem($item);
    }

    /** Releases the unique lock of exactly this item's text job (refinement 9) and queues the text without assigning it. */
    private function queueItem(InboxItem $item): bool
    {
        Cache::lock(UniqueLock::getKey(new ExtractInboxItemText($item->id, false)))->forceRelease();
        $this->inbox->enqueue($item, false);

        return true;
    }

    /**
     * @return ModelQuery<InboxItem>
     */
    private static function newItems(): ModelQuery
    {
        return InboxItem::query()->where('status', InboxItemStatus::New->value)->whereNotNull('storage_key');
    }
}
