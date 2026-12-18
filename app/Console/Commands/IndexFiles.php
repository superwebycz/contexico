<?php

namespace App\Console\Commands;

use App\Documents\MetadataSchema;
use App\Enums\ExtractionError;
use App\Enums\ExtractionStatus;
use App\Extraction\FileTextQueue;
use App\Extraction\PackageTextBackfill;
use App\Extraction\StuckTexts;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\DocumentFileText;
use App\Search\DocumentDates;
use App\Storage\DocumentStorage;
use Illuminate\Console\Command;

class IndexFiles extends Command
{
    protected $signature = 'contexico:index-files {--missing : Queue attachments without a record or in the failed state (default)} {--all : Reprocess every attachment} {--chunk=200 : Rows processed per batch} {--dates : Only rebuild the dates of every document for search (idempotent)} {--skipped : Only queue Office attachments and new incoming items whose text was skipped before Office text was read} {--limit= : With --skipped, queue at most this many records in total, attachments first} {--stuck : Only queue again the stuck and unprocessed texts of active attachments and new incoming items, without a cap}';

    protected $description = 'Queue text extraction for existing attachments and backfill documents.search_text';

    public function handle(FileTextQueue $queue, DocumentDates $dates, PackageTextBackfill $backfill, DocumentStorage $storage, StuckTexts $stuck): int
    {
        $all = (bool) $this->option('all');
        $chunk = max(1, (int) $this->option('chunk'));

        if ($this->option('stuck')) {
            return $this->stuck($stuck, $chunk);
        }

        if ($this->option('skipped') || $this->option('limit') !== null) {
            return $this->skipped($backfill, $chunk);
        }

        if ($this->option('dates')) {
            $count = 0;
            Document::query()->orderBy('id')->chunkById($chunk, function ($documents) use ($dates, &$count) {
                foreach ($documents as $document) {
                    $dates->refresh($document);
                    $count++;
                }
            });
            $this->info("Rebuilt the dates of $count document(s).");

            return self::SUCCESS;
        }
        $queued = 0;
        $backfilled = 0;
        $missing = 0;

        DocumentFile::query()->whereNull('removed_at')->orderBy('id')->chunkById($chunk, function ($files) use ($all, $queue, $storage, &$queued, &$missing) {
            $texts = DocumentFileText::query()->whereIn('document_file_id', $files->pluck('id'))->get()->keyBy('document_file_id');

            foreach ($files as $file) {
                $text = $texts[$file->id] ?? null;
                $needsWork = $all || $text === null || $text->status === ExtractionStatus::Failed;

                if (! $needsWork) {
                    continue;
                }

                if (! $all && $text?->error_code === ExtractionError::FileMissing && ! $storage->exists($file->storage_key)) {
                    $missing++;

                    continue;
                }

                if ($text !== null) {
                    $text->forceFill(['status' => ExtractionStatus::Pending, 'attempts' => 0, 'error_code' => null, 'started_at' => null, 'finished_at' => null])->save();
                }

                $queue->enqueue($file);
                $queued++;
            }
        });

        Document::query()->with('type')->where(fn ($query) => $all ? $query : $query->whereNull('search_text'))->orderBy('id')->chunkById($chunk, function ($documents) use (&$backfilled) {
            foreach ($documents as $document) {
                $schema = new MetadataSchema($document->type->fieldsAtVersion($document->type_version)->get());
                $document->timestamps = false;
                $document->forceFill(['search_text' => $schema->searchText($document->metadata)])->saveQuietly();
                $backfilled++;
            }
        });

        $this->info("Queued $queued attachment(s), recalculated search text of $backfilled document(s).");

        if ($missing > 0) {
            $this->warn("Skipped $missing failed attachment(s) whose stored file is still missing; restore the file(s) and run the command again.");
        }

        return self::SUCCESS;
    }

    /**
     * --stuck (milestone 29, T11): queues again every stuck and unprocessed text of active attachments and new incoming
     * items, the same as the button on the Indexing page but without its cap; refused before any change when combined
     * with another mode or with --limit.
     */
    private function stuck(StuckTexts $stuck, int $chunk): int
    {
        if ($this->option('all') || $this->option('dates') || $this->option('missing') || $this->option('skipped') || $this->option('limit') !== null) {
            $this->error('The --stuck option cannot be combined with --all, --dates, --missing, --skipped or --limit.');

            return self::FAILURE;
        }

        $queued = $stuck->requeue(null, $chunk)['queued'];
        $this->info("Queued {$queued['attachments']} attachment(s) and {$queued['inbox_items']} incoming item(s) whose text was stuck or unprocessed.");

        return self::SUCCESS;
    }

    /**
     * --skipped (milestone 27, refinement 13): queues the Office texts skipped before they were read, refusing
     * before any change when the options do not fit or the extraction is off (the rows would be marked disabled).
     */
    private function skipped(PackageTextBackfill $backfill, int $chunk): int
    {
        $limit = $this->option('limit');
        $limit = is_int($limit) ? (string) $limit : $limit;
        $error = match (true) {
            ! $this->option('skipped') => 'The --limit option works only with --skipped.',
            $this->option('all') || $this->option('dates') => 'The --skipped option cannot be combined with --all or --dates.',
            $limit !== null && (! is_string($limit) || preg_match('/^[1-9][0-9]{0,8}$/', $limit) !== 1) => 'The --limit option must be a positive whole number.',
            ! config('contexico.extraction.enabled') => 'Text extraction is disabled (EXTRACTION_ENABLED=false); nothing was queued.',
            default => null,
        };

        if ($error !== null) {
            $this->error($error);

            return self::FAILURE;
        }

        $queued = $backfill->queue($limit === null ? null : (int) $limit, $chunk);
        $this->info("Queued {$queued['attachments']} attachment(s) and {$queued['inbox_items']} incoming item(s) for Office text.");

        return self::SUCCESS;
    }
}
