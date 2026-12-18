<?php

namespace App\Search;

use App\Documents\DocumentAccess;
use App\Documents\DocumentLinks;
use App\Documents\DocumentListCriteria;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentTypeLinking;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Search with links between documents (milestone 18, part F). A document number in the query is looked up whole in
 * the register among the documents the user finds in lists: the documents with that own number are the anchors (in
 * the results within the filters of the request) and the block "Propojené s …" lists their linked documents; without
 * an anchor the number is a required phrase, as in quotes. A sentence about links ("smlouva k faktuře FV-…",
 * "contract for this invoice") narrows the block to the types it names; its other words go to the full text among
 * those types (among the linked documents when it names no type), and with no other words the block is the whole
 * answer. A connector next to a number without a type looked for ("faktura FV-… k úhradě") is not such a sentence.
 * "Této/this" means the document the search was started from (context_document, used only for a sentence about links;
 * without it the demonstrative is a filler word); "Najít související" is a hard context (related_to), a number in the
 * query keeps only the linked documents with that number. A query about nothing of this searches as before.
 * Milestone 19 (parts A1, A2), only when the Search page asks for it: in such a query a word that is exactly the name
 * or a search word of an active type the user may see filters the results by that type (a chip the user removes, or
 * Hledat doslovně), the word leaves the full text and the other words are searched as before; another form of the
 * word (the same stem) is only offered; the offer (Hledat jen, only_type) makes such a word a chip of the offered type
 * like an exact word. Nothing is read in quotes, with Hledat doslovně or with a type chosen in the form. With a type filter (chip or form) the documents of that type linked with a document of another type that the
 * rest of the query finds are listed apart (Nalezeno přes souvislost).
 */
class LinkedSearch
{
    /**
     * At most this many documents found by the full text join the anchors of a query with a number.
     */
    public const MERGED = 100;

    /**
     * At most this many documents in the block Nalezeno přes souvislost.
     */
    public const THROUGH = 20;

    public function __construct(private readonly DocumentSearch $search, private readonly DocumentLinks $links, private readonly DocumentAccess $access) {}

    /**
     * The search words of the types with Propojení settings the user may see.
     *
     * @return array<int, list<string>>
     */
    public function vocabulary(User $user): array
    {
        $words = [];
        foreach (DocumentTypeLinking::query()->whereHas('type', fn ($q) => $q->where('active', true))->get(['document_type_id', 'search_words']) as $settings) {
            if ($user->isAdmin() || $this->access->allowsType($user, $settings->document_type_id)) {
                $words[$settings->document_type_id] = array_values($settings->search_words);
            }
        }

        return $words;
    }

    /**
     * The words read as types when the Search page asks for it (milestone 19, part A1): the search words and the names
     * of the active types the user may see, without the words the query reads itself.
     *
     * @return array<int, list<string>>
     */
    public function typeWords(User $user, ?DocumentListCriteria $criteria = null): array
    {
        $words = $this->vocabulary($user);
        foreach (DocumentType::query()->where('active', true)->orderBy('id')->get(['id', 'name']) as $type) {
            if ($user->isAdmin() || $this->access->allowsType($user, $type->id)) {
                $words[$type->id] = [...($words[$type->id] ?? []), $type->name];
            }
        }
        $group = $criteria?->typesOfGroup();
        if ($group !== null) {
            $words = array_intersect_key($words, array_flip($group));
        }

        return array_map(fn (array $list) => array_values(array_filter($list, fn (string $word) => ! RelationQuery::isQueryWord($word))), $words);
    }

    /**
     * @return array{hits: LengthAwarePaginator<int, SearchHit>, linked: list<array{anchor: array<string, mixed>, related: list<array<string, mixed>>}>, context: array<string, mixed>|null, context_needed: bool, searched_text: bool, type_chips: list<array<string, mixed>>, type_offers: list<array<string, mixed>>, found_through: list<array<string, mixed>>}|null
     *                                                                                                                                                                                                                                                                                                                                                                   null when nothing in the query can be searched
     */
    public function run(User $user, string $text, ?Document $hard, ?Document $soft, SearchFilters $filters, int $perPage, int $page, bool $typeWords = false, bool $literal = false, ?int $onlyType = null): ?array
    {
        $query = RelationQuery::parse($text, $this->vocabulary($user));
        $context = null;
        $anchors = collect();
        if ($hard !== null) {
            $anchors = collect([$hard]);
            $context = $hard;
        } elseif ($query->numbers !== []) {
            $types = $query->isRelation() ? $query->anchorTypes : $query->namedTypes();
            $anchors = $this->links->anchors($user, $query->canonicals(), $types);
            if ($anchors->isEmpty() && $types !== [] && ! $query->isRelation()) {
                $anchors = $this->links->anchors($user, $query->canonicals(), []);
            }
        } elseif ($soft !== null && $query->aboutLinks()) {
            $anchors = collect([$soft]);
            $context = $soft;
        }
        $anchorIds = array_values($anchors->pluck('id')->map(fn ($id) => (int) $id)->all());
        $relation = $context !== null || ($anchors->isNotEmpty() && $query->isRelation() && ($query->targetTypes !== [] || $query->rest === []));
        $targets = $relation ? $query->targetTypes : [];

        $linked = [];
        if ($anchors->isNotEmpty()) {
            $related = $this->links->linkedWith($user, $anchorIds, $targets, $filters->criteria);
            if ($hard !== null && $query->numbers !== []) {
                $numbered = $this->links->ownNumbersAmong(array_values(array_map(fn (array $row) => (int) $row['id'], $related[$hard->id] ?? [])), $query->canonicals());
                $related[$hard->id] = array_values(array_filter($related[$hard->id] ?? [], fn (array $row) => isset($numbered[(int) $row['id']])));
            }
            foreach ($anchors as $anchor) {
                $linked[] = ['anchor' => $this->links->describe($anchor), 'related' => $related[$anchor->id] ?? []];
            }
        }

        $searched = true;
        $chips = [];
        $offers = [];
        $through = [];
        if ($relation) {
            $relatedIds = array_values(array_unique(array_merge(...array_map(fn (array $block) => array_map(fn (array $row) => (int) $row['id'], $block['related']), $linked))));
            $rest = SearchQuery::parse(implode(' ', $query->rest), DocumentSearch::minTokenSize());
            $searched = ! $rest->isEmpty();
            $hits = $searched
                ? $this->search->paginate($user, $rest, $filters->limitedTo($hard !== null || $targets === [] ? $relatedIds : null, $targets === [] ? null : $targets), $perPage, $page)
                : self::empty($perPage, $page);
        } elseif ($anchors->isNotEmpty()) {
            $matched = array_merge(...array_values($this->links->ownNumbersAmong($anchorIds, $query->canonicals())));
            $unmatched = array_values(array_diff($query->canonicals(), $matched));
            $more = $query->rest !== [] ? $query->fullText(withNumbers: true) : ($unmatched === [] ? '' : $query->numberPhrases($unmatched));
            $hits = $this->anchorsThen($user, $this->search->linkHits($user, $anchorIds, $filters), $more, $filters, $perPage, $page);
            $searched = $more !== '';
        } elseif ($query->numbers !== []) {
            $hits = $this->fullText($user, $query->fullText(withNumbers: true), $filters, $perPage, $page);
        } elseif ($typeWords && ! $query->demonstrative) {
            $read = $literal || $filters->documentTypeId !== null || str_contains($text, '"') ? null : $this->readTypes($user, $text, $onlyType, $filters->criteria);
            $types = $read === null ? [] : $read['types'];
            $rest = SearchQuery::parse($read === null || $read['types'] === [] ? $text : $read['rest'], DocumentSearch::minTokenSize());
            $typed = $types === [] ? $filters : $filters->limitedTo(null, $types);
            $searched = ! $rest->isEmpty();
            $hits = $searched ? $this->search->paginate($user, $rest, $typed, $perPage, $page) : ($types === [] ? null : self::empty($perPage, $page));
            $chips = $read === null ? [] : $read['chips'];
            $offers = $read === null ? [] : $read['offers'];
            $limit = $types !== [] ? $types : ($filters->documentTypeId === null ? [] : [$filters->documentTypeId]);
            $through = $searched && $limit !== [] ? $this->foundThrough($user, $rest, $typed, $limit) : [];
        } else {
            $hits = $this->fullText($user, $query->demonstrative ? $query->plainText() : $text, $filters, $perPage, $page);
        }

        if ($hits === null) {
            return null;
        }

        return [
            'hits' => $hits,
            'linked' => $linked,
            'context' => $context === null ? null : $this->links->describe($context),
            'context_needed' => $query->demonstrative && $context === null && $hard === null && $query->numbers === [],
            'searched_text' => $searched,
            'type_chips' => $chips,
            'type_offers' => $offers,
            'found_through' => $through,
        ];
    }

    /**
     * The type words of a query (milestone 19, part A1), read with the names of the types: the types to filter by (an
     * exact name or search word; one chip per word, a word of several types gives one chip with all of them), the rest
     * of the query for the full text without them and without the filler words it starts with ("hledám", "find
     * all"), and the types offered for another form of such a word (the same stem without diacritics,
     * SearchQuery::foldedStem), which are not applied. An offered type the user chose (Hledat jen: only_type) is applied
     * like an exact word: the words of the query offering it become its chip and leave the full text; a type that is
     * not offered for the query is ignored.
     *
     * @return array{types: list<int>, rest: string, chips: list<array<string, mixed>>, offers: list<array<string, mixed>>}
     */
    private function readTypes(User $user, string $text, ?int $onlyType = null, ?DocumentListCriteria $criteria = null): array
    {
        $vocabulary = $this->typeWords($user, $criteria);
        $parsed = RelationQuery::parse($text, $vocabulary);
        $groups = [];
        foreach ($parsed->typeMatches as $match) {
            $ids = array_values(array_unique(array_map('intval', $match['types'])));
            sort($ids);
            $groups[implode(',', $ids)] ??= ['words' => [], 'types' => $ids];
            $groups[implode(',', $ids)]['words'][] = $match['text'];
        }
        $applied = array_values(array_unique(array_merge(...array_values(array_column($groups, 'types')))));

        $stems = [];
        foreach ($vocabulary as $typeId => $words) {
            foreach ($words as $word) {
                if (preg_match('/^\p{L}+$/u', $word) === 1 && preg_match('/^\p{Lu}{2,}$/u', $word) !== 1) {
                    $stems[SearchQuery::foldedStem($word)][] = (int) $typeId;
                }
            }
        }
        $offered = [];
        $chosen = [];
        $rest = [];
        foreach ($parsed->subject as $word) {
            $offers = preg_match('/^\p{L}+$/u', $word) === 1 ? array_values(array_diff($stems[SearchQuery::foldedStem($word)] ?? [], $applied)) : [];
            array_push($offered, ...$offers);
            if ($onlyType !== null && in_array($onlyType, $offers, true)) {
                $chosen[] = $word;
            } else {
                $rest[] = $word;
            }
        }
        $offered = array_values(array_unique($offered));
        if ($onlyType !== null && $chosen !== []) {
            $groups[(string) $onlyType] = ['words' => $chosen, 'types' => [$onlyType]];
            $applied = array_values(array_unique([...$applied, $onlyType]));
            $offered = array_values(array_diff($offered, [$onlyType]));
        }

        $types = DocumentType::query()->whereIn('id', [...$applied, ...$offered])->get(['id', 'name', 'color', 'icon'])->keyBy('id');
        $describe = fn (array $ids) => array_values(array_filter(array_map(
            fn (int $id) => ($type = $types->get($id)) instanceof DocumentType ? ['id' => $type->id, 'name' => $type->name, 'color' => $type->color, 'icon' => $type->icon] : null,
            $ids,
        )));

        return [
            'types' => $applied,
            'rest' => implode(' ', $rest),
            'chips' => array_values(array_map(fn (array $group) => ['words' => $group['words'], 'document_types' => $describe($group['types'])], $groups)),
            'offers' => $describe($offered),
        ];
    }

    /**
     * Nalezeno přes souvislost (milestone 19, part A2): the rest of the query among the documents of the other types
     * (at most MERGED, best first), and the documents of the filtered types linked with them that are not direct hits.
     *
     * @param  list<int>  $typeIds
     * @return list<array<string, mixed>>
     */
    private function foundThrough(User $user, SearchQuery $rest, SearchFilters $typed, array $typeIds): array
    {
        $others = array_values(array_map('intval', DocumentType::query()->whereNotIn('id', $typeIds)->pluck('id')->all()));
        if ($others === []) {
            return [];
        }
        $via = $this->search->rankedIds($user, $rest, new SearchFilters(typeIds: $others), self::MERGED);

        return $this->links->foundThrough($user, $via, $typeIds, $typed->departmentId, $typed->status,
            fn (array $ids) => $this->search->rankedIds($user, $rest, $typed->limitedTo($ids, $typed->typeIds), count($ids)), self::THROUGH, $typed->criteria);
    }

    /**
     * The anchors found by their numbers first, then what the full text finds for the other words and the numbers as
     * required phrases (or for the numbers that have no anchor), one list for paging (at most MERGED of the latter).
     *
     * @param  list<SearchHit>  $anchorHits
     * @return LengthAwarePaginator<int, SearchHit>
     */
    private function anchorsThen(User $user, array $anchorHits, string $more, SearchFilters $filters, int $perPage, int $page): LengthAwarePaginator
    {
        if ($more === '') {
            return self::page($this->inChosenOrder($anchorHits, $filters), $perPage, $page);
        }
        $extra = $this->fullText($user, $more, $filters, self::MERGED, 1);
        $seen = array_map(fn (SearchHit $hit) => $hit->document->id, $anchorHits);
        foreach ($extra === null ? [] : $extra->items() as $hit) {
            if (! in_array($hit->document->id, $seen, true)) {
                $anchorHits[] = $hit;
                $seen[] = $hit->document->id;
            }
        }

        return self::page($this->inChosenOrder($anchorHits, $filters), $perPage, $page);
    }

    /**
     * The anchors and the full text in the order the user chose in the Dokumenty list (milestone 24); without one the
     * anchors stay first.
     *
     * @param  list<SearchHit>  $hits
     * @return list<SearchHit>
     */
    private function inChosenOrder(array $hits, SearchFilters $filters): array
    {
        if ($filters->order === null) {
            return $hits;
        }
        $byId = [];
        foreach ($hits as $hit) {
            $byId[$hit->document->id] = $hit;
        }

        return array_values(array_map(fn (int $id) => $byId[$id], $this->search->inOrder(array_keys($byId), $filters->order)));
    }

    /**
     * Whether a text of the Dokumenty list has something to search (milestone 24, the rule of SearchRequest::after()):
     * a usable word, a document number of the register, or, when type words are read, nothing but a type word that is
     * not a sentence about links of milestone 18.
     */
    public function hasSomethingToSearch(User $user, string $text, bool $readsTypes, bool $softContext, ?DocumentListCriteria $criteria = null): bool
    {
        if (! SearchQuery::parse($text, DocumentSearch::minTokenSize())->isEmpty() || RelationQuery::parse($text, [])->numbers !== []) {
            return true;
        }
        if (! $readsTypes) {
            return false;
        }
        $query = RelationQuery::parse($text, $this->vocabulary($user));

        return ! $query->demonstrative && ! ($softContext && $query->aboutLinks()) && RelationQuery::parse($text, $this->typeWords($user, $criteria))->typeMatches !== [];
    }

    /**
     * @return LengthAwarePaginator<int, SearchHit>|null
     */
    private function fullText(User $user, string $text, SearchFilters $filters, int $perPage, int $page): ?LengthAwarePaginator
    {
        $parsed = SearchQuery::parse($text, DocumentSearch::minTokenSize());

        return $parsed->isEmpty() ? null : $this->search->paginate($user, $parsed, $filters, $perPage, $page);
    }

    /**
     * @return LengthAwarePaginator<int, SearchHit>
     */
    private static function empty(int $perPage, int $page): LengthAwarePaginator
    {
        return new LengthAwarePaginator([], 0, $perPage, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]);
    }

    /**
     * @param  list<SearchHit>  $hits
     * @return LengthAwarePaginator<int, SearchHit>
     */
    private static function page(array $hits, int $perPage, int $page): LengthAwarePaginator
    {
        return new LengthAwarePaginator(array_values(array_slice($hits, ($page - 1) * $perPage, $perPage)), count($hits), $perPage, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]);
    }
}
