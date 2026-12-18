<?php

namespace App\Extraction;

use App\Documents\FileTypes;
use App\Enums\ExtractionError;
use App\Enums\ExtractionStatus;
use App\Enums\InboxItemStatus;
use App\Models\DocumentFile;
use App\Models\DocumentFileText;
use App\Models\InboxItem;
use App\Models\InboxItemText;
use Illuminate\Database\Eloquent\Builder;

/**
 * Office and OpenDocument files whose text was skipped before milestone 27 (refinement 13): active attachments of the
 * six package types with the text skipped as unsupported_type, and new incoming items of those types with the text
 * skipped as unsupported_type or failed for a missing extension (binary_missing, refinement 12). contexico:index-files
 * --skipped queues them through the same jobs as a new upload; the Indexing page shows how many wait. PDF without OCR
 * and other skipped files are never taken, and incoming items are queued without automatic assignment.
 */
class PackageTextBackfill
{
    /**
     * Columns of a text row put back in the queue, as contexico:index-files leaves a failed one.
     */
    private const PENDING = ['status' => ExtractionStatus::Pending->value, 'attempts' => 0, 'error_code' => null, 'started_at' => null, 'finished_at' => null];

    /** Queues attachments through $files and incoming items through $inbox, the jobs of a new upload. */
    public function __construct(private readonly FileTextQueue $files, private readonly InboxTextProcessor $inbox) {}

    /**
     * How many attachments and incoming items wait for their Office text.
     *
     * @return array{attachments: int, inbox_items: int}
     */
    public function counts(): array
    {
        return ['attachments' => $this->attachments()->count(), 'inbox_items' => $this->items()->count()];
    }

    /**
     * Queues at most $limit records in total (null = all), attachments first, $chunk ids per read; a record another
     * process changed in the meantime is left alone.
     *
     * @return array{attachments: int, inbox_items: int} how many were queued
     */
    public function queue(?int $limit = null, int $chunk = 200): array
    {
        $left = $limit ?? PHP_INT_MAX;
        $attachments = $this->each($this->attachments(), $left, $chunk, fn (int $id) => $this->queueAttachment($id));
        $items = $this->each($this->items(), $left, $chunk, fn (int $id) => $this->queueItem($id));

        return ['attachments' => $attachments, 'inbox_items' => $items];
    }

    /**
     * Calls $queue for the ids of $query in ascending order while $left is above zero; $left drops by every success.
     *
     * @param  Builder<DocumentFile>|Builder<InboxItem>  $query
     * @param  callable(int): bool  $queue
     */
    private function each(Builder $query, int &$left, int $chunk, callable $queue): int
    {
        $queued = 0;
        $after = 0;

        while ($left > 0) {
            $ids = (clone $query)->where($query->qualifyColumn('id'), '>', $after)->orderBy($query->qualifyColumn('id'))->limit(min($chunk, $left))->pluck($query->qualifyColumn('id'))->map(fn (mixed $id) => (int) $id)->all();
            if ($ids === []) {
                break;
            }

            foreach ($ids as $id) {
                $after = $id;
                if ($queue($id)) {
                    $queued++;
                    $left--;
                }
            }
        }

        return $queued;
    }

    /**
     * @return Builder<DocumentFile>
     */
    private function attachments(): Builder
    {
        return DocumentFile::query()->whereNull('removed_at')->whereIn('mime_type', FileTypes::OFFICE_MIME_TYPES)
            ->whereHas('text', fn (Builder $text) => self::unsupportedText($text));
    }

    /**
     * @return Builder<InboxItem>
     */
    private function items(): Builder
    {
        return InboxItem::query()->where('status', InboxItemStatus::New->value)->whereIn('mime_type', FileTypes::OFFICE_MIME_TYPES)
            ->whereHas('text', fn (Builder $text) => self::itemTextToFill($text));
    }

    /** Puts the skipped text of attachment $fileId back in the queue; false when another process changed it meanwhile. */
    private function queueAttachment(int $fileId): bool
    {
        $updated = self::unsupportedText(DocumentFileText::query()->where('document_file_id', $fileId))
            ->whereIn('document_file_id', DocumentFile::query()->select('id')->whereKey($fileId)->whereNull('removed_at')->whereIn('mime_type', FileTypes::OFFICE_MIME_TYPES))
            ->update(self::PENDING);

        if ($updated === 0) {
            return false;
        }
        $this->files->enqueue(DocumentFile::query()->findOrFail($fileId));

        return true;
    }

    /** Queues the text of incoming item $itemId without automatic assignment; false when another process changed it meanwhile. */
    private function queueItem(int $itemId): bool
    {
        $updated = self::itemTextToFill(InboxItemText::query()->where('inbox_item_id', $itemId))
            ->whereIn('inbox_item_id', InboxItem::query()->select('id')->whereKey($itemId)->where('status', InboxItemStatus::New->value)->whereIn('mime_type', FileTypes::OFFICE_MIME_TYPES))
            ->update(self::PENDING);

        if ($updated === 0) {
            return false;
        }
        $this->inbox->enqueue(InboxItem::query()->findOrFail($itemId), false);

        return true;
    }

    /**
     * Text skipped as a type without text.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $text
     * @return Builder<TModel>
     */
    private static function unsupportedText(Builder $text): Builder
    {
        return $text->where('status', ExtractionStatus::Skipped->value)->where('error_code', ExtractionError::UnsupportedType->value);
    }

    /**
     * Text of an incoming item skipped as a type without text, or failed because the reader lacked an extension.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $text
     * @return Builder<TModel>
     */
    private static function itemTextToFill(Builder $text): Builder
    {
        return $text->where(fn (Builder $query) => $query
            ->where(fn (Builder $skipped) => self::unsupportedText($skipped))
            ->orWhere(fn (Builder $failed) => $failed->where('status', ExtractionStatus::Failed->value)->where('error_code', ExtractionError::BinaryMissing->value)));
    }
}
