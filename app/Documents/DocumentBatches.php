<?php

namespace App\Documents;

use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\User;
use Generator;

/**
 * The one place where a bulk change of documents reads documents (milestone 31, T4, P-23, P-32): the selection (the
 * ticked ids through DocumentAccess::listedFor(), every document by a filter through DocumentListCriteria, whose query
 * starts with listedFor() too), the documents of the dry run and of the pages of a change (the skipped ones a reader
 * lists today) and the row of one document the processing locks. A document the user does not find in the list
 * behaves like a missing one: it is only counted, never named. The ids are always ascending, the order of the
 * processing. The fingerprint of a selection ties the ids to the action, so a start changes exactly the documents its
 * dry run showed.
 */
final class DocumentBatches
{
    /**
     * Ids read with one statement.
     */
    private const CHUNK = 200;

    /**
     * The columns of a document the check of one document reads (DocumentBatchRules::check) and the names of the
     * samples.
     */
    private const CHECKED = ['documents.id', 'documents.name', 'documents.document_type_id', 'documents.type_version', 'documents.department_id', 'documents.status', 'documents.metadata', 'documents.created_by'];

    /**
     * The visibility of the lists and the cap of the statement time of the list.
     */
    public function __construct(private readonly DocumentAccess $access, private readonly ListStatementCap $cap) {}

    /**
     * The ticked documents (T4): at most the limit of ids (422 too_many with the count and the limit), then those the
     * user finds in the list, ascending; the others are counted as not found.
     *
     * @param  list<int>  $ids  distinct ids
     *
     * @throws DocumentBatchException
     */
    public function selectIds(User $user, array $ids, int $limit): DocumentBatchSelection
    {
        if (count($ids) > $limit) {
            throw new DocumentBatchException('too_many', details: ['count' => count($ids), 'limit' => $limit], field: 'selection');
        }
        $found = $this->listedAmong($user, $ids);

        return new DocumentBatchSelection(DocumentBatch::SELECTION_IDS, $found, count($ids) - count($found));
    }

    /**
     * Those of the ids whose documents the user finds in the list today, ascending (the ticked ids, T4; the page of
     * the skipped documents of a change, T10): the others are left out, only to be counted.
     *
     * @param  list<int>  $ids  distinct ids
     * @return list<int>
     */
    public function listedAmong(User $user, array $ids): array
    {
        $found = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            array_push($found, ...array_map('intval', $this->access->listedFor(Document::query(), $user)->whereIn('documents.id', $chunk)->pluck('documents.id')->all()));
        }
        sort($found);

        return $found;
    }

    /**
     * Every document of the list by the criteria (T4): the count first (422 too_many with the count and the limit), then
     * the ids ascending; with a filter of a field both run under the cap of the statement time of the list
     * (ListStatementCap, 503 filter_timeout).
     *
     * @throws DocumentBatchException
     * @throws FilterTimeoutException
     */
    public function selectFilter(DocumentListCriteria $criteria, int $limit): DocumentBatchSelection
    {
        $select = function () use ($criteria, $limit): array {
            $count = $criteria->query()->count();
            if ($count > $limit) {
                throw new DocumentBatchException('too_many', details: ['count' => $count, 'limit' => $limit], field: 'selection');
            }

            return array_values(array_map('intval', $criteria->query()->orderBy('documents.id')->pluck('documents.id')->all()));
        };

        return new DocumentBatchSelection(DocumentBatch::SELECTION_FILTER, $criteria->hasFieldFilters() ? $this->cap->run($select) : $select(), 0, $criteria->toParams());
    }

    /**
     * The documents of the ids the user finds in the list, ascending, in parts (the dry run, T5): what the check of a
     * document reads and the name of a sample.
     *
     * @param  list<int>  $ids  ascending
     * @return Generator<int, Document>
     */
    public function listedDocuments(User $user, array $ids): Generator
    {
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach ($this->access->listedFor(Document::query(), $user)->whereIn('documents.id', $chunk)->orderBy('documents.id')->get(self::CHECKED) as $document) {
                yield $document;
            }
        }
    }

    /**
     * Locks the row of one document of a change for its processing (T7, steps 1 and 2) and gives it back while the
     * actor still finds it in the list; null for a document gone from the list or missing (not_found). Call it inside
     * the transaction of the document, after the locks of the change and its item.
     */
    public function lockForChange(User $actor, int $documentId): ?Document
    {
        $document = Document::query()->lockForUpdate()->find($documentId);

        return $document !== null && $this->access->listedFor(Document::query()->whereKey($documentId), $actor)->exists() ? $document : null;
    }

    /**
     * The fingerprint of a selection (T4): SHA-256 of the ids ascending and of the canonical JSON of the action and its
     * value (keys sorted at every level, lists kept in their order). The same documents with the same action give the
     * same fingerprint; the count alone could be the same for other documents.
     *
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $subject  DocumentBatchAction::subject(), for an undo the id of the undone change
     */
    public static function fingerprint(array $ids, array $subject): string
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return hash('sha256', json_encode(['ids' => $ids, 'subject' => self::canonical($subject)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * The value with the keys of every map sorted; a list keeps its order.
     */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
