<?php

namespace App\Extraction;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Enums\ExtractionError;
use App\Enums\ExtractionStatus;
use App\Enums\InboxItemStatus;
use App\Jobs\ExtractInboxItemText;
use App\Models\DocumentFile;
use App\Models\DocumentFileText;
use App\Models\InboxItem;
use App\Models\InboxItemText;
use App\Storage\StoredFileMissing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Text of incoming items (milestone 7) on the extraction core of milestone 5: same tools, limits,
 * normalization, error codes and retries. The text serves only the rules; after filing it is copied
 * to the new attachment (no second OCR) and removed, after discarding it is removed.
 */
class InboxTextProcessor
{
    public function __construct(private readonly StoredFileExtraction $extraction, private readonly AuditLog $audit) {}

    public function enqueue(InboxItem $item, bool $allowAssign): void
    {
        $text = InboxItemText::query()->firstOrCreate(['inbox_item_id' => $item->id], ['status' => ExtractionStatus::Pending, 'attempts' => 0, 'content_truncated' => false]);

        if ($text->status === ExtractionStatus::Pending) {
            ExtractInboxItemText::dispatch($item->id, $allowAssign);
        }
    }

    /**
     * @return bool true when the text reached a final state (the classification may run)
     *
     * @throws RetryExtraction
     */
    public function process(int $itemId): bool
    {
        $text = $this->claim($itemId);

        if ($text === null) {
            return $this->isFinal($itemId);
        }

        $item = InboxItem::query()->findOrFail($itemId);

        try {
            $extracted = $this->extraction->extract((string) $item->storage_key, (string) $item->mime_type);
        } catch (ExtractionException $e) {
            return $this->failure($text, $e->error);
        } catch (Throwable $e) {
            if ($e instanceof StoredFileMissing) {
                return $this->failure($text, ExtractionError::FileMissing);
            }

            Log::warning('Inbox text extraction crashed', ['item_id' => $itemId, 'exception' => $e::class]);

            return $this->failure($text, ExtractionError::Unexpected);
        }

        $this->write($itemId, function (InboxItemText $row, InboxItem $locked) use ($extracted) {
            $row->forceFill([
                'status' => ExtractionStatus::Done,
                'method' => $extracted['result']->method,
                'pages' => $extracted['result']->pages,
                'content' => $extracted['content'],
                'content_truncated' => $extracted['truncated'],
                'error_code' => null,
                'finished_at' => now(),
            ])->save();

            $this->audit->recordInbox(null, AuditEventType::InboxTextExtracted, $locked, [
                'method' => $extracted['result']->method->value,
                'pages' => $extracted['result']->pages,
                'truncated' => $extracted['truncated'],
                'bytes' => $extracted['content'] === null ? 0 : strlen($extracted['content']),
            ]);
        });

        return true;
    }

    public function markFailed(int $itemId, ExtractionError $error): void
    {
        $text = InboxItemText::query()->where('inbox_item_id', $itemId)->first();

        if ($text !== null && in_array($text->status, [ExtractionStatus::Pending, ExtractionStatus::Processing], true)) {
            $this->finalize($text, $text->error_code ?? $error);
        }
    }

    public function status(InboxItem $item): ?ExtractionStatus
    {
        return InboxItemText::query()->where('inbox_item_id', $item->id)->first()?->status;
    }

    /**
     * Extracted text for the rules, or null when there is none (not done, failed, skipped, removed).
     */
    public function text(InboxItem $item): ?string
    {
        $text = InboxItemText::query()->where('inbox_item_id', $item->id)->where('status', ExtractionStatus::Done->value)->first();

        return $text?->content;
    }

    /**
     * Copies a finished text to the attachment created from the item, so OCR never runs twice.
     */
    public function copyTo(InboxItem $item, DocumentFile $file): bool
    {
        $text = InboxItemText::query()->where('inbox_item_id', $item->id)->where('status', ExtractionStatus::Done->value)->first();

        if ($text === null) {
            return false;
        }

        DocumentFileText::query()->create([
            'document_file_id' => $file->id,
            'status' => ExtractionStatus::Done,
            'method' => $text->method,
            'pages' => $text->pages,
            'content' => $text->content,
            'content_truncated' => $text->content_truncated,
            'attempts' => 0,
            'finished_at' => now(),
        ]);

        return true;
    }

    public function remove(InboxItem $item): void
    {
        InboxItemText::query()->where('inbox_item_id', $item->id)->update(['status' => ExtractionStatus::Removed->value, 'content' => null, 'content_truncated' => false, 'error_code' => null]);
    }

    private function claim(int $itemId): ?InboxItemText
    {
        return DB::transaction(function () use ($itemId) {
            $text = InboxItemText::query()->where('inbox_item_id', $itemId)->lockForUpdate()->first();
            $item = InboxItem::query()->lockForUpdate()->find($itemId);

            if ($text === null || $item === null || ! in_array($text->status, [ExtractionStatus::Pending, ExtractionStatus::Processing], true)) {
                return null;
            }

            if ($item->status !== InboxItemStatus::New || $item->storage_key === null) {
                $this->markRemoved($text);

                return null;
            }

            if (! config('contexico.extraction.enabled')) {
                $text->forceFill(['status' => ExtractionStatus::Skipped, 'error_code' => ExtractionError::ExtractionDisabled, 'finished_at' => now()])->save();

                return null;
            }

            $text->forceFill(['status' => ExtractionStatus::Processing, 'attempts' => $text->attempts + 1, 'started_at' => now(), 'finished_at' => null, 'error_code' => null])->save();

            return $text;
        });
    }

    private function isFinal(int $itemId): bool
    {
        $status = InboxItemText::query()->where('inbox_item_id', $itemId)->first()?->status;

        return in_array($status, [ExtractionStatus::Done, ExtractionStatus::Failed, ExtractionStatus::Skipped], true);
    }

    /**
     * @throws RetryExtraction
     */
    private function failure(InboxItemText $text, ExtractionError $error): bool
    {
        Log::info('Inbox text extraction failed', ['item_id' => $text->inbox_item_id, 'code' => $error->value]);

        if ($error->isTransient() && $text->attempts < (int) config('contexico.extraction.tries')) {
            $text->forceFill(['status' => ExtractionStatus::Pending, 'error_code' => $error])->save();

            throw new RetryExtraction($error->value);
        }

        $this->finalize($text, $error);

        return true;
    }

    private function finalize(InboxItemText $text, ExtractionError $error): void
    {
        $this->write($text->inbox_item_id, function (InboxItemText $row, InboxItem $locked) use ($error) {
            $row->forceFill([
                'status' => $error->isSkip() ? ExtractionStatus::Skipped : ExtractionStatus::Failed,
                'error_code' => $error,
                'content' => null,
                'content_truncated' => false,
                'finished_at' => now(),
            ])->save();

            if (! $error->isSkip()) {
                $this->audit->recordInbox(null, AuditEventType::InboxTextExtractionFailed, $locked, ['error_code' => $error->value]);
            }
        });
    }

    /**
     * @param  callable(InboxItemText, InboxItem): void  $write
     */
    private function write(int $itemId, callable $write): void
    {
        DB::transaction(function () use ($itemId, $write) {
            $item = InboxItem::query()->lockForUpdate()->findOrFail($itemId);
            $row = InboxItemText::query()->where('inbox_item_id', $itemId)->lockForUpdate()->firstOrFail();

            if ($item->status !== InboxItemStatus::New || $row->status === ExtractionStatus::Removed) {
                $this->markRemoved($row);

                return;
            }

            $write($row, $item);
        });
    }

    private function markRemoved(InboxItemText $row): void
    {
        $row->forceFill(['status' => ExtractionStatus::Removed, 'content' => null, 'content_truncated' => false, 'error_code' => null])->save();
    }
}
