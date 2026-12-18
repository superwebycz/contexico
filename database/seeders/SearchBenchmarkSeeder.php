<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Synthetic dataset for measuring search and indexing speed (scripts/search-benchmark.sh).
 * Only for a throw-away test database: 10 000 documents, 30 000 attachments with generated text.
 */
class SearchBenchmarkSeeder extends Seeder
{
    public const DOCUMENTS = 10000;

    public const FILES_PER_DOCUMENT = 3;

    public function run(): void
    {
        if (app()->environment('production') || ! str_contains((string) DB::connection()->getDatabaseName(), 'test')) {
            throw new RuntimeException('The benchmark seeder runs only against a test database.');
        }

        mt_srand(2026);
        $words = $this->vocabulary();
        $users = User::factory()->count(20)->create()->pluck('id')->all();
        $departments = Department::factory()->count(10)->create()->pluck('id')->all();
        $types = array_values(array_map('intval', DocumentType::factory()->count(5)->create()->pluck('id')->all()));
        $now = now()->toDateTimeString();
        $statuses = ['draft', 'draft', 'in_approval', 'approved', 'rejected'];

        for ($start = 0; $start < self::DOCUMENTS; $start += 500) {
            DB::transaction(function () use ($start, $words, $users, $departments, $types, $now, $statuses) {
                $documents = [];

                foreach (range($start + 1, min(self::DOCUMENTS, $start + 500)) as $i) {
                    $documents[] = [
                        'document_type_id' => $types[$i % count($types)], 'type_version' => 1, 'department_id' => $departments[$i % count($departments)],
                        'name' => $this->sentence($words, 4)." $i", 'status' => $statuses[$i % count($statuses)], 'metadata' => '{}',
                        'search_text' => sprintf('FV-%06d %d CZK %s', $i, $i * 13, $this->sentence($words, 3)), 'created_by' => $users[$i % count($users)],
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }

                DB::table('documents')->insert($documents);
                $ids = DB::table('documents')->orderByDesc('id')->limit(count($documents))->pluck('id')->all();
                $this->numbersAndLinks(array_values(array_reverse(array_map('intval', $ids))), $start, $types, $now);
                $files = [];

                foreach ($ids as $id) {
                    foreach (range(1, self::FILES_PER_DOCUMENT) as $n) {
                        $files[] = ['document_id' => $id, 'original_name' => "priloha-$n.pdf", 'storage_key' => "bench/$id-$n", 'sha256' => str_repeat('0', 64), 'size' => 1, 'mime_type' => 'application/pdf', 'uploaded_by' => $users[0], 'created_at' => $now, 'updated_at' => $now];
                    }
                }

                DB::table('document_files')->insert($files);
                $fileIds = DB::table('document_files')->orderByDesc('id')->limit(count($files))->pluck('id')->all();
                DB::table('document_file_texts')->insert(array_map(fn (int $fileId) => [
                    'document_file_id' => $fileId, 'status' => 'done', 'method' => 'text_layer', 'pages' => 1, 'content' => $this->sentence($words, 400),
                    'content_truncated' => false, 'attempts' => 1, 'created_at' => $now, 'updated_at' => $now,
                ], $fileIds));
            });
        }
    }

    /**
     * The register of numbers and links (milestone 18): every document has its own number FV-nnnnnn, every third one
     * cites the next document and is linked with it.
     *
     * @param  list<int>  $ids  in order of creation
     * @param  list<int>  $types
     */
    private function numbersAndLinks(array $ids, int $start, array $types, string $now): void
    {
        $rows = [];
        $links = [];
        foreach ($ids as $offset => $id) {
            $i = $start + $offset + 1;
            $rows[] = ['document_id' => $id, 'kind' => 'own', 'type_id' => $types[$i % count($types)], 'number' => sprintf('FV-%06d', $i), 'canonical' => 'FV-'.$i, 'source' => 'field', 'source_key' => 'number', 'created_at' => $now];
            if ($i % 3 === 0 && isset($ids[$offset + 1])) {
                $rows[] = ['document_id' => $id, 'kind' => 'reference', 'type_id' => $types[($i + 1) % count($types)], 'number' => sprintf('FV-%06d', $i + 1), 'canonical' => 'FV-'.($i + 1), 'source' => 'text', 'source_key' => 'Číslo faktury', 'created_at' => $now];
                $links[] = ['document_a_id' => $id, 'document_b_id' => $ids[$offset + 1], 'direction' => 'a_to_b', 'origin' => 'rule', 'number' => sprintf('FV-%06d', $i + 1), 'source' => 'text', 'created_at' => $now, 'updated_at' => $now];
            }
        }
        DB::table('document_references')->insert($rows);
        DB::table('document_links')->insert($links);
    }

    /**
     * @return list<string>
     */
    private function vocabulary(): array
    {
        $syllables = ['ka', 'lo', 'mi', 'ne', 'po', 'ra', 'sa', 'te', 'vu', 'zi', 'če', 'ří', 'ša', 'ží', 'dů', 'lé'];
        $words = [];

        for ($i = 0; $i < 5000; $i++) {
            $word = '';
            for ($s = 0, $n = mt_rand(2, 4); $s < $n; $s++) {
                $word .= $syllables[mt_rand(0, count($syllables) - 1)];
            }
            $words[] = $word;
        }

        return array_values(array_unique($words));
    }

    /**
     * @param  list<string>  $words
     */
    private function sentence(array $words, int $length): string
    {
        $out = [];

        for ($i = 0; $i < $length; $i++) {
            $out[] = $words[mt_rand(0, count($words) - 1)];
        }

        return implode(' ', $out);
    }
}
