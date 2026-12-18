<?php

namespace Tests\Unit\SemanticPrototype;

use PDO;
use SemanticPrototype\Chunker;
use SemanticPrototype\FakeEmbedder;
use SemanticPrototype\OllamaEmbedder;
use SemanticPrototype\Prototype;
use SemanticPrototype\Ranking;
use SemanticPrototype\ReadOnlySession;
use SemanticPrototype\VectorStore;
use Tests\TestCase;

/**
 * Milestone 15, part B: the prototype on fake embeddings — reproducible, loopback only, never writing to the
 * database of the core.
 */
class PrototypeTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/semantic-prototype-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
        parent::tearDown();
    }

    /**
     * @return list<array{id: int, sources: list<array{source: string, file_id: int|null, text: string}>}>
     */
    private static function documents(): array
    {
        return [
            ['id' => 11, 'sources' => [['source' => 'file', 'file_id' => 1, 'text' => "Kupní smlouva\n\nProdávající dodá granule a krmivo pro služební psy."]]],
            ['id' => 12, 'sources' => [['source' => 'file', 'file_id' => 2, 'text' => 'Faktura za kancelářský papír a tonery.'], ['source' => 'summary', 'file_id' => null, 'text' => 'Dodávka papíru do kanceláře.']]],
            ['id' => 13, 'sources' => [['source' => 'file', 'file_id' => 3, 'text' => 'Nájemní smlouva na sklad.']]],
        ];
    }

    private function prototype(string $file): Prototype
    {
        return new Prototype(new FakeEmbedder, new VectorStore($this->directory.'/'.$file), new Chunker(2, 50));
    }

    public function test_indexing_and_search_are_reproducible_and_store_no_text(): void
    {
        $first = $this->prototype('a.sqlite');
        $result = $first->index(self::documents());
        $this->assertSame([3, 4], [$result['documents'], $result['chunks']]);
        $this->assertSame(11, $first->semantic('krmivo pro psy')[0]);
        $this->assertCount(3, $first->semantic('krmivo pro psy'), 'One entry per document, the best chunk counts.');

        $second = $this->prototype('b.sqlite');
        $second->index(self::documents());
        $this->assertSame($first->semantic('papír do kanceláře'), $second->semantic('papír do kanceláře'));
        $this->assertSame(12, $second->semantic('papír do kanceláře')[0]);
        $query = (new FakeEmbedder)->embed(['smlouva granule papír sklad'], true)[0];
        $this->assertSame((new VectorStore($this->directory.'/a.sqlite'))->nearestDocuments($query, 10), (new VectorStore($this->directory.'/b.sqlite'))->nearestDocuments($query, 10), 'Same input, same vectors and scores.');

        $raw = (string) file_get_contents($this->directory.'/a.sqlite');
        $this->assertStringNotContainsString('granule', $raw, 'Only offsets and vectors, never the text.');
        $this->assertSame(['chunker' => 'paragraphs 2-50 words', 'chunks' => '4', 'documents' => '3', 'embedder' => 'fake-64'], array_diff_key((new VectorStore($this->directory.'/a.sqlite'))->meta(), ['seconds' => '']));
    }

    public function test_the_evaluation_compares_fulltext_semantic_and_hybrid_on_the_same_queries(): void
    {
        $prototype = $this->prototype('e.sqlite');
        $prototype->index(self::documents());
        $fulltext = fn (string $query) => str_contains($query, 'smlouva') ? [13, 11] : [];

        $result = $prototype->evaluate([
            ['query' => 'smlouva krmivo psy', 'expected' => [11], 'note' => 'A předmět'],
            ['query' => 'papír', 'expected' => [12], 'note' => 'B jen shrnutí a příloha'],
        ], ['F' => $fulltext, 'F2' => fn (string $query) => [12, 11]]);

        $this->assertSame([2, 0.5, 0.25, 1, 1, 0.5], [$result['strategies']['F']['queries'], $result['strategies']['F']['recall_at_10'], $result['strategies']['F']['mrr'], $result['strategies']['F']['empty'], $result['strategies']['F']['missed'], $result['strategies']['F']['unlabeled']]);
        $this->assertSame(['F', 'F2', 'S', 'H', 'H2'], array_keys($result['strategies']), 'A hybrid for every fulltext variant.');
        $this->assertSame(1.0, $result['strategies']['S']['recall_at_10']);
        $this->assertSame([13, 11], $result['queries'][0]['results']['F']);
        $this->assertSame(array_slice(Ranking::fuse([$result['queries'][0]['results']['F2'], $result['queries'][0]['results']['S']]), 0, 10), $result['queries'][0]['results']['H2'], 'H2 is the RRF of F2 and S.');
        $this->assertSame(['A', 'B'], array_keys($result['categories']));
        $this->assertSame(1, $result['categories']['A']['F']['queries']);
        $this->assertSame(['A', 'B'], array_column($result['queries'], 'category'));
        $this->assertSame(4, $result['semantic_cost']['chunks']);
        $this->assertGreaterThan(0.0, $result['semantic_cost']['embed_ms'] + $result['semantic_cost']['scan_ms_per_1000_chunks']);
    }

    public function test_queries_are_read_strictly(): void
    {
        file_put_contents($this->directory.'/q.json', (string) json_encode([['query' => ' krmivo ', 'expected' => ['11', 12, 'x']]]));
        $this->assertSame([['query' => 'krmivo', 'expected' => [11, 12], 'expected_files' => [], 'note' => '']], Prototype::readQueries($this->directory.'/q.json'));
        file_put_contents($this->directory.'/q.json', (string) json_encode([['query' => 'granule', 'expected_files' => ['a.pdf', 'b.pdf', 'c.pdf'], 'expected' => [7], 'note' => 'n']]));
        [$resolved, $missing] = Prototype::resolveFiles(Prototype::readQueries($this->directory.'/q.json'), ['a.pdf' => 11, 'b.pdf' => 7]);
        $this->assertSame([7, 11], $resolved[0]['expected'], 'Names resolve to document ids, duplicates once.');
        $this->assertSame(['c.pdf'], $missing, 'A file not filed yet is reported.');

        foreach (['{"query": "x"}', '[{"query": "", "expected": []}]', '[{"query": "x"}]', 'nesmysl'] as $broken) {
            file_put_contents($this->directory.'/q.json', $broken);
            try {
                Prototype::readQueries($this->directory.'/q.json');
                $this->fail("Accepted: $broken");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_only_a_local_ollama_is_allowed(): void
    {
        foreach (['http://127.0.0.1:11434', 'http://localhost:11434', 'http://[::1]:11434', 'https://127.0.0.2'] as $local) {
            OllamaEmbedder::assertLoopback($local);
            $this->addToAssertionCount(1);
        }
        foreach (['http://192.168.1.10:11434', 'https://api.example.com', 'http://127.0.0.1.example.com', 'http://user:secret@127.0.0.1:11434', 'ftp://127.0.0.1', 'http://0.0.0.0:11434', '127.0.0.1:11434'] as $remote) {
            try {
                new OllamaEmbedder($remote, 'bge-m3');
                $this->fail("Accepted: $remote");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('loopback', $e->getMessage());
            }
        }
    }

    public function test_the_session_to_the_core_database_refuses_every_write(): void
    {
        $config = (array) config('database.connections.'.config('database.default'));
        $pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']), (string) $config['username'], (string) $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        ReadOnlySession::enforce($pdo);

        $this->assertNotFalse($pdo->query('SELECT COUNT(*) FROM documents'), 'Reading works.');
        foreach (['UPDATE documents SET name = name WHERE 1 = 0', 'DELETE FROM documents WHERE 1 = 0', "INSERT INTO currencies (code) SELECT 'XXX' FROM DUAL WHERE 1 = 0"] as $write) {
            try {
                $pdo->exec($write);
                $this->fail("Allowed: $write");
            } catch (\PDOException $e) {
                $this->assertStringContainsString('READ ONLY', $e->getMessage());
            }
        }
    }
}
