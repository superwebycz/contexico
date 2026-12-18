<?php

namespace App\Search;

use App\Models\Document;

final class SearchHit
{
    /**
     * @param  list<array{source: string, file_id?: int, name?: string}>  $matchedIn
     * @param  list<array{text: string, match: bool}>  $snippet
     */
    public function __construct(
        public readonly Document $document,
        public readonly array $matchedIn,
        public readonly array $snippet,
    ) {}
}
