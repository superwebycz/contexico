<?php

namespace SemanticPrototype;

use App\Search\TextFolder;

/**
 * Deterministic embedder for tests: every word (lower case, without diacritics) adds to one hashed dimension.
 * Texts sharing words are similar; nothing leaves the process.
 */
final class FakeEmbedder implements Embedder
{
    public function __construct(private readonly int $dimensions = 64) {}

    public function name(): string
    {
        return 'fake-'.$this->dimensions;
    }

    public function embed(array $texts, bool $query): array
    {
        return array_map(function (string $text) {
            $vector = array_fill(0, $this->dimensions, 0.0);
            preg_match_all('/[\p{L}\p{N}]+/u', self::fold($text), $words);
            foreach ($words[0] as $word) {
                $hash = crc32($word);
                $vector[$hash % $this->dimensions] += ($hash >> 16) % 2 === 0 ? 1.0 : -1.0;
            }

            return Vectors::normalize(array_values($vector));
        }, $texts);
    }

    public static function fold(string $text): string
    {
        return TextFolder::fold($text);
    }
}
