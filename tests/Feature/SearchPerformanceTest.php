<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DocumentType;
use App\Models\User;
use App\Search\LinkedSearch;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsSearchData;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 16: a search over 1,000 documents, each with an attachment text, answers under MAX_MS (the best of
 * three runs, so that one slow moment of the machine does not fail it). The limit catches a lost index or a
 * query that reads every text, not small changes; the times measured on the development machine are in the
 * checkpoint CP-68 and in the chapter Hledání of docs/administrace.md. Milestone 19: the same limit for a type word
 * with the block Nalezeno přes souvislost over 300 linked contracts.
 */
class SearchPerformanceTest extends TestCase
{
    use BuildsSearchData, CommitsFulltextData;

    private const DOCUMENTS = 1000;

    private const MAX_MS = 1000;

    public function test_a_search_over_a_thousand_documents_stays_under_the_limit(): void
    {
        $user = User::factory()->create();
        $type = DocumentType::factory()->create();
        $department = Department::factory()->create();
        $now = now();
        $suppliers = ['Alza', 'Datart', 'Makro', 'Tesco', 'Hornbach'];
        $items = ['svářečská kukla', 'tonerové kazety', 'elektřina', 'mytí oken', 'kancelářský papír'];

        foreach (array_chunk(range(1, self::DOCUMENTS), 250) as $chunk) {
            DB::table('documents')->insert(array_map(fn (int $i) => [
                'document_type_id' => $type->id, 'type_version' => $type->version, 'department_id' => $department->id, 'status' => 'draft', 'metadata' => '{}',
                'name' => sprintf('Faktura %s %04d', $suppliers[$i % 5], $i), 'search_text' => sprintf('FV-2026-%04d', $i), 'created_by' => $user->id, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
        $ids = DB::table('documents')->orderBy('id')->pluck('id')->map(fn (mixed $id) => (int) $id)->all();
        foreach (array_chunk($ids, 250) as $chunk) {
            DB::table('document_files')->insert(array_map(fn (int $id) => [
                'document_id' => $id, 'original_name' => "faktura-$id.pdf", 'storage_key' => "performance/$id", 'sha256' => hash('sha256', (string) $id),
                'size' => 1000, 'mime_type' => 'application/pdf', 'uploaded_by' => $user->id, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
        $files = DB::table('document_files')->pluck('id', 'document_id');
        foreach (array_chunk($ids, 250) as $chunk) {
            DB::table('document_file_texts')->insert(array_map(fn (int $id) => [
                'document_file_id' => $files[$id], 'status' => 'done', 'method' => 'text_layer', 'pages' => 1, 'content_truncated' => false, 'attempts' => 1, 'created_at' => $now, 'updated_at' => $now,
                'content' => sprintf('Dodavatel %s, položka %s. Datum vystavení %d. 10. 2026, splatnost %d. 11. 2026. %s', $suppliers[$id % 5], $items[$id % 5], $id % 28 + 1, $id % 28 + 1, str_repeat('Lorem ipsum dolor sit amet. ', 40)),
            ], $chunk));
        }
        foreach (array_chunk($ids, 250) as $chunk) {
            DB::table('document_references')->insert(array_map(fn (int $id) => [
                'document_id' => $id, 'kind' => 'own', 'type_id' => $type->id, 'number' => sprintf('FV-2026-%04d', $id - $ids[0] + 1), 'canonical' => 'FV-2026-'.($id - $ids[0] + 1), 'source' => 'field', 'source_key' => 'number', 'created_at' => $now,
            ], $chunk));
            DB::table('document_links')->insert(array_values(array_filter(array_map(fn (int $id) => ($id - $ids[0]) % 3 === 0 && $id + 1 <= end($ids) ? [
                'document_a_id' => $id, 'document_b_id' => $id + 1, 'direction' => 'a_to_b', 'origin' => 'rule', 'created_at' => $now, 'updated_at' => $now,
            ] : null, $chunk))));
        }
        $this->assertSame(0, Artisan::call('contexico:index-files', ['--dates' => true]));
        $this->assertStringContainsString('Rebuilt the dates of '.self::DOCUMENTS.' document(s).', Artisan::output());

        foreach (['svářečské kukly', 'faktura Alza', 'FV-2026-0420', '17. října 2026', 'Datart 2026-10-17', '"mytí oken"'] as $query) {
            $best = INF;
            $total = 0;
            for ($run = 0; $run < 3; $run++) {
                $start = microtime(true);
                $total = (int) $this->search($query, [], $user)->assertOk()->json('meta.total');
                $best = min($best, (microtime(true) - $start) * 1000);
            }
            $this->assertGreaterThan(0, $total, $query);
            $this->assertLessThan(self::MAX_MS, $best, $query);
        }

        foreach (['FV-2026-0418', 'k faktuře FV-2026-0418'] as $query) {
            $best = INF;
            $linked = [];
            for ($run = 0; $run < 3; $run++) {
                $start = microtime(true);
                $linked = $this->search($query, [], $user)->assertOk()->json('linked');
                $best = min($best, (microtime(true) - $start) * 1000);
            }
            $this->assertCount(1, $linked, "$query: the number is found in the register");
            $this->assertCount(1, $linked[0]['related'], "$query: with its linked document");
            $this->assertLessThan(self::MAX_MS, $best, $query);
        }

        $contracts = DocumentType::factory()->create(['name' => 'Smlouva']);
        DB::table('documents')->insert(array_map(fn (int $i) => [
            'document_type_id' => $contracts->id, 'type_version' => $contracts->version, 'department_id' => $department->id, 'status' => 'draft', 'metadata' => '{}',
            'name' => sprintf('Smlouva %04d', $i), 'created_by' => $user->id, 'created_at' => $now, 'updated_at' => $now,
        ], range(1, 300)));
        $contractIds = DB::table('documents')->where('document_type_id', $contracts->id)->orderBy('id')->pluck('id')->map(fn (mixed $id) => (int) $id)->all();
        DB::table('document_links')->insert(array_map(fn (int $index) => [
            'document_a_id' => $ids[count($ids) - 300 + $index], 'document_b_id' => $contractIds[$index], 'direction' => 'a_to_b', 'origin' => 'rule', 'created_at' => $now, 'updated_at' => $now,
        ], range(0, 299)));
        $best = INF;
        $through = [];
        for ($run = 0; $run < 3; $run++) {
            $start = microtime(true);
            $through = $this->search('smlouva svářečské kukly', ['type_words' => 1], $user)->assertOk()->assertJsonPath('type_chips.0.document_types.0.id', $contracts->id)->json('found_through');
            $best = min($best, (microtime(true) - $start) * 1000);
        }
        $this->assertCount(LinkedSearch::THROUGH, $through, 'Contracts found through the invoices with the text (milestone 19, part A2).');
        $this->assertLessThan(self::MAX_MS, $best, 'type word and Nalezeno přes souvislost');
    }
}
