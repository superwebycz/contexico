<?php

namespace App\Search;

final class SearchQuery
{
    /**
     * InnoDB default stopwords (INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD). A required stopword
     * (+the*) makes MATCH return nothing, so such words are dropped like too short ones.
     */
    public const STOPWORDS = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];

    /**
     * @param  list<string>  $terms
     * @param  list<string>  $phrases
     * @param  list<list<string>>  $dates  every date written in the query: its canonical readings (DateTokens)
     */
    private function __construct(public readonly array $terms, public readonly array $phrases, public readonly array $dates = []) {}

    public static function parse(string $query, int $minTokenSize): self
    {
        $maxToken = (int) config('contexico.search.max_token_size');
        $usable = fn (string $word) => mb_strlen($word) >= $minTokenSize && mb_strlen($word) <= $maxToken && ! in_array(mb_strtolower($word), self::STOPWORDS, true);
        ['groups' => $dates, 'rest' => $query] = DateTokens::inQuery($query);

        preg_match_all('/"([^"]*)"/u', $query, $quoted);
        $phrases = [];

        foreach ($quoted[1] as $phrase) {
            $words = self::words($phrase);

            if ($words !== [] && array_filter($words, $usable) !== []) {
                $phrases[mb_strtolower(implode(' ', $words))] ??= implode(' ', $words);
            }
        }

        $terms = [];

        foreach (self::words((string) preg_replace('/"[^"]*"/u', ' ', $query)) as $word) {
            if ($usable($word)) {
                $terms[mb_strtolower($word)] ??= $word;
            }
        }

        return new self(array_values($terms), array_values($phrases), $dates);
    }

    /**
     * The same query with common endings cut off the words (variant F3): Czech case and plural endings and
     * English -ing, -ed, -es, -s, so that "tonerových" finds "tonerové" through the prefix "toner*". A stem keeps
     * at least four letters; words with digits and phrases in quotes stay exact. Vowel changes inside a word
     * (kukla × kukel) are not handled.
     */
    public function stemmed(): self
    {
        $terms = [];
        foreach ($this->terms as $term) {
            $stem = self::stem($term);
            $terms[mb_strtolower($stem)] ??= $stem;
        }

        return new self(array_values($terms), $this->phrases, $this->dates);
    }

    public const ENDINGS = ['ovými', 'ovému', 'ového', 'ových', 'ovou', 'ími', 'ích', 'ího', 'ímu', 'ými', 'ého', 'ému', 'ých', 'ách', 'ech', 'ami', 'ové', 'ová', 'ovi', 'ies', 'ing', 'ed', 'es', 'ům', 'em', 'ou', 'ým', 'ím', 'ů', 'y', 'u', 'a', 'e', 'i', 'é', 'á', 'í', 'ý', 'o', 's'];

    public static function stem(string $word): string
    {
        if (preg_match('/\d/u', $word) === 1) {
            return $word;
        }
        $lower = mb_strtolower($word);
        foreach (self::ENDINGS as $ending) {
            if (str_ends_with($lower, $ending) && mb_strlen($word) - mb_strlen($ending) >= 4) {
                return mb_substr($word, 0, mb_strlen($word) - mb_strlen($ending));
            }
        }

        return $word;
    }

    /**
     * The stem of a word without diacritics: the word and the endings folded alike (TextFolder), so that "smlouvě",
     * "smlouve", "smlouvách" and "smlouvach" share the stem of "smlouva" (milestone 19, part A1: another form of a type
     * word).
     */
    public static function foldedStem(string $word): string
    {
        $folded = TextFolder::fold($word);
        if (preg_match('/\d/u', $folded) === 1) {
            return $folded;
        }
        foreach (array_unique(array_map(TextFolder::fold(...), self::ENDINGS)) as $ending) {
            if (str_ends_with($folded, $ending) && mb_strlen($folded) - mb_strlen($ending) >= 4) {
                return mb_substr($folded, 0, mb_strlen($folded) - mb_strlen($ending));
            }
        }

        return $folded;
    }

    public function isEmpty(): bool
    {
        return $this->terms === [] && $this->phrases === [] && $this->dates === [];
    }

    public function boolean(): string
    {
        return implode(' ', [
            ...array_map(fn (string $term) => '+'.$term.'*', $this->terms),
            ...array_map(fn (string $phrase) => '+"'.$phrase.'"', $this->phrases),
        ]);
    }

    /**
     * One boolean expression per query token (word or phrase); a document must match every token,
     * each of them in any of its sources.
     *
     * @return list<string>
     */
    public function tokens(): array
    {
        return [
            ...array_map(fn (string $phrase) => '+"'.$phrase.'"', $this->phrases),
            ...array_map(fn (string $term) => '+'.$term.'*', $this->terms),
        ];
    }

    /**
     * Matches a source that contains at least one token (for matched_in).
     */
    public function anyToken(): string
    {
        return implode(' ', array_map(fn (string $token) => ltrim($token, '+'), $this->tokens()));
    }

    /**
     * @return list<string>
     */
    public function needles(): array
    {
        return [...$this->phrases, ...$this->terms];
    }

    /**
     * @return list<string>
     */
    public static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
