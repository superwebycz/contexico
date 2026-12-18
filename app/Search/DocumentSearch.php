<?php

namespace App\Search;

use App\Documents\DocumentAccess;
use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class DocumentSearch
{
    private const DOCUMENT_MATCH = 'MATCH(documents.name, documents.search_text) AGAINST (? IN BOOLEAN MODE)';

    private const FILE_MATCH = 'MATCH(t.content) AGAINST (? IN BOOLEAN MODE)';

    private const SUMMARY_MATCH = 'MATCH(documents.summary) AGAINST (? IN BOOLEAN MODE)';

    public function __construct(private readonly SnippetBuilder $snippets, private readonly DocumentAccess $access) {}

    public static function minTokenSize(): int
    {
        static $size = null;

        return $size ??= max(1, (int) (DB::selectOne('select @@innodb_ft_min_token_size as size')->size ?? 3));
    }

    /**
     * W in "best match of the name, metadata or attachments + W × match of the summary" (SEARCH_SUMMARY_WEIGHT).
     */
    public static function summaryWeight(): float
    {
        return max(0.0, (float) config('contexico.search.summary_weight'));
    }

    /**
     * The relations of a hit, with the columns a row of the Dokumenty list shows too (milestone 24: the list with a
     * searched text uses the documents of the hits as its rows).
     */
    public const RELATIONS = ['type:id,name,code,active,color,icon', 'department:id,name,active', 'author:id,name', 'firstFile:document_files.id,document_files.document_id,original_name,mime_type,thumbnail'];

    /**
     * @return LengthAwarePaginator<int, SearchHit>
     */
    public function paginate(?User $user, SearchQuery $query, SearchFilters $filters, int $perPage, int $page): LengthAwarePaginator
    {
        $query = $query->stemmed();
        $hits = $this->hits($user, $query, $filters);

        $rows = ($filters->order === null ? self::ranked($hits) : self::ordered($hits, $filters->order))
            ->select('h.document_id')
            ->selectRaw('COUNT(*) OVER () AS total_hits')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (object $row) => get_object_vars($row));

        $total = $rows->isNotEmpty() ? (int) $rows->first()['total_hits'] : ($page > 1 ? DB::query()->fromSub($hits, 'h')->count() : 0);
        $ids = array_values($rows->map(fn (array $row) => (int) $row['document_id'])->all());

        return new LengthAwarePaginator($this->hydrate($ids, $query), $total, $perPage, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]);
    }

    /**
     * The documents the query finds, best first as in paginate, at most $limit; only their ids, without snippets
     * (milestone 19: the documents of other types for Nalezeno přes souvislost, and which candidates are direct hits).
     *
     * @return list<int>
     */
    public function rankedIds(?User $user, SearchQuery $query, SearchFilters $filters, int $limit): array
    {
        return array_values(self::ranked($this->hits($user, $query->stemmed(), $filters))->limit($limit)->pluck('h.document_id')->map(fn (mixed $id) => (int) $id)->all());
    }

    /**
     * The documents that contain every word of the query (milestone 19, part B2: the subject words of a mention), each
     * word as a required term with its stem as a prefix (SearchQuery::stem — "rámcové" finds "Rámcová"; the required
     * phrases in quotes have no stem), as a subquery of their ids (document_id): all of them, for the caller to narrow
     * with its own conditions before it cuts anything.
     */
    public function withEveryWord(?User $user, SearchQuery $query, SearchFilters $filters): QueryBuilder
    {
        return DB::query()->fromSub($this->hits($user, $query->stemmed(), $filters, everyWord: true), 'h')->select('h.document_id');
    }

    /**
     * How many words of the query each document contains (each with its stem as a prefix, any one is enough), within
     * the filters, as a subquery with one row per document that contains one (document_id, matched) for the caller to
     * join and order by (milestone 19, part B2: the order of the candidates of a mention).
     */
    public function matchedWords(?User $user, SearchQuery $query, SearchFilters $filters): QueryBuilder
    {
        return DB::query()->fromSub($this->hits($user, $query->stemmed(), $filters), 'h')->select('h.document_id', 'h.matched');
    }

    /**
     * One row per document found (document_id, score, matched): every required token in some source; with $everyWord
     * every word of the query is required too (milestone 19).
     */
    private function hits(?User $user, SearchQuery $query, SearchFilters $filters, bool $everyWord = false): QueryBuilder
    {
        $branches = $this->branches($user, $query, $filters);
        $union = null;

        $optional = [count($query->phrases), count($query->phrases) + count($query->terms)];
        foreach ($branches as $index => $sources) {
            $required = $everyWord || $index < $optional[0] || $index >= $optional[1] ? 1 : 0;
            foreach ($sources as $source => $branch) {
                $branch->selectRaw("? AS token, ? AS required, '$source' AS source", [$index, $required]);
                $union = $union === null ? $branch : $union->unionAll($branch);
            }
        }

        abort_if($union === null, 422);

        $best = DB::query()->fromSub($union, 'u')
            ->selectRaw("document_id, token, MAX(required) AS required, COALESCE(MAX(CASE WHEN source <> 'summary' THEN score END), 0) + COALESCE(MAX(CASE WHEN source = 'summary' THEN score END), 0) AS score")
            ->groupBy('document_id', 'token');
        $hits = DB::query()->fromSub($best, 'b')->selectRaw('document_id, SUM(score) AS score, COUNT(*) AS matched')->groupBy('document_id');

        return $hits->havingRaw('SUM(required) = ?', [$everyWord ? count($branches) : count($query->phrases) + count($query->dates)]);
    }

    /**
     * The hits in an order the user chose in the Dokumenty list (milestone 24, a column of ListDocumentsRequest::SORTS),
     * the id in the same direction last.
     *
     * @param  array{0: string, 1: 'asc'|'desc'}  $order
     */
    private static function ordered(QueryBuilder $hits, array $order): QueryBuilder
    {
        return DB::query()->fromSub($hits, 'h')->join('documents as d', 'd.id', '=', 'h.document_id')
            ->orderBy('d.'.$order[0], $order[1])
            ->orderBy('d.id', $order[1]);
    }

    /**
     * The ids of documents already found, in an order the user chose in the Dokumenty list (milestone 24): the anchors
     * of a number and the full text merged into one list.
     *
     * @param  list<int>  $ids
     * @param  array{0: string, 1: 'asc'|'desc'}  $order
     * @return list<int>
     */
    public function inOrder(array $ids, array $order): array
    {
        return $ids === [] ? [] : array_values(Document::query()->whereIn('documents.id', $ids)
            ->orderBy('documents.'.$order[0], $order[1])->orderBy('documents.id', $order[1])
            ->pluck('documents.id')->map(fn (mixed $id) => (int) $id)->all());
    }

    /**
     * More matched tokens first, then the score, then newer documents.
     */
    private static function ranked(QueryBuilder $hits): QueryBuilder
    {
        return DB::query()->fromSub($hits, 'h')
            ->join('documents as d', 'd.id', '=', 'h.document_id')
            ->orderByDesc('h.matched')
            ->orderByDesc('h.score')
            ->orderByDesc('d.created_at')
            ->orderByDesc('d.id');
    }

    /**
     * Three FULLTEXT branches (name + metadata, attachment texts, summary) for every query token. A document
     * matches when every token is found in at least one of its sources; a phrase never spans two sources.
     * Then one branch for every date of the query (milestone 16): documents with one of its readings.
     *
     * @return list<array<'documents'|'files'|'summary'|'date', Builder<Document>>>
     */
    public function branches(?User $user, SearchQuery $query, SearchFilters $filters): array
    {
        $branches = [];

        foreach ($query->tokens() as $token) {
            $documents = $this->scoped($user, $filters)
                ->whereRaw(self::DOCUMENT_MATCH, [$token])
                ->selectRaw('documents.id AS document_id, '.self::DOCUMENT_MATCH.' AS score', [$token]);

            $files = $this->scoped($user, $filters)
                ->join('document_files as df', 'df.document_id', '=', 'documents.id')
                ->join('document_file_texts as t', 't.document_file_id', '=', 'df.id')
                ->whereNull('df.removed_at')
                ->where('t.status', 'done')
                ->whereRaw(self::FILE_MATCH, [$token])
                ->selectRaw('documents.id AS document_id, '.self::FILE_MATCH.' AS score', [$token]);

            $summary = $this->scoped($user, $filters)
                ->whereRaw(self::SUMMARY_MATCH, [$token])
                ->selectRaw('documents.id AS document_id, ? * '.self::SUMMARY_MATCH.' AS score', [self::summaryWeight(), $token]);

            $branches[] = ['documents' => $documents, 'files' => $files, 'summary' => $summary];
        }

        foreach ($query->dates as $readings) {
            $branches[] = ['date' => $this->scoped($user, $filters)
                ->whereExists(fn ($dates) => $dates->selectRaw('1')->from('document_dates as dd')->whereColumn('dd.document_id', 'documents.id')->whereIn('dd.date', $readings))
                ->selectRaw('documents.id AS document_id, 1 AS score')];
        }

        return $branches;
    }

    /**
     * Documents the user may see; without a user (a module client with search:read) the whole system.
     *
     * @return Builder<Document>
     */
    private function scoped(?User $user, SearchFilters $filters): Builder
    {
        $scoped = ($user === null ? $this->access->forModule(Document::query()) : $this->access->listedFor(Document::query(), $user))
            ->when($filters->documentTypeId !== null, fn (Builder $q) => $q->where('documents.document_type_id', $filters->documentTypeId))
            ->when($filters->departmentId !== null, fn (Builder $q) => $q->where('documents.department_id', $filters->departmentId))
            ->when($filters->status !== null, fn (Builder $q) => $q->where('documents.status', $filters->status))
            ->when($filters->documentIds !== null, fn (Builder $q) => $q->whereIn('documents.id', $filters->documentIds ?? []))
            ->when($filters->typeIds !== null, fn (Builder $q) => $q->whereIn('documents.document_type_id', $filters->typeIds ?? []));

        return $filters->criteria === null ? $scoped : $filters->criteria->narrow($scoped);
    }

    /**
     * Documents found through the register of numbers (milestone 18) as search hits, in the given order, within the
     * filters of the request.
     *
     * @param  list<int>  $ids
     * @return list<SearchHit>
     */
    public function linkHits(User $user, array $ids, SearchFilters $filters): array
    {
        $documents = $this->scoped($user, $filters)->with(self::RELATIONS)
            ->whereIn('documents.id', $ids)->get()->keyBy('id');

        $hits = [];
        foreach ($ids as $id) {
            $document = $documents->get($id);
            if ($document instanceof Document) {
                $hits[] = new SearchHit($document, [['source' => 'link']], []);
            }
        }

        return $hits;
    }

    /**
     * @param  list<int>  $ids
     * @return list<SearchHit>
     */
    private function hydrate(array $ids, SearchQuery $query): array
    {
        if ($ids === []) {
            return [];
        }

        $documents = Document::query()->with(self::RELATIONS)->whereIn('id', $ids)->get()->keyBy('id');
        $needles = $query->needles();
        $words = $needles !== [];
        $matchedOnDocument = $words ? Document::query()->whereIn('documents.id', $ids)->whereRaw(self::DOCUMENT_MATCH, [$query->anyToken()])->pluck('documents.id')->map(fn (mixed $id) => (int) $id)->all() : [];
        $datePattern = $query->dates === [] ? null : DateTokens::pattern(array_merge(...$query->dates));
        $searchText = Document::query()->whereIn('id', $datePattern === null ? $matchedOnDocument : $ids)->pluck('search_text', 'id');
        $matchedOnSummary = $words ? Document::query()->whereIn('documents.id', $ids)->whereRaw(self::SUMMARY_MATCH, [$query->anyToken()])->pluck('documents.id')->map(fn (mixed $id) => (int) $id)->all() : [];
        $fileRows = $words ? $this->fileRows($ids, TextFolder::pattern($needles)) : [];
        $dateFileRows = $datePattern === null ? [] : $this->fileRows($ids, $datePattern);
        $folded = array_map(TextFolder::fold(...), $needles);
        $hits = [];

        foreach ($ids as $id) {
            $document = $documents->get($id);

            if ($document === null) {
                continue;
            }

            $matched = [];
            $window = null;

            if (in_array($id, $matchedOnDocument, true)) {
                $name = $this->locate($document->name, $folded);
                $metadata = $this->locate((string) ($searchText[$id] ?? ''), $folded);

                if ($name !== null) {
                    $matched[] = ['source' => 'name'];
                    $window = $this->phpWindow($document->name, $name);
                }

                if ($metadata !== null || $name === null) {
                    $matched[] = ['source' => 'metadata'];
                    $window ??= $metadata === null ? null : $this->phpWindow((string) $searchText[$id], $metadata);
                }
            }

            if (in_array($id, $matchedOnSummary, true)) {
                $matched[] = ['source' => 'summary'];
                $window ??= $this->phpWindow((string) $document->summary, $this->locate((string) $document->summary, $folded) ?? 0);
            }

            foreach ($fileRows[$id] ?? [] as $row) {
                $matched[] = ['source' => 'file', 'file_id' => $row->fileId, 'name' => $row->fileName];
                $window ??= $this->sqlWindow($row);
            }

            if ($datePattern !== null) {
                foreach (['name' => $document->name, 'metadata' => (string) ($searchText[$id] ?? ''), 'summary' => (string) $document->summary] as $source => $text) {
                    if (preg_match('~'.$datePattern.'~u', $text, $date, PREG_OFFSET_CAPTURE) === 1) {
                        $matched[] = ['source' => $source];
                        $window ??= $this->phpWindow($text, mb_strlen(substr($text, 0, $date[0][1])));
                    }
                }

                foreach ($dateFileRows[$id] ?? [] as $row) {
                    $matched[] = ['source' => 'file', 'file_id' => $row->fileId, 'name' => $row->fileName];
                    $window ??= $this->sqlWindow($row);
                }
            }

            $marks = $window === null || $datePattern === null || preg_match_all('~'.$datePattern.'~u', $window['text'], $written) < 1 ? $needles : [...$needles, ...array_values(array_unique($written[0]))];
            $hits[] = new SearchHit($document, array_values(array_unique($matched, SORT_REGULAR)), $window === null ? [] : $this->snippets->fragments($window['text'], $marks, $window['leading'], $window['trailing']));
        }

        return $hits;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, list<FileMatch>>
     */
    private function fileRows(array $ids, string $pattern): array
    {
        $anchor = 'NULLIF(REGEXP_INSTR(t.content, ?), 0)';
        $length = (int) config('contexico.search.snippet_length');
        $half = intdiv($length, 3);

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $sql = "SELECT df.document_id, df.id AS file_id, df.original_name AS file_name, $anchor AS pos, CHAR_LENGTH(t.content) AS total, "
            ."SUBSTRING(t.content, GREATEST(1, COALESCE($anchor, 1) - $half), $length) AS snippet_window "
            .'FROM document_file_texts AS t INNER JOIN document_files AS df ON df.id = t.document_file_id '
            ."WHERE df.document_id IN ($placeholders) AND df.removed_at IS NULL AND t.status = 'done'"
            .' AND REGEXP_INSTR(t.content, ?) > 0 ORDER BY df.id';

        $grouped = [];

        foreach (DB::select($sql, [$pattern, $pattern, ...$ids, $pattern]) as $row) {
            $match = FileMatch::fromRow($row);
            $grouped[$match->documentId][] = $match;
        }

        return $grouped;
    }

    /**
     * @param  list<string>  $foldedNeedles
     */
    private function locate(string $text, array $foldedNeedles): ?int
    {
        $folded = TextFolder::fold($text);
        $best = null;

        foreach ($foldedNeedles as $needle) {
            $position = $needle === '' ? false : mb_strpos($folded, $needle);

            if ($position !== false && ($best === null || $position < $best)) {
                $best = $position;
            }
        }

        return $best;
    }

    /**
     * @return array{text: string, leading: bool, trailing: bool}
     */
    private function phpWindow(string $text, int $position): array
    {
        $length = (int) config('contexico.search.snippet_length');
        $start = max(0, $position - intdiv($length, 3));

        return ['text' => mb_substr($text, $start, $length), 'leading' => $start > 0, 'trailing' => $start + $length < mb_strlen($text)];
    }

    /**
     * @return array{text: string, leading: bool, trailing: bool}
     */
    private function sqlWindow(FileMatch $row): array
    {
        $length = (int) config('contexico.search.snippet_length');
        $start = max(1, ($row->position ?? 1) - intdiv($length, 3));

        return ['text' => $row->window, 'leading' => $start > 1, 'trailing' => $start - 1 + $length < $row->total];
    }
}
