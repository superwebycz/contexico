<?php

namespace App\Search;

use App\Documents\ReferenceNumbers;

/**
 * A search query read for links between documents (milestone 18, part F), fixed rules in PHP, Czech and English:
 * document numbers whole ("FV-2026-0042" stays one number), the words people call document types (the Slova pro
 * hledání of the types the user may see), connectors ("k", "ke", "pro", "for", "of", "related to"), demonstratives
 * ("této", "this") and filler words ("chci najít", "find", "show me"); a word names every type that has it. A type
 * word right after a demonstrative or right before a number (labels such as "č." or "no." may stand between) names
 * the anchor's type; the other type
 * words name the types looked for. A lower case word before the digits of a number joins it only when it is not a
 * connector, a preposition, a label, a month or a year word ("linked to 2026-1042", "za rok 2025"); a search word
 * written in capitals ("PO") matches only in capitals. A date inside a number ("SML-2024-05-01") stays part of the
 * number. What is left goes to the full text. Pure: no database, no documents.
 */
final class RelationQuery
{
    private const CONNECTORS = ['k', 'ke', 'ku', 'pro', 'u', 'for', 'of', 'to', 'related', 'linked'];

    private const DEMONSTRATIVES = ['teto', 'tohoto', 'tomuto', 'tento', 'tuto', 'toto', 'tato', 'tyto', 'techto', 'this', 'these'];

    private const FILLERS = [
        'chci', 'chtel', 'chtela', 'bych', 'najit', 'najdi', 'hledam', 'hledat', 'hledej', 'zobraz', 'zobrazit', 'ukaz', 'ukazat', 'potrebuji', 'potrebuju',
        'vsechny', 'vsechna', 'vsechno', 'a', 'i', 'mi', 'prosim', 'souvisejici', 'souvisejicich', 'doklad', 'doklady', 'dokladu', 'dokument', 'dokumenty',
        'find', 'show', 'me', 'want', 'all', 'please', 'and', 'the', 'an', 'my', 'get', 'give', 'search', 'documents', 'document', 'with',
    ];

    /**
     * Words that only say "number" before a number ("č.", "číslo", "no.", "nr"); skipped like fillers.
     */
    private const NUMBER_LABELS = ['c', 'cislo', 'cisla', 'cislem', 'no', 'nr', 'num', 'number'];

    /**
     * Words that never join the digits after them into a document number.
     */
    private const NOT_A_PREFIX = ['na', 'za', 'po', 'od', 'do', 'ke', 've', 'se', 'ze', 'pred', 'nad', 'pod', 'mezi', 'dle', 'podle', 'bez', 'pri', 'dne', 'den',
        'rok', 'roku', 'roce', 'year', 'years', 'in', 'on', 'at', 'by', 'from', 'per', 'since', 'until'];

    /**
     * @param  list<array{token: string, canonical: string}>  $numbers  document numbers written in the query
     * @param  list<int>  $targetTypes  types looked for
     * @param  list<int>  $anchorTypes  types of the anchor
     * @param  list<string>  $rest  words left for the full text, as written
     * @param  list<string>  $typeWords  the type words, as written
     * @param  list<array{text: string, types: list<int>}>  $typeMatches  the type words with the types each names
     * @param  list<string>  $subject  the words for the full text when type words are read (milestone 19, part A1): all but the numbers, the type words and the filler words the query starts with ("hledám", "find all"), as written
     */
    private function __construct(
        public readonly array $numbers,
        public readonly array $targetTypes,
        public readonly array $anchorTypes,
        public readonly bool $connector,
        public readonly bool $demonstrative,
        public readonly array $rest,
        public readonly string $original,
        private readonly array $typeWords = [],
        public readonly array $typeMatches = [],
        public readonly array $subject = [],
    ) {}

    /**
     * @param  array<int, list<string>>  $vocabulary  type id => its search words
     */
    public static function parse(string $query, array $vocabulary): self
    {
        $phrases = [];
        foreach ($vocabulary as $typeId => $words) {
            foreach ($words as $word) {
                $exact = preg_match('/^\p{Lu}{2,}$/u', $word) === 1;
                $folded = self::wordsOf($exact ? $word : TextFolder::fold($word));
                if ($folded !== []) {
                    $key = ($exact ? '=' : '~').implode(' ', $folded);
                    $phrases[$key] ??= ['words' => $folded, 'types' => [], 'exact' => $exact];
                    $phrases[$key]['types'][] = (int) $typeId;
                }
            }
        }
        $phrases = array_values($phrases);
        usort($phrases, fn (array $a, array $b) => count($b['words']) <=> count($a['words']));

        $stream = [];
        $cursor = 0;
        $withoutQuotes = (string) preg_replace_callback('/"[^"]*"/u', fn (array $m) => str_repeat(' ', mb_strlen($m[0])), $query);
        ['text' => $quoted, 'dates' => $dates] = self::blankDates($withoutQuotes);
        foreach (self::numberTokens($quoted) as $found) {
            if (! self::isNumber($found['token'])) {
                continue;
            }
            foreach (self::wordsOf(mb_substr($quoted, $cursor, $found['offset'] - $cursor)) as $word) {
                $stream[] = ['kind' => 'word', 'text' => $word];
            }
            $stream[] = ['kind' => 'number', 'text' => $found['token']];
            $cursor = $found['offset'] + $found['length'];
        }
        foreach (self::wordsOf(mb_substr($quoted, $cursor)) as $word) {
            $stream[] = ['kind' => 'word', 'text' => $word];
        }

        $items = [];
        for ($i = 0, $count = count($stream); $i < $count; $i++) {
            if ($stream[$i]['kind'] === 'number') {
                $items[] = $stream[$i];

                continue;
            }
            foreach ($phrases as $phrase) {
                $length = count($phrase['words']);
                $slice = array_slice($stream, $i, $length);
                if (count($slice) === $length && array_filter($slice, fn (array $item) => $item['kind'] !== 'word') === []
                    && array_map(fn (array $item) => $phrase['exact'] ? $item['text'] : TextFolder::fold($item['text']), $slice) === $phrase['words']) {
                    $items[] = ['kind' => 'type', 'text' => implode(' ', array_column($slice, 'text')), 'types' => array_values(array_unique($phrase['types'])), 'length' => $length];
                    $i += $length - 1;

                    continue 2;
                }
            }
            $items[] = $stream[$i];
        }
        $items = self::mergeTypes($items);

        $numbers = [];
        $targets = [];
        $anchors = [];
        $rest = [];
        $typeWords = [];
        $typeMatches = [];
        $connector = false;
        $demonstrative = false;
        foreach ($items as $index => $item) {
            if ($item['kind'] === 'number') {
                $numbers[] = ['token' => $item['text'], 'canonical' => ReferenceNumbers::canonical($item['text'])];

                continue;
            }
            if ($item['kind'] === 'type') {
                $typeWords[] = $item['text'];
                $typeMatches[] = ['text' => (string) $item['text'], 'types' => $item['types']];
                $before = $items[$index - 1] ?? null;
                $after = self::nextAfterLabels($items, $index);
                $anchor = ($before !== null && $before['kind'] === 'word' && in_array(TextFolder::fold($before['text']), self::DEMONSTRATIVES, true))
                    || ($after !== null && $after['kind'] === 'number');
                if ($anchor) {
                    array_push($anchors, ...$item['types']);
                } else {
                    array_push($targets, ...$item['types']);
                }

                continue;
            }
            $folded = TextFolder::fold($item['text']);
            if (in_array($folded, self::CONNECTORS, true)) {
                $connector = true;
            } elseif (in_array($folded, self::DEMONSTRATIVES, true)) {
                $demonstrative = true;
            } elseif (! in_array($folded, self::FILLERS, true) && ! in_array($folded, self::NUMBER_LABELS, true)) {
                $rest[] = $item['text'];
            }
        }
        $subject = [];
        $start = true;
        foreach ($items as $item) {
            $start = $start && $item['kind'] === 'word' && in_array(TextFolder::fold($item['text']), self::FILLERS, true);
            if (! $start && $item['kind'] === 'word') {
                $subject[] = $item['text'];
            }
        }
        preg_match_all('/"[^"]*"/u', $query, $phrasesInQuotes);

        return new self($numbers, array_values(array_unique($targets)), array_values(array_unique($anchors)), $connector, $demonstrative, [...$rest, ...$phrasesInQuotes[0], ...$dates], $query, $typeWords, $typeMatches,
            [...$subject, ...$phrasesInQuotes[0], ...$dates]);
    }

    /**
     * A word the query reads itself (a connector, a demonstrative, a filler or a word that only says "number"); such
     * a word is never the name of a type when the search reads type words (milestone 19, part A1).
     */
    public static function isQueryWord(string $word): bool
    {
        $words = self::wordsOf(TextFolder::fold($word));

        return count($words) === 1 && in_array($words[0], [...self::CONNECTORS, ...self::DEMONSTRATIVES, ...self::FILLERS, ...self::NUMBER_LABELS], true);
    }

    /**
     * A sentence about links: a connector or a demonstrative.
     */
    public function isRelation(): bool
    {
        return $this->connector || $this->demonstrative;
    }

    /**
     * A sentence about the links of the document the search started from: a demonstrative, or a connector with a type
     * word ("smlouva k faktuře"); a connector between ordinary words ("nábytek pro kancelář") is not one.
     */
    public function aboutLinks(): bool
    {
        return $this->demonstrative || ($this->connector && $this->namedTypes() !== []);
    }

    /**
     * Every type word of the query (targets and anchor types), for a query that is not about links.
     *
     * @return list<int>
     */
    public function namedTypes(): array
    {
        return array_values(array_unique([...$this->targetTypes, ...$this->anchorTypes]));
    }

    /**
     * @return list<string>
     */
    public function canonicals(): array
    {
        return array_values(array_unique(array_column($this->numbers, 'canonical')));
    }

    /**
     * The rest of the query for the full text; numbers without a document become required phrases.
     */
    public function fullText(bool $withNumbers): string
    {
        return implode(' ', [...$this->rest, ...($withNumbers ? array_map(fn (array $number) => '"'.$number['token'].'"', $this->numbers) : [])]);
    }

    /**
     * The numbers with the given canonical forms as required phrases, as written.
     *
     * @param  list<string>  $canonicals
     */
    public function numberPhrases(array $canonicals): string
    {
        return implode(' ', array_map(fn (array $number) => '"'.$number['token'].'"', array_values(array_filter($this->numbers, fn (array $number) => in_array($number['canonical'], $canonicals, true)))));
    }

    /**
     * The query for the full text when "this" has no document: the type words and the rest, without the words about
     * links (demonstratives, connectors, fillers).
     */
    public function plainText(): string
    {
        return implode(' ', [...$this->typeWords, ...$this->rest]);
    }

    /**
     * A token is a document number only when it is one by the linking rules; after a word and a space the digits
     * need at least three places ("dne 12" is a date, "PO 4183" a number).
     */
    private static function isNumber(string $token): bool
    {
        return ReferenceNumbers::acceptable($token) && (preg_match('/^\p{L}+ /u', $token) !== 1 || preg_match('/ \p{N}{3,}/u', $token) === 1);
    }

    /**
     * The number tokens of the query (the prefix in any case); a word that never starts a number is cut off and the
     * digits after it stand alone ("to 2026-1042" gives 2026-1042, "rok 2025" gives 2025).
     *
     * @return list<array{token: string, offset: int, length: int}>
     */
    private static function numberTokens(string $text): array
    {
        $tokens = [];
        foreach (ReferenceNumbers::tokens($text, anyCase: true) as $found) {
            if (preg_match('/^(\p{L}+) (\p{N}.*)$/us', $found['token'], $parts) === 1 && $parts[1] !== mb_strtoupper($parts[1]) && self::neverAPrefix(TextFolder::fold($parts[1]))) {
                $shift = $found['offset'] + mb_strlen($parts[1]) + 1;
                foreach (ReferenceNumbers::tokens($parts[2], anyCase: true) as $inner) {
                    $tokens[] = ['token' => $inner['token'], 'offset' => $shift + $inner['offset'], 'length' => $inner['length']];
                }

                continue;
            }
            $tokens[] = $found;
        }

        return $tokens;
    }

    private static function neverAPrefix(string $folded): bool
    {
        return in_array($folded, [...self::CONNECTORS, ...self::DEMONSTRATIVES, ...self::FILLERS, ...self::NUMBER_LABELS, ...self::NOT_A_PREFIX, ...SearchQuery::STOPWORDS], true)
            || DateTokens::isMonthName($folded);
    }

    /**
     * The dates of the query blanked out (they are never document numbers), except a date that is part of a number
     * with letters ("SML-2024-05-01").
     *
     * @return array{text: string, dates: list<string>}
     */
    private static function blankDates(string $text): array
    {
        $kept = [];
        $masked = $text;
        foreach (ReferenceNumbers::tokens($text) as $found) {
            if (preg_match('/\p{L}/u', $found['token']) === 1 && preg_match('/[\-\/._]/', $found['token']) === 1) {
                $offset = strlen(mb_substr($text, 0, $found['offset']));
                $kept[] = [$offset, $found['token']];
                $masked = substr_replace($masked, str_repeat('x', strlen($found['token'])), $offset, strlen($found['token']));
            }
        }
        $blanked = DateTokens::blank($masked);
        foreach ($kept as [$offset, $token]) {
            $blanked['text'] = substr_replace($blanked['text'], $token, $offset, strlen($token));
        }

        return $blanked;
    }

    /**
     * The item after a type word, skipping the words that only say "number" ("faktuře č. FV-…").
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>|null
     */
    private static function nextAfterLabels(array $items, int $index): ?array
    {
        for ($next = $index + 1; isset($items[$next]); $next++) {
            if ($items[$next]['kind'] !== 'word' || ! in_array(TextFolder::fold((string) $items[$next]['text']), self::NUMBER_LABELS, true)) {
                return $items[$next];
            }
        }

        return null;
    }

    /**
     * Consecutive type words joined by nothing in between ("objednávka smlouva") stay separate; this only collapses
     * the same type named twice in a row.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function mergeTypes(array $items): array
    {
        $merged = [];
        foreach ($items as $item) {
            $last = $merged[count($merged) - 1] ?? null;
            if ($last !== null && $last['kind'] === 'type' && $item['kind'] === 'type' && $last['types'] === $item['types']) {
                continue;
            }
            $merged[] = $item;
        }

        return $merged;
    }

    /**
     * @return list<string>
     */
    private static function wordsOf(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
