<?php

namespace SemanticPrototype;

/**
 * Splits a text into chunks of roughly minWords–maxWords words along paragraphs; a heading of an article
 * ("Článek 3", "Čl. II", "Article 4", "§ 5") starts a new chunk once the current one is long enough. Only byte
 * offsets into the original text are returned — the text itself is never stored.
 */
final class Chunker
{
    private const HEADING = '/^\s*(článek|čl\.|article|§)\s*[0-9ivxlc]+\b/iu';

    public function __construct(private readonly int $minWords = 200, private readonly int $maxWords = 500)
    {
        if ($minWords < 1 || $maxWords < $minWords) {
            throw new \InvalidArgumentException('Chunk sizes must satisfy 1 <= min <= max.');
        }
    }

    /**
     * @return list<array{start: int, end: int, words: int}>
     */
    public function split(string $text): array
    {
        $chunks = [];
        $current = null;

        foreach ($this->blocks($text) as $block) {
            $heading = preg_match(self::HEADING, substr($text, $block['start'], $block['end'] - $block['start'])) === 1;
            if ($current !== null && ($this->maxWords < $current['words'] + $block['words'] || ($heading && $current['words'] >= $this->minWords))) {
                $chunks[] = $current;
                $current = null;
            }
            if ($block['words'] > $this->maxWords) {
                foreach ($this->sentenceGroups($text, $block) as $group) {
                    $chunks[] = $group;
                }

                continue;
            }
            $current = $current === null ? $block : ['start' => $current['start'], 'end' => $block['end'], 'words' => $current['words'] + $block['words']];
            if ($current['words'] >= $this->maxWords) {
                $chunks[] = $current;
                $current = null;
            }
        }
        if ($current !== null) {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * Paragraphs separated by blank lines; a heading line starts a paragraph of its own.
     *
     * @return list<array{start: int, end: int, words: int}>
     */
    private function blocks(string $text): array
    {
        $blocks = [];
        $start = null;
        $end = 0;
        $offset = 0;

        foreach (preg_split('/(?<=\n)/', $text) ?: [] as $line) {
            $blank = trim($line) === '';
            if ($start !== null && ($blank || preg_match(self::HEADING, $line) === 1)) {
                $blocks[] = ['start' => $start, 'end' => $end, 'words' => self::words(substr($text, $start, $end - $start))];
                $start = null;
            }
            if (! $blank) {
                $start ??= $offset + (strlen($line) - strlen(ltrim($line)));
                $end = $offset + strlen(rtrim($line));
            }
            $offset += strlen($line);
        }
        if ($start !== null) {
            $blocks[] = ['start' => $start, 'end' => $end, 'words' => self::words(substr($text, $start, $end - $start))];
        }

        return array_values(array_filter($blocks, fn (array $block) => $block['words'] > 0));
    }

    /**
     * A paragraph longer than maxWords, cut after sentences (or after maxWords words when it has none).
     *
     * @param  array{start: int, end: int, words: int}  $block
     * @return list<array{start: int, end: int, words: int}>
     */
    private function sentenceGroups(string $text, array $block): array
    {
        $part = substr($text, $block['start'], $block['end'] - $block['start']);
        preg_match_all('/\S+/u', $part, $tokens, PREG_OFFSET_CAPTURE);
        $groups = [];
        $groupStart = null;
        $count = 0;
        $last = 0;

        foreach ($tokens[0] as [$word, $position]) {
            $groupStart ??= $position;
            $count++;
            $last = $position + strlen($word);
            $sentenceEnd = preg_match('/[.!?…]["»“)]?$/u', $word) === 1;
            if ($count >= $this->maxWords || ($sentenceEnd && $count >= $this->minWords)) {
                $groups[] = ['start' => $block['start'] + $groupStart, 'end' => $block['start'] + $last, 'words' => $count];
                $groupStart = null;
                $count = 0;
            }
        }
        if ($groupStart !== null) {
            $groups[] = ['start' => $block['start'] + $groupStart, 'end' => $block['start'] + $last, 'words' => $count];
        }

        return $groups;
    }

    public function describe(): string
    {
        return "{$this->minWords}-{$this->maxWords} words";
    }

    public static function words(string $text): int
    {
        return (int) preg_match_all('/\S+/u', $text);
    }
}
