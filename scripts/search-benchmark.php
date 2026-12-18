<?php

// Measures search on the synthetic dataset. Usage: bash scripts/search-benchmark.sh (seeds contexico_test first).

use App\Documents\DocumentListCriteria;
use App\Models\Role;
use App\Models\User;
use App\Search\DocumentSearch;
use App\Search\LinkedSearch;
use App\Search\SearchFilters;
use App\Search\SearchQuery;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$search = $app->make(DocumentSearch::class);
$admin = User::query()->firstOrFail();
$admin->forceFill(['role_id' => Role::administrator()->id]);
$plain = User::query()->where('role_id', '!=', Role::administrator()->id)->skip(3)->firstOrFail();
$words = DB::table('documents')->orderBy('id')->limit(5)->pluck('name')->map(fn (string $n) => explode(' ', $n)[0])->all();
$queries = [...$words, 'FV-000777', 'kalo', 'rami ne', '"'.implode(' ', array_slice(explode(' ', (string) DB::table('documents')->value('name')), 0, 2)).'"'];
// Words split between sources: document 777 (metadata FV-000777, its name) and a word that is only in its attachment.
$crossDocument = DB::table('documents')->orderBy('id')->offset(776)->first();
$fileWord = (string) DB::table('document_file_texts')->join('document_files', 'document_files.id', '=', 'document_file_texts.document_file_id')
    ->where('document_files.document_id', $crossDocument->id)->value(DB::raw("SUBSTRING_INDEX(document_file_texts.content, ' ', 1)"));
$queries[] = '000777 '.$fileWord;
$queries[] = explode(' ', (string) $crossDocument->name)[0].' '.$fileWord;

// Milestone 18: a document number with its linked documents (the register, not the full text).
$linked = $app->make(LinkedSearch::class);
foreach (['FV-000777', 'k dokladu FV-000777'] as $q) {
    $times = [];
    $anchors = 0;
    foreach (range(1, 5) as $run) {
        $start = microtime(true);
        $result = $linked->run($admin, $q, null, null, new SearchFilters, 20, 1);
        $times[] = (microtime(true) - $start) * 1000;
        $anchors = count($result['linked'] ?? []);
    }
    sort($times);
    printf("%-6s %-28s anchors=%4d  median=%7.1f ms  max=%7.1f ms\n", 'admin', mb_substr($q, 0, 28), $anchors, $times[2], $times[4]);
}

foreach (['admin' => $admin, 'user' => $plain] as $label => $user) {
    foreach ($queries as $q) {
        $times = [];
        $total = 0;
        foreach (range(1, 5) as $run) {
            $start = microtime(true);
            $page = $search->paginate($user, SearchQuery::parse($q, 3), new SearchFilters, 20, 1);
            $times[] = (microtime(true) - $start) * 1000;
            $total = $page->total();
        }
        sort($times);
        printf("%-6s %-28s total=%6d  median=%7.1f ms  max=%7.1f ms\n", $label, mb_substr($q, 0, 28), $total, $times[2], $times[4]);
    }
}

// Milestone 24: the same engine within the criteria of the Dokumenty list (search in the list), next to the filters of
// the Search page with the same meaning; a filter of the list the search did not have (Propojení, the period).
if (in_array('q', DocumentListCriteria::KEYS, true)) {
    $department = (int) DB::table('documents')->value('department_id');
    foreach (['admin' => $admin, 'user' => $plain] as $label => $user) {
        $variants = [
            'search dept+status' => fn () => new SearchFilters(null, $department, 'approved'),
            'list no filter' => fn () => new SearchFilters(criteria: DocumentListCriteria::fromParams([], $user)),
            'list dept+status' => fn () => new SearchFilters(criteria: DocumentListCriteria::fromParams(['department_id' => $department, 'status' => 'approved'], $user)),
            'list linked=with' => fn () => new SearchFilters(criteria: DocumentListCriteria::fromParams(['linked' => 'with'], $user)),
            'list this_year' => fn () => new SearchFilters(criteria: DocumentListCriteria::fromParams(['created_period' => 'this_year'], $user)),
        ];
        foreach ($queries as $q) {
            foreach ($variants as $variant => $filters) {
                $times = [];
                $total = 0;
                foreach (range(1, 5) as $run) {
                    $start = microtime(true);
                    $page = $search->paginate($user, SearchQuery::parse($q, 3), $filters(), 20, 1);
                    $times[] = (microtime(true) - $start) * 1000;
                    $total = $page->total();
                }
                sort($times);
                printf("%-6s %-28s %-19s total=%6d  median=%7.1f ms  max=%7.1f ms\n", $label, mb_substr($q, 0, 28), $variant, $total, $times[2], $times[4]);
            }
        }
    }
}
