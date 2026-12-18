<?php

// Measures rule evaluation (200 rules × 10 conditions over 50 000 characters) and the recompute of
// 2000 incoming items on generated data. Runs only against the test database (it is wiped).
// Usage: DB_DATABASE=contexico_test php scripts/classification-benchmark.php

use App\Classification\InboxClassifier;
use App\Classification\RuleEngine;
use App\Classification\RuleSubject;
use App\Extraction\InboxTextProcessor;
use App\Jobs\RecomputeSuggestions;
use App\Models\ClassificationRule;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! str_contains((string) DB::connection()->getDatabaseName(), 'test')) {
    fwrite(STDERR, "Refusing to run outside a test database.\n");
    exit(1);
}

Artisan::call('migrate:fresh', ['--force' => true]);
mt_srand(2026);
$user = User::factory()->create();
$type = DocumentType::factory()->create();
$department = Department::factory()->create();
$words = array_map(fn (int $i) => 'slovo'.$i, range(1, 3000));

for ($r = 0; $r < 200; $r++) {
    $rule = new ClassificationRule;
    $rule->forceFill(['name' => "Pravidlo $r", 'priority' => $r + 1, 'enabled' => true, 'document_type_id' => $type->id])->save();
    for ($c = 0; $c < 10; $c++) {
        // Worst case: the file name and eight text conditions hold, so every rule evaluates all ten conditions.
        $operator = $c === 9 ? 'regex' : ($c % 2 === 0 ? 'contains_any' : 'contains_all');
        $value = match (true) {
            $c === 0 => 'faktur*',
            $operator === 'regex' => 'cislo\s+'.$r.'\d{3}',
            default => implode("\n", $operator === 'contains_all' ? ['daňový doklad', 'odběratel'] : [$words[mt_rand(0, 2999)], 'daňový doklad']),
        };
        $rule->conditions()->make()->forceFill(['position' => $c + 1, 'source' => $c === 0 ? 'filename' : 'text', 'operator' => $operator, 'value' => $value, 'negate' => false])->save();
    }
}

$text = '';
while (mb_strlen($text) < 50000) {
    $text .= $words[mt_rand(0, 2999)].' ';
}
$text = 'Daňový doklad, odběratel '.mb_substr($text, 0, 49970);
$engine = app(RuleEngine::class);
$times = [];
foreach (range(1, 5) as $run) {
    $start = microtime(true);
    $engine->evaluate(new RuleSubject('faktura-123.pdf', $text));
    $times[] = (microtime(true) - $start) * 1000;
}
sort($times);
printf("200 rules x 10 conditions over 50 000 characters: median %.0f ms, max %.0f ms\n", $times[2], $times[4]);

$now = now();
$items = [];
for ($i = 0; $i < 2000; $i++) {
    $items[] = ['status' => 'new', 'original_name' => "polozka-$i.pdf", 'source_name' => "polozka-$i.pdf", 'source_fingerprint' => hash('sha256', (string) $i), 'attempts' => 0, 'storage_key' => "bench/$i", 'mime_type' => 'application/pdf', 'size_bytes' => 1, 'sha256' => str_repeat('0', 64), 'created_at' => $now, 'updated_at' => $now];
}
foreach (array_chunk($items, 500) as $chunk) {
    DB::table('inbox_items')->insert($chunk);
}
$ids = DB::table('inbox_items')->pluck('id');
foreach ($ids->chunk(500) as $chunk) {
    DB::table('inbox_item_texts')->insert($chunk->map(fn (int $id) => ['inbox_item_id' => $id, 'status' => 'done', 'content' => mb_substr($text, mt_rand(0, 20000), 5000), 'content_truncated' => false, 'attempts' => 1, 'created_at' => $now, 'updated_at' => $now])->all());
}
$start = microtime(true);
(new RecomputeSuggestions)->handle(app(InboxClassifier::class), app(InboxTextProcessor::class));
printf("Recompute of 2000 items (200 rules, texts of 5 000 characters): %.1f s\n", microtime(true) - $start);
