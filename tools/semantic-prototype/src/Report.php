<?php

namespace SemanticPrototype;

/**
 * The measurement report (Markdown and JSON in storage/prototype/). Per-query details name the user's
 * documents, so the report never goes into version control; the handoff gets only the aggregated numbers.
 */
final class Report
{
    private const CATEGORIES = [
        'A' => 'předmět a skloňování', 'B' => 'význam a synonyma', 'C' => 'čísla, IČO, částky', 'D' => 'druh, země, měna, režim DPH',
        'E' => 'negace', 'F' => 'datum',
    ];

    /**
     * @param  array<int, array{name: string, type: string, texts: int, summary: bool}>  $catalogue
     * @param  array<string, string>  $index  metadata of the vector index
     * @param  array{strategies: array<string, array{queries: int, recall_at_10: float, mrr: float, empty: int, missed: int, unlabeled: float, average_ms: float, worst_ms: float}>, categories: array<string, array<string, array{queries: int, recall_at_10: float, mrr: float, empty: int, missed: int, unlabeled: float, average_ms: float, worst_ms: float}>>, semantic_cost: array{embed_ms: float, scan_ms_per_1000_chunks: float, chunks: int}, queries: list<array{query: string, note: string, category: string, expected: list<int>, results: array<string, list<int>>}>}  $result
     * @param  array<string, string>  $embedder
     */
    public function __construct(private readonly array $catalogue, private readonly array $index, private readonly array $result, private readonly array $embedder) {}

    /**
     * @return array<string, mixed>
     */
    public function data(): array
    {
        $chunks = max(1, (int) ($this->index['chunks'] ?? 0));
        $seconds = (float) ($this->index['seconds'] ?? 0);
        $cost = $this->result['semantic_cost'];

        return [
            'date' => date('Y-m-d H:i T'),
            'hardware' => self::hardware(),
            'embedder' => $this->embedder,
            'index' => $this->index,
            'estimate' => [
                'indexing_seconds_per_1000_chunks' => round($seconds / $chunks * 1000, 1),
                'indexing_hours_for_100000_chunks' => round($seconds / $chunks * 100000 / 3600, 2),
                'semantic_query_ms_for_100000_chunks' => round($cost['embed_ms'] + $cost['scan_ms_per_1000_chunks'] * 100, 0),
                'method' => 'průměr přes dotazy: vektor dotazu (lokální model) + procházení vektorů hrubou silou v PHP, změřené zvlášť; procházení lineárně přepočtené na 100 000 úseků',
            ],
            'semantic_cost' => $cost,
            'strategies' => $this->result['strategies'],
            'categories' => $this->result['categories'],
            'queries' => $this->result['queries'],
        ];
    }

    public function markdown(): string
    {
        $data = $this->data();
        $cost = $this->result['semantic_cost'];
        $lines = [
            '# Měření hledání — '.$data['date'],
            '',
            'Hardware: '.$data['hardware']['cpu'].', RAM '.$data['hardware']['ram'],
            'Model: '.implode(', ', array_map(fn (string $key, string $value) => "$key $value", array_keys($this->embedder), $this->embedder)),
            'Index: '.implode(', ', array_map(fn (string $key, string $value) => "$key $value", array_keys($this->index), $this->index)),
            sprintf('Indexace %.1f s / 1 000 úseků (100 000 úseků ≈ %.2f h).', $data['estimate']['indexing_seconds_per_1000_chunks'], $data['estimate']['indexing_hours_for_100000_chunks']),
            sprintf('Sémantický dotaz: vektor dotazu %.1f ms + procházení %.2f ms na 1 000 úseků (zde %d úseků); odhad pro 100 000 úseků ≈ %d ms. Metoda: %s.', $cost['embed_ms'], $cost['scan_ms_per_1000_chunks'], $cost['chunks'], $data['estimate']['semantic_query_ms_for_100000_chunks'], $data['estimate']['method']),
            '',
            '## Celkem',
            '',
            ...self::table($this->result['strategies']),
            '',
            'F = současné hledání Contexica (od 0.16.0 částečná shoda a koncovky slov), S = jen embeddingy, H = Reciprocal Rank Fusion (k = '.Ranking::RRF_K.') F a S. Nelabelované = doklady v prvních 10, které nejsou mezi očekávanými (šum, nebo správný doklad bez štítku) — nejsou chyba.',
        ];
        foreach ($this->result['categories'] as $category => $strategies) {
            $lines[] = '';
            $lines[] = '## Skupina '.$category.' — '.(self::CATEGORIES[$category] ?? 'bez skupiny');
            $lines[] = '';
            array_push($lines, ...self::table($strategies));
        }
        if (isset($this->result['categories']['C'])) {
            $c = $this->result['categories']['C'];
            $lines[] = '';
            $lines[] = 'Porovnání skupiny C (nesmí se zhoršit): '.implode(' · ', array_map(fn (string $strategy, array $summary) => sprintf('%s %.3f / %.3f', $strategy, $summary['recall_at_10'], $summary['mrr']), array_keys($c), $c)).' (Recall@10 / MRR)';
        }
        foreach ($this->result['queries'] as $query) {
            $lines[] = '';
            $lines[] = '## '.$query['query'].($query['note'] !== '' ? ' — '.$query['note'] : '');
            $lines[] = 'Očekávané: '.($query['expected'] === [] ? '–' : implode(', ', array_map(fn (int $id) => $this->label($id, []), $query['expected'])));
            foreach ($query['results'] as $strategy => $ids) {
                $lines[] = "- $strategy: ".($ids === [] ? 'nic' : implode('; ', array_map(fn (int $id, int $rank) => ($rank + 1).'. '.$this->label($id, $query['expected']), $ids, array_keys($ids))));
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, array{queries: int, recall_at_10: float, mrr: float, empty: int, missed: int, unlabeled: float, average_ms: float, worst_ms: float}>  $strategies
     * @return list<string>
     */
    private static function table(array $strategies): array
    {
        $lines = [
            '| Strategie | dotazů | Recall@10 | MRR | bez výsledku | bez očekávaného v top 10 | nelabelované v top 10 (průměr) | průměr ms | nejhorší ms |',
            '|---|---|---|---|---|---|---|---|---|',
        ];
        foreach ($strategies as $strategy => $summary) {
            $lines[] = sprintf('| %s | %d | %.3f | %.3f | %d | %d | %.1f | %.1f | %.1f |', $strategy, $summary['queries'], $summary['recall_at_10'], $summary['mrr'], $summary['empty'], $summary['missed'], $summary['unlabeled'], $summary['average_ms'], $summary['worst_ms']);
        }

        return $lines;
    }

    /**
     * @param  list<int>  $expected
     */
    private function label(int $id, array $expected): string
    {
        $mark = $expected === [] ? '' : (in_array($id, $expected, true) ? '✓ ' : '· ');

        return $mark.'#'.$id.' '.($this->catalogue[$id]['name'] ?? '?');
    }

    /**
     * @return array{cpu: string, ram: string}
     */
    public static function hardware(): array
    {
        $cpuinfo = is_readable('/proc/cpuinfo') ? (string) file_get_contents('/proc/cpuinfo') : '';
        $meminfo = is_readable('/proc/meminfo') ? (string) file_get_contents('/proc/meminfo') : '';
        preg_match('/^model name\s*:\s*(.+)$/m', $cpuinfo, $cpu);
        preg_match('/^MemTotal:\s*(\d+)\s*kB/m', $meminfo, $ram);

        return [
            'cpu' => trim($cpu[1] ?? '?').' ('.substr_count($cpuinfo, 'processor').' vláken)',
            'ram' => isset($ram[1]) ? round((int) $ram[1] / 1048576, 1).' GB' : '?',
        ];
    }
}
