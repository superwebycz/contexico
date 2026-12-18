<?php

namespace App\Documents;

use App\Models\DocumentType;
use App\Models\DocumentTypeLinking;
use App\Search\DateTokens;
use App\Search\DocumentSearch;
use App\Search\RelationQuery;
use App\Search\SearchQuery;
use App\Search\TextFolder;

/**
 * How the core reads a mention of another document without a number that a module quoted (milestone 19, part B2). The
 * quote is kept clean (no tags, no control or bidi characters, whitespace collapsed) and compared with the text cleaned
 * the same way; its dates are those DateTokens finds; its subject words are the words left after taking away the dates,
 * the words of the types (the names and Slova pro hledání of the active types, as the Search page reads them), the words
 * a search query reads itself (RelationQuery), the InnoDB stopwords, the words that join a date or a reference to the
 * document ("ze dne", "dle", "na základě", "dated", "under") and the words too short or too long for the full text.
 * Never a document: the candidates are looked for by DocumentLinks.
 */
class RelationHints
{
    /**
     * At most this many mentions in one suggestion of a module.
     */
    public const MAX = 5;

    /**
     * At most this many candidates of a mention shown, best first, with "a další — upřesněte ručně" below them when there
     * are more (decision 3 of milestone 19: a deviation for the user to approve; all of them otherwise).
     */
    public const SHOWN = 10;

    /**
     * Control, zero-width and bidi characters: never stored in a quote (a quote is shown, and bidi characters could make
     * it read differently from the text).
     */
    private const INVISIBLE = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u';

    /**
     * Words that join a date or a reference to the document they name, folded (Czech and English).
     */
    private const CONNECTING = ['dne', 'ze', 'z', 'dle', 'podle', 'na', 'zaklade', 'zakladu', 'k', 'ke', 'o', 'v', 've', 's', 'se', 'uzavrene', 'uzavrena', 'uzavrenou', 'uzavreni', 'zneni',
        'dated', 'under', 'of', 'on', 'pursuant', 'according', 'per', 'signed', 'concluded', 'from', 'to', 'as', 'in', 'into', 'the', 'a', 'an'];

    /**
     * @var array<int, list<string>>|null
     */
    private ?array $vocabulary = null;

    /**
     * The quote as it is stored and shown: tags, control, zero-width and bidi characters out, whitespace collapsed.
     */
    public static function clean(string $quote): string
    {
        return self::flatten(strip_tags($quote));
    }

    /**
     * A text cleaned like a quote (without taking tags out), for finding a quote in it.
     */
    public static function flatten(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace(self::INVISIBLE, ' ', $text)));
    }

    /**
     * The subject words of a quote by the types of this installation.
     *
     * @return list<string>
     */
    public function subjectWords(string $quote): array
    {
        return self::words($quote, $this->vocabulary(), DocumentSearch::minTokenSize());
    }

    /**
     * The subject words of a quote, as written, each once (pure).
     *
     * @param  array<int, list<string>>  $vocabulary  type id => its words
     * @return list<string>
     */
    public static function words(string $quote, array $vocabulary, int $minTokenSize): array
    {
        $maxToken = (int) config('contexico.search.max_token_size');
        $rest = DateTokens::inQuery(str_replace('"', ' ', $quote))['rest'];
        $words = [];
        foreach (RelationQuery::parse($rest, $vocabulary)->subject as $word) {
            $folded = TextFolder::fold($word);
            if (mb_strlen($word) < $minTokenSize || mb_strlen($word) > $maxToken || RelationQuery::isQueryWord($word)
                || in_array(mb_strtolower($word), SearchQuery::STOPWORDS, true) || in_array($folded, self::CONNECTING, true)) {
                continue;
            }
            $words[$folded] ??= $word;
        }

        return array_values($words);
    }

    /**
     * The words of the types: the Slova pro hledání and the names of the active types, without the words a query reads
     * itself (as LinkedSearch::typeWords, for every type: the subject words never depend on who reads them).
     *
     * @return array<int, list<string>>
     */
    public function vocabulary(): array
    {
        if ($this->vocabulary !== null) {
            return $this->vocabulary;
        }
        $words = [];
        foreach (DocumentTypeLinking::query()->whereHas('type', fn ($q) => $q->where('active', true))->get(['document_type_id', 'search_words']) as $settings) {
            $words[$settings->document_type_id] = array_values($settings->search_words);
        }
        foreach (DocumentType::query()->where('active', true)->orderBy('id')->get(['id', 'name']) as $type) {
            $words[$type->id] = [...($words[$type->id] ?? []), $type->name];
        }

        return $this->vocabulary = array_map(fn (array $list) => array_values(array_filter($list, fn (string $word) => ! RelationQuery::isQueryWord($word))), $words);
    }
}
