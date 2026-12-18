<?php

// Measures the reports of milestone 20 on the synthetic dataset. Usage: bash scripts/report-benchmark.sh (seeds
// contexico_test first). A copy of modules/reports is registered and activated through the same services as the
// screen, the core (php -S) and the module's serve start on free ports, and the script prints: the questions the module
// asks the core (median and maximum of 5, at most one a second like the module), EXPLAIN of their statements, the
// Reports page and the CSV through the core, a full recomputation by the worker (time, questions, peak memory), each
// report alone with bin/reports run, and the peak memory of serve. Never run against production data.

use App\ExtApi\Stats\DatedDocuments;
use App\ExtApi\Stats\Decisions;
use App\ExtApi\Stats\DocumentCounts;
use App\Models\DocumentType;
use App\Models\Module;
use App\Models\Role;
use App\Models\User;
use App\Modules\ModuleActivation;
use App\Modules\ModuleRegistry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! str_contains((string) DB::connection()->getDatabaseName(), 'test')) {
    fwrite(STDERR, "Refusing to run outside a test database.\n");
    exit(1);
}
$work = rtrim((string) ($argv[1] ?? ''), '/');
if ($work === '' || ! is_dir($work)) {
    fwrite(STDERR, "Usage: php scripts/report-benchmark.php <empty work directory>\n");
    exit(2);
}

function freePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new RuntimeException('no free port');
    }
    $port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
    fclose($socket);

    return $port;
}

function waitForPort(int $port): void
{
    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $code, $message, 0.2);
        if ($socket !== false) {
            fclose($socket);

            return;
        }
        usleep(100_000);
    }
    throw new RuntimeException("nothing listens on $port");
}

/**
 * @param  list<string>  $headers
 * @return array{status: int, ms: float, body: string}
 */
function http(string $url, array $headers): array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 60]);
    $body = (string) curl_exec($curl);
    $result = ['status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'ms' => (float) curl_getinfo($curl, CURLINFO_TOTAL_TIME) * 1000, 'body' => $body];
    curl_close($curl);

    return $result;
}

/**
 * @param  list<float>  $times
 */
function stats(array $times): string
{
    sort($times);

    return sprintf('median=%7.1f ms  max=%7.1f ms', $times[intdiv(count($times), 2)], end($times));
}

/**
 * Runs a command under /usr/bin/time; returns its output, the elapsed seconds and the peak memory in MB.
 *
 * @param  list<string>  $command
 * @param  array<string, string>  $env
 * @return array{out: string, seconds: float, mb: float, exit: int}
 */
function timed(array $command, string $cwd, array $env, string $work): array
{
    $times = "$work/time.txt";
    $process = proc_open(['/usr/bin/time', '-f', '%e %M', '-o', $times, ...$command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    $exit = proc_close($process);
    preg_match('/([\d.]+) (\d+)\s*$/', (string) file_get_contents($times), $measured);

    return ['out' => $out, 'seconds' => (float) ($measured[1] ?? 0), 'mb' => (int) ($measured[2] ?? 0) / 1024, 'exit' => $exit];
}

$processes = [];
register_shutdown_function(function () use (&$processes) {
    foreach ($processes as $process) {
        proc_terminate($process);
        proc_close($process);
    }
});

$slug = 'reports-bench';
$corePort = freePort();
$modulePort = freePort();
$manifest = json_decode((string) file_get_contents(base_path('modules/reports/manifest.json')), true);
$manifest['id'] = $slug;
$manifest['webhook_url'] = "http://127.0.0.1:$modulePort/hook";
mkdir("$work/modules/$slug", 0700, true);
mkdir("$work/module-data", 0700, true);
file_put_contents("$work/modules/$slug/manifest.json", (string) json_encode($manifest));
config(['contexico.modules.path' => "$work/modules"]);
app(ModuleRegistry::class)->scan();

$admin = User::factory()->create(['name' => 'Benchmark administrator', 'role_id' => Role::administrator()->id]);
$request = Request::create("/api/admin/modules/$slug/activate", 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'report-benchmark']);
$request->setUserResolver(fn () => $admin);
Auth::setUser($admin);
$activated = app(ModuleActivation::class)->activate($request, Module::query()->where('slug', $slug)->firstOrFail(), $admin);
$module = $activated['module'];
$module->forceFill(['settings' => [...(array) $module->settings, 'reports_enabled' => true, 'invoice_type' => 'fa', 'due_date_field' => 'due_date', 'amount_field' => 'amount_due', 'timezone' => 'Europe/Prague', 'days_ahead' => 7, 'approvals_report' => true]])->save();
$adminToken = $admin->createToken('report-benchmark')->plainTextToken;

$base = array_filter(getenv(), 'is_string');
$coreEnv = [...$base, 'MODULES_PATH' => "$work/modules"];
$moduleEnv = [...$base, 'CONTEXICO_URL' => "http://127.0.0.1:$corePort", 'CONTEXICO_TOKEN' => (string) $activated['token'], 'CONTEXICO_WEBHOOK_SECRET' => (string) $activated['secret'], 'REPORTS_DATA_DIR' => "$work/module-data"];
$coreLog = "$work/core.log";
$processes[] = proc_open([PHP_BINARY, '-S', "127.0.0.1:$corePort", '-t', public_path(), base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], [1 => ['file', $coreLog, 'a'], 2 => ['file', $coreLog, 'a']], $pipes, public_path(), $coreEnv);
$serve = proc_open([PHP_BINARY, '-S', "127.0.0.1:$modulePort", base_path('modules/reports/public/index.php')], [1 => ['file', "$work/serve.log", 'a'], 2 => ['file', "$work/serve.log", 'a']], $pipes, base_path('modules/reports'), $moduleEnv);
$processes[] = $serve;
waitForPort($corePort);
waitForPort($modulePort);

$core = "http://127.0.0.1:$corePort";
$moduleAuth = ['Authorization: Bearer '.$activated['token'], 'Accept: application/json'];
$adminAuth = ['Authorization: Bearer '.$adminToken, 'Accept: application/json'];
$asOf = Carbon::now('Europe/Prague')->startOfDay();
$type = (int) DocumentType::query()->where('code', 'fa')->value('id');
$overdue = ['type_id' => $type, 'date_field' => 'due_date', 'date_before' => $asOf->copy()->addDays(8)->toDateString(), 'status' => 'draft,in_approval,rejected', 'value_field' => 'amount_due', 'limit' => 1000];
$created = ['from' => $asOf->copy()->startOfMonth()->subMonths(11)->toDateString(), 'to' => $asOf->toDateString(), 'tz' => 'Europe/Prague', 'bucket' => 'month'];
$decided = ['from' => $asOf->copy()->subDays(89)->toDateString(), 'to' => $asOf->toDateString(), 'tz' => 'Europe/Prague'];

printf("Dataset: %d documents, %d invoices, %d approval steps (%d decided); as of %s\n", DB::table('documents')->count(), DB::table('documents')->where('document_type_id', $type)->count(),
    DB::table('approval_steps')->count(), DB::table('approval_steps')->whereNotNull('decided_at')->count(), $asOf->toDateString());

$first = json_decode(http("$core/api/ext/v1/stats/dated-documents?".http_build_query($overdue), $moduleAuth)['body'], true);
$cursor = is_array($first) ? ($first['next_cursor'] ?? null) : null;
$questions = [
    'catalog/document-types' => '/api/ext/v1/catalog/document-types',
    'R1 dated-documents p.1' => '/api/ext/v1/stats/dated-documents?'.http_build_query($overdue),
    'R1 dated-documents p.2' => '/api/ext/v1/stats/dated-documents?'.http_build_query([...$overdue, 'cursor' => $cursor]),
    'R2 documents (12 months)' => '/api/ext/v1/stats/documents?'.http_build_query($created),
    'R3 decisions (90 days)' => '/api/ext/v1/stats/decisions?'.http_build_query($decided),
];
echo "\nQuestions of the module to the core (HTTP, 5 runs, one a second):\n";
foreach ($questions as $label => $path) {
    $times = [];
    $rows = 0;
    foreach (range(1, 5) as $run) {
        $started = microtime(true);
        $answer = http($core.$path, $moduleAuth);
        if ($answer['status'] !== 200) {
            throw new RuntimeException("$label answered {$answer['status']}: ".substr($answer['body'], 0, 300));
        }
        $times[] = $answer['ms'];
        $rows = count((array) (json_decode($answer['body'], true)['data'] ?? []));
        usleep(max(0, (int) ((1.05 - (microtime(true) - $started)) * 1_000_000)));
    }
    printf("  %-26s rows=%5d  %s\n", $label, $rows, stats($times));
}

echo "\nEXPLAIN of the statements (the same services in this process):\n";
$statements = [];
DB::listen(function ($query) use (&$statements) {
    if (str_starts_with($query->sql, 'SET STATEMENT')) {
        $statements[] = [preg_replace('/^SET STATEMENT max_statement_time=[0-9.]+ FOR /', '', $query->sql), $query->bindings];
    }
});
app(DatedDocuments::class)->rows($type, 'due_date', DatedDocuments::dates($overdue['date_before'], null, null), ['draft', 'in_approval', 'rejected'], 'amount_due', null, 1000, true);
app(DocumentCounts::class)->count($created['from'], $created['to'], 'Europe/Prague', 'month', null);
app(Decisions::class)->count($decided['from'], $decided['to'], 'Europe/Prague', null);
foreach ($statements as $index => [$sql, $bindings]) {
    $plan = array_map(fn (object $row) => sprintf('%s:%s key=%s rows=%s%s', $row->table, $row->type, $row->key ?? '-', $row->rows ?? '-', $row->Extra ? ' ('.$row->Extra.')' : ''), DB::select('EXPLAIN '.$sql, $bindings));
    printf("  #%d %s\n     %s\n", $index + 1, substr(preg_replace('/\s+/', ' ', $sql), 0, 110), implode("\n     ", $plan));
}

echo "\nReports page through the core (the module answers from its store):\n";
$pages = ['overdue_invoices' => '?group=all&page=1', 'documents_created' => '?page=1', 'approvals_by_person' => '?page=1'];
foreach ($pages as $report => $query) {
    $answer = http("$core/api/admin/reports/$slug/$report$query", $adminAuth);
    printf("  first question %-20s state=%s  %.1f ms\n", $report, json_decode($answer['body'], true)['data']['state'] ?? $answer['status'], $answer['ms']);
}
$before = substr_count((string) file_get_contents($coreLog), ' URI: /api/ext/v1/');
$worker = timed([PHP_BINARY, base_path('modules/reports/bin/reports'), 'worker', '--once'], base_path('modules/reports'), $moduleEnv, $work);
$asked = substr_count((string) file_get_contents($coreLog), ' URI: /api/ext/v1/') - $before;
printf("  full recomputation (worker --once, 3 reports): %.1f s, %d questions to the core, peak memory %.1f MB, exit %d\n", $worker['seconds'], $asked, $worker['mb'], $worker['exit']);
echo '    '.str_replace("\n", "\n    ", trim($worker['out']))."\n";
$computedAt = null;
foreach ($pages as $report => $query) {
    $times = [];
    $state = null;
    foreach (range(1, 5) as $run) {
        $answer = http("$core/api/admin/reports/$slug/$report$query", $adminAuth);
        $times[] = $answer['ms'];
        $data = json_decode($answer['body'], true)['data'] ?? [];
        $state = $data['state'] ?? $answer['status'];
        $computedAt = $report === 'overdue_invoices' ? ($data['computed_at'] ?? null) : $computedAt;
        $rows = $data['result']['total_rows'] ?? null;
    }
    printf("  page %-24s state=%s total_rows=%s  %s\n", $report, $state, $rows ?? '-', stats($times));
}
$times = [];
foreach (range(1, 5) as $run) {
    $csv = http("$core/api/admin/reports/$slug/overdue_invoices/csv?".http_build_query(['group' => 'all', 'computed_at' => $computedAt]), $adminAuth);
    $times[] = $csv['ms'];
}
printf("  CSV overdue_invoices (5 runs): status %d, %d lines, %.1f KB, %s\n", $csv['status'], max(0, substr_count($csv['body'], "\r\n") - 1), strlen($csv['body']) / 1024, stats($times));

echo "\nEach report alone (bin/reports run, saved settings):\n";
foreach (array_keys($pages) as $report) {
    $run = timed([PHP_BINARY, base_path('modules/reports/bin/reports'), 'run', $report], base_path('modules/reports'), $moduleEnv, $work);
    $result = json_decode($run['out'], true);
    printf("  %-20s %.1f s, %s questions, total_rows=%s, peak memory %.1f MB, exit %d\n", $report, $run['seconds'], $result['requests'] ?? '?', $result['data']['total_rows'] ?? '?', $run['mb'], $run['exit']);
}

$status = (string) @file_get_contents('/proc/'.proc_get_status($serve)['pid'].'/status');
preg_match('/VmHWM:\s+(\d+) kB/', $status, $peak);
printf("\nServe (php -S of the module): peak memory %.1f MB\n", ((int) ($peak[1] ?? 0)) / 1024);
