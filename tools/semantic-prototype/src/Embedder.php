<?php

namespace SemanticPrototype;

interface Embedder
{
    public function name(): string;

    /**
     * Normalized embeddings in the order of the texts; $query = true for a search query, false for a chunk.
     *
     * @param  list<string>  $texts
     * @return list<list<float>>
     */
    public function embed(array $texts, bool $query): array;
}
