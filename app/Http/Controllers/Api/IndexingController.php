<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Enums\ExtractionError;
use App\Enums\ExtractionStatus;
use App\Extraction\FileTextQueue;
use App\Extraction\PackageTextBackfill;
use App\Extraction\PackageTextExtractor;
use App\Extraction\StuckTexts;
use App\Extraction\ToolAvailability;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\DocumentFileText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class IndexingController extends Controller
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly FileTextQueue $queue,
        private readonly ToolAvailability $tools,
        private readonly PackageTextExtractor $packages,
        private readonly PackageTextBackfill $backfill,
        private readonly StuckTexts $stuck,
    ) {}

    public function show(): JsonResponse
    {
        $counts = DocumentFileText::query()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $failed = DocumentFileText::query()
            ->from('document_file_texts as t')
            ->join('document_files as df', 'df.id', '=', 't.document_file_id')
            ->join('documents as d', 'd.id', '=', 'df.document_id')
            ->where('t.status', ExtractionStatus::Failed->value)
            ->whereNull('df.removed_at')
            ->orderByDesc('t.updated_at')
            ->orderByDesc('t.id')
            ->limit((int) config('contexico.extraction.failed_list_limit'))
            ->get(['d.id as document_id', 'd.name as document_name', 'df.id as file_id', 'df.original_name as file_name', 't.error_code', 't.attempts', 't.finished_at']);

        return response()->json(['data' => [
            'extraction_enabled' => (bool) config('contexico.extraction.enabled'),
            'ocr_enabled' => (bool) config('contexico.extraction.ocr_enabled'),
            'counts' => collect(ExtractionStatus::cases())->mapWithKeys(fn (ExtractionStatus $status) => [$status->value => (int) ($counts[$status->value] ?? 0)])->all(),
            'failed' => $failed->map(fn (DocumentFileText $row) => [
                'document_id' => (int) $row->getAttribute('document_id'),
                'document_name' => $row->getAttribute('document_name'),
                'file_id' => (int) $row->getAttribute('file_id'),
                'file_name' => $row->getAttribute('file_name'),
                'error_code' => $row->error_code?->value,
                'attempts' => $row->attempts,
                'finished_at' => $row->finished_at,
            ])->values(),
            'tools' => $this->tools->tools(),
            'ocr_languages' => $this->tools->languages(),
            'office' => $this->office(),
            'stuck' => $this->stuck->counts(),
            'retryable' => self::retryable()->count(),
        ]]);
    }

    /**
     * Whether Office text can be read, checked with the command that reads it (never its path), and how many
     * attachments and incoming items wait for contexico:index-files --skipped (milestone 27, refinement 11).
     *
     * @return array{available: bool, problem: string|null, skipped: array{attachments: int, inbox_items: int}}
     */
    private function office(): array
    {
        $problem = $this->packages->problem();

        return ['available' => $problem === null, 'problem' => $problem, 'skipped' => $this->backfill->counts()];
    }

    public function retryFailed(Request $request): JsonResponse
    {
        $files = DB::transaction(function () use ($request) {
            $rows = self::retryable()
                ->orderBy('id')
                ->limit((int) config('contexico.extraction.retry_failed_limit'))
                ->lockForUpdate()
                ->get();

            DocumentFileText::query()->whereIn('id', $rows->pluck('id'))->update(['status' => ExtractionStatus::Pending->value, 'attempts' => 0, 'error_code' => null, 'started_at' => null, 'finished_at' => null]);
            $this->audit->recordIndexing($request, AuditEventType::IndexingRetryRequested, ['count' => $rows->count()]);

            return $rows->pluck('document_file_id');
        });

        foreach ($files as $fileId) {
            rescue(fn () => $this->queue->enqueue(DocumentFile::query()->findOrFail((int) $fileId)));
        }

        return response()->json(['data' => ['requeued' => $files->count()]], 202);
    }

    /**
     * Queues the stuck and unprocessed texts of attachments and new incoming items again (milestone 29, T11): at most
     * retry_failed_limit records a click, the rest is told as remaining; only the counts are audited.
     */
    public function requeueStuck(Request $request): JsonResponse
    {
        $result = $this->stuck->requeue((int) config('contexico.extraction.retry_failed_limit'));
        $queued = $result['queued'];
        $this->audit->recordIndexing($request, AuditEventType::IndexingStuckRequeued, ['count' => $queued['attachments'] + $queued['inbox_items'], ...$queued]);

        return response()->json(['data' => $result], 202);
    }

    /**
     * Failed texts "Retry failed" takes: every failed one except a stored file that is missing (refinement 12).
     *
     * @return Builder<DocumentFileText>
     */
    private static function retryable(): Builder
    {
        return DocumentFileText::query()
            ->where('status', ExtractionStatus::Failed->value)
            ->where(fn ($query) => $query->whereNull('error_code')->orWhere('error_code', '!=', ExtractionError::FileMissing->value));
    }

    public function reindex(Request $request, Document $document, DocumentFile $file): JsonResponse
    {
        DB::transaction(function () use ($request, $document, $file) {
            $locked = DocumentFile::query()->lockForUpdate()->findOrFail($file->id);
            $text = DocumentFileText::query()->where('document_file_id', $locked->id)->lockForUpdate()->first();

            abort_if($locked->isRemoved(), 409, 'The attachment has been removed.');
            abort_if($text !== null && in_array($text->status, [ExtractionStatus::Pending, ExtractionStatus::Processing], true), 409, 'The attachment is already being processed.');

            DocumentFileText::query()->updateOrCreate(['document_file_id' => $locked->id], ['status' => ExtractionStatus::Pending, 'attempts' => 0, 'error_code' => null, 'started_at' => null, 'finished_at' => null]);
            $this->audit->record($request, AuditEventType::FileReindexRequested, $document, ['file_id' => $locked->id]);
        });

        rescue(fn () => $this->queue->enqueue($file));

        return response()->json(['data' => ['file_id' => $file->id, 'text_status' => ExtractionStatus::Pending->value]], 202);
    }
}
