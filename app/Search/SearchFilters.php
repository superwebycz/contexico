<?php

namespace App\Search;

use App\Documents\DocumentListCriteria;

final class SearchFilters
{
    /**
     * @param  list<int>|null  $documentIds
     * @param  list<int>|null  $typeIds
     * @param  array{0: string, 1: 'asc'|'desc'}|null  $order
     */
    public function __construct(
        public readonly ?int $documentTypeId = null,
        public readonly ?int $departmentId = null,
        public readonly ?string $status = null,
        public readonly ?array $documentIds = null,
        public readonly ?array $typeIds = null,
        public readonly ?DocumentListCriteria $criteria = null,
        public readonly ?array $order = null,
    ) {}

    /**
     * The same filters, also limited to some documents and types (search about links, milestone 18).
     *
     * @param  list<int>|null  $documentIds
     * @param  list<int>|null  $typeIds
     */
    public function limitedTo(?array $documentIds, ?array $typeIds): self
    {
        return new self($this->documentTypeId, $this->departmentId, $this->status, $documentIds, $typeIds, $this->criteria, $this->order);
    }
}
