<?php

namespace App\Documents;

/**
 * The documents a bulk change chose (milestone 31, T4): how (ids or a filter), their ids ascending — the order of the
 * processing and the items of the change —, how many ticked ids the user does not find in the list (counted only,
 * never named, P-23) and, for a filter, its criteria in their canonical form only for the record. Immutable.
 */
final class DocumentBatchSelection
{
    /**
     * @param  string  $mode  DocumentBatch::SELECTION_IDS or SELECTION_FILTER
     * @param  list<int>  $ids  the documents of the list of the user, ascending
     * @param  int  $notFound  the ticked ids the user does not find in the list
     * @param  array<string, mixed>|null  $criteria  DocumentListCriteria::toParams() of a filter
     */
    public function __construct(
        public readonly string $mode,
        public readonly array $ids,
        public readonly int $notFound = 0,
        public readonly ?array $criteria = null,
    ) {}
}
