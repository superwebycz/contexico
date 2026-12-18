<?php

namespace App\Search;

use App\Enums\ExtractionStatus;
use App\Models\Document;
use Illuminate\Support\Facades\DB;

/**
 * The dates of a document for search (milestone 16): every date written in its name, summary, metadata or the
 * texts of its active attachments, in the canonical form of DateTokens. Kept in document_dates next to the stored
 * texts, which never change; refreshed whenever a document, an attachment or its text is saved.
 */
class DocumentDates
{
    public function refresh(Document $document): void
    {
        $id = $document->id;

        DB::afterCommit(fn () => $this->rebuild($id));
    }

    /**
     * Milestone 28 (T13, P0-1): runs after the commit of the saving transaction (at once without one), in a transaction
     * of its own that first locks the row of the document. Rebuilds of one document thus run one after another, and the
     * snapshot of the transaction starts only with the first plain read after the lock, so the rebuild sees the texts of
     * every save committed before it: two workers saving the texts of one document, or the web saving the document while
     * a worker saves a text, never lose a date or deadlock. The name, metadata text and summary come from the locked
     * row, not from a model that may be stale; a missing document is left alone. Only the dates that changed are
     * written: the new ones are inserted and the dates no longer found are deleted one by one by their full key through
     * the primary key. A delete of all dates of the document, of several dates in one statement, or one through the
     * index by date that the optimizer would choose, locks a gap of document_dates where the dates of other documents
     * go, and the rebuilds of two documents at once then deadlock.
     */
    private function rebuild(int $documentId): void
    {
        DB::transaction(function () use ($documentId) {
            $document = DB::table('documents')->where('id', $documentId)->lockForUpdate()->first(['id', 'name', 'search_text', 'summary']);
            if ($document === null) {
                return;
            }
            $texts = DB::table('document_file_texts as t')->join('document_files as f', 'f.id', '=', 't.document_file_id')
                ->where('f.document_id', $documentId)->whereNull('f.removed_at')->where('t.status', ExtractionStatus::Done->value)
                ->pluck('t.content')->all();
            $dates = DateTokens::find(implode("\n", [(string) $document->name, (string) $document->search_text, (string) $document->summary, ...array_map('strval', $texts)]));

            $stored = DB::table('document_dates')->where('document_id', $documentId)->pluck('date')->map(fn ($date) => substr((string) $date, 0, 10))->all();
            foreach (array_diff($stored, $dates) as $date) {
                DB::delete('delete d from document_dates d force index (primary) where d.document_id = ? and d.date = ?', [$documentId, $date]);
            }
            DB::table('document_dates')->insert(array_map(fn (string $date) => ['document_id' => $documentId, 'date' => $date], array_values(array_diff($dates, $stored))));
        });
    }
}
