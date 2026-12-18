<?php

namespace SemanticPrototype;

use App\Search\DocumentSearch;
use App\Search\SearchFilters;
use App\Search\SearchQuery;
use Illuminate\Support\Facades\DB;

/**
 * php tools/semantic-prototype/bin/prototype <command>. Reads the dev database of Contexico in a READ ONLY
 * session; writes only into storage/prototype/ (vectors, queries, reports — outside version control).
 */
final class Cli
{
    public const DEFAULT_MODEL = 'bge-m3';

    public const DEFAULT_URL = 'http://127.0.0.1:11434';

    /**
     * @param  resource  $out
     */
    public function __construct(private readonly string $dataDir, private $out) {}

    /**
     * @param  list<string>  $argv
     */
    public function run(array $argv): int
    {
        $command = $argv[0] ?? 'help';
        $options = array_slice($argv, 1);

        try {
            return match ($command) {
                'documents' => $this->documents(),
                'template' => $this->template(),
                'index' => $this->index($options),
                'search' => $this->search($options),
                'evaluate' => $this->evaluate($options),
                default => $this->help(),
            };
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->line('[error] '.$e->getMessage());

            return 1;
        }
    }

    private function help(): int
    {
        $this->line('Semantic search prototype (milestone 15, part B) — a development tool, not part of Contexico.');
        $this->line('  documents                    list documents (id, type, name, text, summary) for writing queries.json');
        $this->line('  template                     write storage/prototype/queries.json to fill in (never overwrites)');
        $this->line('  index [--model M] [--min N] [--max N] [--url U] [--fake]   chunk and embed attachment texts and summaries');
        $this->line('  search "<query>" [--model M] [--fake]                        top 10 of F, S and H for one query');
        $this->line('  evaluate [--queries FILE] [--model M] [--fake]   Recall@10, MRR, unlabeled, times per group; report into storage/prototype/');
        $this->line('Embeddings only from a local Ollama on the loopback ('.self::DEFAULT_URL.'); --fake for a dry run without a model.');

        return 0;
    }

    private function documents(): int
    {
        foreach ($this->catalogue() as $id => $row) {
            $this->line(sprintf('%6d  %-14s %-5s %-8s %s', $id, mb_substr($row['type'], 0, 14), $row['texts'] > 0 ? 'text' : '-', $row['summary'] ? 'summary' : '-', $row['name']));
        }

        return 0;
    }

    private function template(): int
    {
        $path = $this->dataDir.'/queries.json';
        if (is_file($path)) {
            $this->line("[ok]    $path exists, left as it is");

            return 0;
        }
        $this->ensureDir();
        file_put_contents($path, (string) json_encode([
            ['query' => 'smlouva s krmivem pro psa', 'expected' => ['<id dokladu>'], 'note' => 'téma jen v příloze'],
            ['query' => 'faktury bez smluvní pokuty', 'expected' => [], 'note' => 'negace — ukáže limity'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
        $this->line("[ok]    written $path — replace the examples with about 30 of your own queries and the expected document ids (see the command documents).");

        return 0;
    }

    /**
     * @param  list<string>  $options
     */
    private function index(array $options): int
    {
        $min = (int) self::option($options, '--min', '200');
        $max = (int) self::option($options, '--max', '500');
        $prototype = new Prototype($this->embedder($options), $this->store($options), new Chunker($min, $max));
        $result = $prototype->index($this->sources());
        $this->line(sprintf('[ok]    %d documents, %d chunks in %.1f s, index %.1f MB (%s)', $result['documents'], $result['chunks'], $result['seconds'], $result['bytes'] / 1048576, $this->storePath($options)));

        return 0;
    }

    /**
     * @param  list<string>  $options
     */
    private function search(array $options): int
    {
        $query = trim((string) ($options[0] ?? ''));
        if ($query === '' || str_starts_with($query, '--')) {
            throw new \InvalidArgumentException('Usage: search "<query>"');
        }
        $prototype = $this->prototype($options);
        $names = array_map(fn (array $row) => $row['name'], $this->catalogue());
        $s = $prototype->semantic($query);
        $results = [];
        $results['F'] = array_slice(self::fulltext($query), 0, Prototype::TOP);
        $results['S'] = $s;
        $results['H'] = array_slice(Ranking::fuse([$results['F'], $s]), 0, Prototype::TOP);
        foreach ($results as $strategy => $ids) {
            $this->line("$strategy:");
            foreach ($ids as $rank => $id) {
                $this->line(sprintf('  %2d. #%d %s', $rank + 1, $id, $names[$id] ?? '?'));
            }
        }

        return 0;
    }

    /**
     * @param  list<string>  $options
     */
    private function evaluate(array $options): int
    {
        $prototype = $this->prototype($options);
        $queries = Prototype::readQueries(self::option($options, '--queries', $this->dataDir.'/queries.json'));
        $names = array_values(array_unique(array_merge(...array_column($queries, 'expected_files'))));
        $documentOfFile = $names === [] ? [] : array_map('intval', DB::table('document_files')->whereNull('removed_at')->whereIn('original_name', $names)->pluck('document_id', 'original_name')->all());
        [$queries, $missing] = Prototype::resolveFiles($queries, $documentOfFile);
        if ($missing !== []) {
            $this->line(sprintf('[warn]  %d expected files have no document yet (file them in Příchozí first), e.g. %s', count($missing), implode(', ', array_slice($missing, 0, 3))));
        }
        $result = $prototype->evaluate($queries, ['F' => self::fulltext(...)]);
        $report = new Report($this->catalogue(), $this->store($options)->meta(), $result, $this->embedderInfo($options));
        $base = $this->dataDir.'/report-'.date('Y-m-d').'-'.self::slug($this->model($options));
        file_put_contents("$base.md", $report->markdown());
        file_put_contents("$base.json", (string) json_encode($report->data(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        foreach ($result['strategies'] as $strategy => $summary) {
            $this->line(sprintf('%-3s Recall@10 %.3f  MRR %.3f  empty %2d  missed %2d  unlabeled %.1f  avg %.1f ms  worst %.1f ms', $strategy, $summary['recall_at_10'], $summary['mrr'], $summary['empty'], $summary['missed'], $summary['unlabeled'], $summary['average_ms'], $summary['worst_ms']));
        }
        $this->line("[ok]    $base.md and $base.json (contain document names; outside version control)");

        return 0;
    }

    /**
     * The fulltext strategy: the search of Contexico over the whole system, as the administrator sees it.
     *
     * @return list<int>
     */
    public static function fulltext(string $query): array
    {
        try {
            $hits = app(DocumentSearch::class)->paginate(null, SearchQuery::parse($query, DocumentSearch::minTokenSize()), new SearchFilters, Prototype::TOP, 1);
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_map(fn ($hit) => $hit->document->id, $hits->items()));
    }

    /**
     * @return \Generator<int, array{id: int, sources: list<array{source: string, file_id: int|null, text: string}>}>
     */
    private function sources(): \Generator
    {
        $texts = DB::table('document_file_texts as t')->join('document_files as f', 'f.id', '=', 't.document_file_id')
            ->whereNull('f.removed_at')->where('t.status', 'done')->whereNotNull('t.content')
            ->orderBy('f.document_id')->orderBy('f.id')->get(['f.document_id', 'f.id as file_id', 't.content'])->groupBy('document_id');
        $summaries = DB::table('documents')->whereNotNull('summary')->pluck('summary', 'id');

        foreach (DB::table('documents')->orderBy('id')->pluck('id') as $id) {
            $id = (int) $id;
            $sources = [];
            foreach ($texts->get($id) ?? [] as $row) {
                $sources[] = ['source' => 'file', 'file_id' => (int) $row->file_id, 'text' => (string) $row->content];
            }
            if (is_string($summaries[$id] ?? null)) {
                $sources[] = ['source' => 'summary', 'file_id' => null, 'text' => $summaries[$id]];
            }
            if ($sources !== []) {
                yield ['id' => $id, 'sources' => $sources];
            }
        }
    }

    /**
     * @return array<int, array{name: string, type: string, texts: int, summary: bool}>
     */
    private function catalogue(): array
    {
        $texts = DB::table('document_file_texts as t')->join('document_files as f', 'f.id', '=', 't.document_file_id')
            ->whereNull('f.removed_at')->where('t.status', 'done')->groupBy('f.document_id')->selectRaw('f.document_id, COUNT(*) AS n')->pluck('n', 'document_id');
        $rows = DB::table('documents as d')->join('document_types as ty', 'ty.id', '=', 'd.document_type_id')->orderBy('d.id')->get(['d.id', 'd.name', 'd.summary', 'ty.name as type']);
        $catalogue = [];
        foreach ($rows as $row) {
            $catalogue[(int) $row->id] = ['name' => (string) $row->name, 'type' => (string) $row->type, 'texts' => (int) ($texts[$row->id] ?? 0), 'summary' => $row->summary !== null];
        }

        return $catalogue;
    }

    /**
     * @param  list<string>  $options
     */
    private function prototype(array $options, bool $fresh = false): Prototype
    {
        $store = $this->store($options);
        if (! $fresh && $store->count() === 0) {
            throw new \RuntimeException('The index '.$this->storePath($options).' is empty; run index first (with the same --model / --fake).');
        }

        return new Prototype($this->embedder($options), $store, new Chunker);
    }

    /**
     * @param  list<string>  $options
     */
    private function embedder(array $options): Embedder
    {
        return in_array('--fake', $options, true) ? new FakeEmbedder : new OllamaEmbedder(self::option($options, '--url', self::DEFAULT_URL), $this->model($options));
    }

    /**
     * @param  list<string>  $options
     * @return array<string, string>
     */
    private function embedderInfo(array $options): array
    {
        $embedder = $this->embedder($options);

        return $embedder instanceof OllamaEmbedder ? $embedder->info() : ['model' => $embedder->name()];
    }

    /**
     * @param  list<string>  $options
     */
    private function store(array $options): VectorStore
    {
        $this->ensureDir();

        return new VectorStore($this->storePath($options));
    }

    /**
     * @param  list<string>  $options
     */
    private function storePath(array $options): string
    {
        return $this->dataDir.'/index-'.self::slug($this->model($options)).'.sqlite';
    }

    /**
     * @param  list<string>  $options
     */
    private function model(array $options): string
    {
        return in_array('--fake', $options, true) ? 'fake' : self::option($options, '--model', self::DEFAULT_MODEL);
    }

    private static function slug(string $model): string
    {
        return (string) preg_replace('/[^a-z0-9.-]+/', '-', strtolower($model));
    }

    /**
     * @param  list<string>  $options
     */
    private static function option(array $options, string $name, string $default): string
    {
        $index = array_search($name, $options, true);

        return $index === false ? $default : ($options[$index + 1] ?? $default);
    }

    private function ensureDir(): void
    {
        if (! is_dir($this->dataDir) && ! mkdir($this->dataDir, 0700, true) && ! is_dir($this->dataDir)) {
            throw new \RuntimeException("Cannot create {$this->dataDir}.");
        }
    }

    private function line(string $text): void
    {
        fwrite($this->out, $text."\n");
    }
}
