<?php

namespace App\Extraction;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Enums\ExtractionError;
use App\Enums\ExtractionStatus;
use App\Models\DocumentFile;
use App\Models\DocumentFileText;
use App\Storage\StoredFileMissing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class FileTextProcessor
{
    public function __construct(
        private readonly StoredFileExtraction $extraction,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @throws RetryExtraction
     */
    public function process(int $fileId): void
    {
        $text = $this->claim($fileId);

        if ($text === null) {
            return;
        }

        $file = DocumentFile::query()->findOrFail($fileId);

        try {
            $extracted = $this->extraction->extract($file->storage_key, $file->mime_type);
        } catch (ExtractionException $e) {
            $this->failure($text, $e->error);

            return;
        } catch (Throwable $e) {
            if ($e instanceof StoredFileMissing) {
                $this->failure($text, ExtractionError::FileMissing);

                return;
            }

            Log::warning('Text extraction crashed', ['file_id' => $fileId, 'exception' => $e::class]);
            $this->failure($text, ExtractionError::Unexpected);

            return;
        }

        $result = $extracted['result'];
        $content = $extracted['content'];
        $truncated = $extracted['truncated'];

        $this->write($fileId, function (DocumentFileText $row, DocumentFile $locked) use ($result, $content, $truncated) {
            $row->forceFill([
                'status' => ExtractionStatus::Done,
                'method' => $result->method,
                'pages' => $result->pages,
                'content' => $content,
                'content_truncated' => $truncated,
                'error_code' => null,
                'finished_at' => now(),
            ])->save();

            $this->audit->recordSystem(AuditEventType::FileTextExtracted, $locked->document, [
                'file_id' => $locked->id,
                'method' => $result->method->value,
                'pages' => $result->pages,
                'truncated' => $row->content_truncated,
                'bytes' => $content === null ? 0 : strlen($content),
            ]);
        });
    }

    public function markFailed(int $fileId, ExtractionError $error): void
    {
        $text = DocumentFileText::query()->where('document_file_id', $fileId)->first();

        if ($text !== null && in_array($text->status, [ExtractionStatus::Pending, ExtractionStatus::Processing], true)) {
            $this->finalize($text, $text->error_code ?? $error);
        }
    }

    private function claim(int $fileId): ?DocumentFileText
    {
        return DB::transaction(function () use ($fileId) {
            $text = DocumentFileText::query()->where('document_file_id', $fileId)->lockForUpdate()->first();
            $file = DocumentFile::query()->lockForUpdate()->find($fileId);

            if ($text === null || $file === null || ! in_array($text->status, [ExtractionStatus::Pending, ExtractionStatus::Processing], true)) {
                return null;
            }

            if ($file->isRemoved()) {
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

    private function failure(DocumentFileText $text, ExtractionError $error): void
    {
        Log::info('Text extraction failed', ['file_id' => $text->document_file_id, 'code' => $error->value]);

        if ($error->isTransient() && $text->attempts < (int) config('contexico.extraction.tries')) {
            $text->forceFill(['status' => ExtractionStatus::Pending, 'error_code' => $error])->save();

            throw new RetryExtraction($error->value);
        }

        $this->finalize($text, $error);
    }

    private function finalize(DocumentFileText $text, ExtractionError $error): void
    {
        $this->write($text->document_file_id, function (DocumentFileText $row, DocumentFile $locked) use ($error) {
            $row->forceFill([
                'status' => $error->isSkip() ? ExtractionStatus::Skipped : ExtractionStatus::Failed,
                'error_code' => $error,
                'content' => null,
                'content_truncated' => false,
                'finished_at' => now(),
            ])->save();

            if (! $error->isSkip()) {
                $this->audit->recordSystem(AuditEventType::FileExtractionFailed, $locked->document, ['file_id' => $locked->id, 'error_code' => $error->value]);
            }
        });
    }

    /**
     * @param  callable(DocumentFileText, DocumentFile): void  $write
     */
    private function write(int $fileId, callable $write): void
    {
        DB::transaction(function () use ($fileId, $write) {
            $file = DocumentFile::query()->with('document')->lockForUpdate()->findOrFail($fileId);
            $row = DocumentFileText::query()->where('document_file_id', $fileId)->lockForUpdate()->firstOrFail();

            if ($file->isRemoved() || $row->status === ExtractionStatus::Removed) {
                $this->markRemoved($row);

                return;
            }

            $write($row, $file);
        });
    }

    private function markRemoved(DocumentFileText $row): void
    {
        $row->forceFill(['status' => ExtractionStatus::Removed, 'content' => null, 'content_truncated' => false, 'error_code' => null])->save();
    }
}
