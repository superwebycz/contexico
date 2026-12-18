<?php

namespace SemanticPrototype;

/**
 * Indexing and the three strategies compared on the same queries: F = the current Contexico search, S = only
 * the embeddings, H = Reciprocal Rank Fusion of F and S.
 */
final class Prototype
{
    public const TOP = 10;

    public function __construct(private readonly Embedder $embedder, private readonly VectorStore $store, private readonly Chunker $chunker) {}

    /**
     * @param  iterable<array{id: int, sources: list<array{source: string, file_id: int|null, text: string}>}>  $documents
     * @return array{documents: int, chunks: int, seconds: float, bytes: int}
     */
    public function index(iterable $documents): array
    {
        $this->store->reset();
        $started = microtime(true);
        $documentCount = 0;
        $chunkCount = 0;

        foreach ($documents as $document) {
            $documentCount++;
            $number = 0;
            foreach ($document['sources'] as $source) {
                $chunks = $this->chunker->split($source['text']);
                if ($chunks === []) {
                    continue;
                }
                $vectors = $this->embedder->embed(array_map(fn (array $chunk) => substr($source['text'], $chunk['start'], $chunk['end'] - $chunk['start']), $chunks), false);
                foreach ($chunks as $i => $chunk) {
                    $this->store->add($document['id'], $number++, $source['source'], $source['file_id'], $chunk['start'], $chunk['end'], $chunk['words'], $vectors[$i]);
                    $chunkCount++;
                }
            }
        }
        $seconds = round(microtime(true) - $started, 2);
        $this->store->setMeta('embedder', $this->embedder->name());
        $this->store->setMeta('chunker', 'paragraphs '.$this->chunker->describe());
        $this->store->setMeta('documents', (string) $documentCount);
        $this->store->setMeta('chunks', (string) $chunkCount);
        $this->store->setMeta('seconds', (string) $seconds);
        clearstatcache();

        return ['documents' => $documentCount, 'chunks' => $chunkCount, 'seconds' => $seconds, 'bytes' => (int) filesize($this->store->path)];
    }

    /**
     * @return list<int> document ids, best first
     */
    public function semantic(string $query, int $limit = self::TOP): array
    {
        return $this->timedSemantic($query, $limit)['ids'];
    }

    /**
     * The semantic query split into its two costs: embedding the query (local model) and scanning the vectors.
     *
     * @return array{ids: list<int>, embed_ms: float, scan_ms: float}
     */
    public function timedSemantic(string $query, int $limit = self::TOP): array
    {
        $started = microtime(true);
        $vector = $this->embedder->embed([$query], true)[0];
        $embedMs = (microtime(true) - $started) * 1000;
        $started = microtime(true);
        $ids = array_keys($this->store->nearestDocuments($vector, $limit));

        return ['ids' => $ids, 'embed_ms' => $embedMs, 'scan_ms' => (microtime(true) - $started) * 1000];
    }

    /**
     * The same queries against every fulltext variant, the embeddings (S) and a hybrid (RRF) of each fulltext
     * variant with S: H for F, H2 for F2 and so on.
     *
     * @param  list<array{query: string, expected: list<int>, expected_files?: list<string>, note?: string}>  $queries
     * @param  array<string, callable(string): list<int>>  $fulltexts  name => strategy, e.g. F (current search), F2, F3
     * @return array{strategies: array<string, array{queries: int, recall_at_10: float, mrr: float, empty: int, missed: int, unlabeled: float, average_ms: float, worst_ms: float}>, categories: array<string, array<string, array{queries: int, recall_at_10: float, mrr: float, empty: int, missed: int, unlabeled: float, average_ms: float, worst_ms: float}>>, semantic_cost: array{embed_ms: float, scan_ms_per_1000_chunks: float, chunks: int}, queries: list<array{query: string, note: string, category: string, expected: list<int>, results: array<string, list<int>>}>}
     */
    public function evaluate(array $queries, array $fulltexts): array
    {
        $runs = [];
        $byCategory = [];
        $details = [];
        $embed = [];
        $scan = [];

        foreach ($queries as $query) {
            $category = preg_match('/^([A-Z])\b/u', $query['note'] ?? '', $m) === 1 ? $m[1] : '?';
            $results = [];
            $times = [];
            foreach ($fulltexts as $name => $fulltext) {
                $started = microtime(true);
                $results[$name] = array_slice($fulltext($query['query']), 0, self::TOP);
                $times[$name] = (microtime(true) - $started) * 1000;
            }
            $semantic = $this->timedSemantic($query['query']);
            $results['S'] = $semantic['ids'];
            $times['S'] = $semantic['embed_ms'] + $semantic['scan_ms'];
            $embed[] = $semantic['embed_ms'];
            $scan[] = $semantic['scan_ms'];
            foreach (array_keys($fulltexts) as $index => $name) {
                $hybrid = 'H'.($index === 0 ? '' : (string) ($index + 1));
                $started = microtime(true);
                $results[$hybrid] = array_slice(Ranking::fuse([$results[$name], $results['S']]), 0, self::TOP);
                $times[$hybrid] = $times[$name] + $times['S'] + (microtime(true) - $started) * 1000;
            }
            foreach ($results as $strategy => $found) {
                $run = ['found' => $found, 'expected' => $query['expected'], 'ms' => $times[$strategy]];
                $runs[$strategy][] = $run;
                $byCategory[$category][$strategy][] = $run;
            }
            $details[] = ['query' => $query['query'], 'note' => $query['note'] ?? '', 'category' => $category, 'expected' => $query['expected'], 'results' => $results];
        }
        ksort($byCategory);
        $chunks = $this->store->count();

        return [
            'strategies' => array_map(fn (array $strategyRuns) => Ranking::summary($strategyRuns, self::TOP), $runs),
            'categories' => array_map(fn (array $strategies) => array_map(fn (array $strategyRuns) => Ranking::summary($strategyRuns, self::TOP), $strategies), $byCategory),
            'semantic_cost' => [
                'embed_ms' => $embed === [] ? 0.0 : round(array_sum($embed) / count($embed), 1),
                'scan_ms_per_1000_chunks' => $scan === [] || $chunks === 0 ? 0.0 : round(array_sum($scan) / count($scan) / $chunks * 1000, 2),
                'chunks' => $chunks,
            ],
            'queries' => $details,
        ];
    }

    /**
     * Expected documents are ids ("expected") and/or original names of their attachments ("expected_files"),
     * which survive filing an incoming item; the caller resolves the names to ids.
     *
     * @return list<array{query: string, expected: list<int>, expected_files: list<string>, note: string}>
     */
    public static function readQueries(string $path): array
    {
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new \InvalidArgumentException("$path must be a JSON list of {\"query\": \"…\", \"expected\": [\"<document id>\", …], \"note\": \"…\"}.");
        }
        $queries = [];
        foreach ($decoded as $i => $entry) {
            if (! is_array($entry) || ! is_string($entry['query'] ?? null) || trim($entry['query']) === '' || (! is_array($entry['expected'] ?? null) && ! is_array($entry['expected_files'] ?? null))) {
                throw new \InvalidArgumentException("$path, entry $i: needs a non-empty \"query\" and a list \"expected\" or \"expected_files\".");
            }
            $expected = array_values(array_map('intval', array_filter((array) ($entry['expected'] ?? []), fn (mixed $id) => is_numeric($id))));
            $files = array_values(array_filter((array) ($entry['expected_files'] ?? []), fn (mixed $name) => is_string($name) && $name !== ''));
            $queries[] = ['query' => trim($entry['query']), 'expected' => $expected, 'expected_files' => $files, 'note' => is_string($entry['note'] ?? null) ? $entry['note'] : ''];
        }

        return $queries;
    }

    /**
     * Adds the ids of the documents behind "expected_files" and returns the names without a document.
     *
     * @param  list<array{query: string, expected: list<int>, expected_files: list<string>, note: string}>  $queries
     * @param  array<string, int>  $documentOfFile  original attachment name => document id
     * @return array{0: list<array{query: string, expected: list<int>, expected_files: list<string>, note: string}>, 1: list<string>}
     */
    public static function resolveFiles(array $queries, array $documentOfFile): array
    {
        $missing = [];
        foreach ($queries as $i => $query) {
            foreach ($query['expected_files'] as $name) {
                if (isset($documentOfFile[$name])) {
                    $queries[$i]['expected'][] = $documentOfFile[$name];
                } else {
                    $missing[] = $name;
                }
            }
            $queries[$i]['expected'] = array_values(array_unique($queries[$i]['expected']));
        }

        return [$queries, array_values(array_unique($missing))];
    }
}
