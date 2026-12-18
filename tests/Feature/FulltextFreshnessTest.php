<?php

namespace Tests\Feature;

use App\Models\Document;
use App\System\FulltextFreshness;
use App\System\SystemProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * The row db_fulltext_fresh of contexico:doctor against the real FULLTEXT indexes. A row written in a transaction that
 * is not committed yet is visible to SELECT in that transaction but not to MATCH, exactly like a row the index lost
 * after a crash of the database server; the crash itself is reproduced in storage/e2e/zasobnik/fts (CP-224).
 */
class FulltextFreshnessTest extends TestCase
{
    use CommitsFulltextData;

    private ?Document $first = null;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function document(array $attributes): Document
    {
        if ($this->first !== null) {
            $attributes = [...$attributes, 'document_type_id' => $this->first->document_type_id, 'department_id' => $this->first->department_id, 'created_by' => $this->first->created_by];
        }
        $document = Document::factory()->create($attributes);
        $this->first ??= $document;

        return $document;
    }

    private function fileText(Document $document, string $content): void
    {
        $file = DB::table('document_files')->insertGetId(['document_id' => $document->id, 'original_name' => 'a.pdf', 'storage_key' => 'fresh-'.$document->id.'-'.strlen($content), 'sha256' => str_repeat('a', 64), 'size' => 1, 'mime_type' => 'application/pdf', 'uploaded_by' => $document->created_by, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('document_file_texts')->insert(['document_file_id' => $file, 'status' => 'done', 'content' => $content, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function counterparty(string $name): void
    {
        DB::table('counterparties')->insert(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * @return array{sampled: int, missing: int, tables: list<string>}
     */
    private function check(): array
    {
        return app(FulltextFreshness::class)->check();
    }

    public function test_committed_rows_of_every_index_are_found_whatever_their_words(): void
    {
        $contract = $this->document(['name' => 'Smlouva o dílo SOD-2026/0417', 'search_text' => 'dodavatel Stavby Novák s.r.o. částka 125 000 Kč', 'summary' => 'Smlouva o dílo na rekonstrukci střechy']);
        $this->document(['name' => "O'Brien's contract for the delivery of steel"]);
        $this->document(['name' => "Pr\u{030C}i\u{0301}loha"]);
        $this->document(['name' => "\u{1D400}\u{1D401}\u{1D402}\u{1D403}"]);
        $this->document(['name' => 'FV_2026_001 2026 účetní doklad']);
        $this->fileText($contract, 'Objednávka kancelářských potřeb pro oddělení nákupu');
        $this->fileText($contract, str_repeat('ab ', intdiv(FulltextFreshness::TEXT_LENGTH - 5, 3)).'dlouhéslovo'.str_repeat(' konec', 50));
        $this->counterparty('Stavby Novák s.r.o.');
        $this->counterparty('İstanbul');
        $this->counterparty("d'Artagnan");

        $result = $this->check();

        $this->assertSame(['sampled' => 6, 'missing' => 0, 'tables' => []], $result, 'Three documents, one attachment text and two counterparties have words the index keeps; the word cut at the end of the read text, apostrophes, combining marks and letters outside the Basic Multilingual Plane are never asked for.');
    }

    public function test_rows_without_a_word_the_index_keeps_are_not_asked_for(): void
    {
        $this->document(['name' => 'a to je']);
        $this->document(['name' => 'the of with', 'search_text' => '12 ab']);
        $this->counterparty('Ab');

        $this->assertSame(['sampled' => 0, 'missing' => 0, 'tables' => []], $this->check());
    }

    public function test_rows_the_index_does_not_find_are_reported_with_their_tables(): void
    {
        $contract = $this->document(['name' => 'Smlouva dodavatel stavba']);

        DB::beginTransaction();
        try {
            $lost = $this->document(['name' => 'Faktura odběratel zakázka']);
            $this->fileText($contract, 'Předávací protokol stavby');
            $this->counterparty('Elektro Dvořák');
            $this->document(['name' => 'a to je']);

            $result = $this->check();
        } finally {
            DB::rollBack();
        }

        $this->assertSame(['sampled' => 4, 'missing' => 3, 'tables' => ['documents', 'document_file_texts', 'counterparties']], $result);
        $this->assertGreaterThan($contract->id, $lost->id);
    }

    public function test_a_summary_the_index_does_not_find_counts_its_document_once(): void
    {
        $document = $this->document(['name' => 'Smlouva dodavatel stavba', 'summary' => 'Rekonstrukce střechy']);

        DB::beginTransaction();
        try {
            DB::table('documents')->where('id', $document->id)->update(['summary' => 'Výměna oken kanceláře', 'updated_at' => now()]);

            $result = $this->check();
        } finally {
            DB::rollBack();
        }

        $this->assertSame(['sampled' => 1, 'missing' => 1, 'tables' => ['documents']], $result, 'A document asked for in both of its indexes counts once.');
    }

    public function test_a_row_not_found_by_its_rarest_word_is_asked_again_with_its_other_words(): void
    {
        $this->document(['name' => 'Smlouva dodavatel stavba']);
        $this->document(['name' => 'Faktura odběratel zakázka']);
        $this->counterparty('Elektro Dvořák');

        $this->assertSame(['sampled' => 3, 'missing' => 0, 'tables' => []], $this->withUnknownWords(alone: false)->check(), 'A word the index does not hold is never the last word asked for.');
        $this->assertSame(['sampled' => 3, 'missing' => 3, 'tables' => ['documents', 'counterparties']], $this->withUnknownWords(alone: true)->check(), 'The unknown words are really not in the index.');
    }

    /**
     * Gives every row a long word of its own the index does not hold, so that it is the rarest word of the row.
     */
    private function withUnknownWords(bool $alone): FulltextFreshness
    {
        return new class($alone) extends FulltextFreshness
        {
            public function __construct(private readonly bool $alone) {}

            protected function tokens(string $table, array $columns, array $ids, int $min, int $max): array
            {
                $result = [];
                foreach (parent::tokens($table, $columns, $ids, $min, $max) as $id => $tokens) {
                    $unknown = ['neznamedlouheslovo'.$id => 'neznamedlouheslovo'.$id];
                    $result[$id] = $this->alone ? $unknown : $unknown + $tokens;
                }

                return $result;
            }
        };
    }

    public function test_every_row_the_index_does_not_find_is_counted(): void
    {
        $this->document(['name' => 'Smlouva dodavatel stavba']);
        $count = 25;

        DB::beginTransaction();
        try {
            for ($i = 1; $i <= $count; $i++) {
                $this->document(['name' => 'Faktura číslo'.$i.' zakázka']);
            }

            $result = $this->check();
        } finally {
            DB::rollBack();
        }

        $this->assertSame(['sampled' => $count + 1, 'missing' => $count, 'tables' => ['documents']], $result);
    }

    public function test_the_sample_stays_bounded_on_a_large_table(): void
    {
        $first = $this->document(['name' => 'Smlouva dodavatel stavba']);
        $total = FulltextFreshness::RECENT + FulltextFreshness::NEWEST + FulltextFreshness::SPREAD + 100;
        $rows = [];
        for ($i = 1; $i < $total; $i++) {
            $rows[] = ['document_type_id' => $first->document_type_id, 'type_version' => 1, 'department_id' => $first->department_id, 'name' => 'Faktura číslo'.$i.' zakázka', 'metadata' => '[]', 'created_by' => $first->created_by, 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00'];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('documents')->insert($chunk);
        }
        DB::table('documents')->whereBetween('id', [$first->id + 300, $first->id + 499])->update(['updated_at' => now()]);

        $result = $this->check();

        $this->assertSame(0, $result['missing']);
        $this->assertGreaterThanOrEqual(FulltextFreshness::RECENT, $result['sampled']);
        $this->assertLessThanOrEqual(FulltextFreshness::RECENT + FulltextFreshness::NEWEST + FulltextFreshness::SPREAD, $result['sampled']);
        $this->assertLessThan($total, $result['sampled']);
    }

    public function test_the_probe_of_the_doctor_reads_the_real_indexes(): void
    {
        $this->document(['name' => 'Smlouva dodavatel stavba']);

        $this->assertSame(['sampled' => 1, 'missing' => 0, 'tables' => []], (new SystemProbe)->fulltextMisses());
    }

    public function test_the_indexes_it_asks_are_the_fulltext_indexes_of_the_schema(): void
    {
        $actual = [];
        foreach (DB::select("select table_name as t, group_concat(column_name order by seq_in_index) as c from information_schema.statistics where table_schema = database() and index_type = 'FULLTEXT' group by table_name, index_name") as $row) {
            $data = array_map(fn (mixed $value) => is_scalar($value) ? (string) $value : '', (array) $row);
            $actual[] = $data['t'].':'.$data['c'];
        }
        $expected = [];
        foreach (FulltextFreshness::INDEXES as $table => $indexes) {
            foreach ($indexes as $columns) {
                $expected[] = $table.':'.implode(',', $columns);
            }
        }
        sort($actual);
        sort($expected);

        $this->assertSame($expected, $actual, 'A new FULLTEXT index must be added to FulltextFreshness::INDEXES.');
    }
}
