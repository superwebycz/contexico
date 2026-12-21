<?php

// Measures the filters of the Dokumenty list of milestone 23 on the synthetic dataset. Usage: bash scripts/filter-benchmark.sh [--sql|--assistant]
// (seeds contexico_test first). Without --sql through the API of the core (parts A5 and M, measureThroughTheApi()).
// Mode --sql (part 0 of the brief) builds the planned statements with the query builder:
// DocumentAccess::listedFor + type + type_version IN + the JSON condition, the COUNT and a page of 25 in the order of
// the list, prints EXPLAIN and times 8 cases for the administrator, R1 and R2 (2 warm-up and 20 measured runs, median
// and p95). The numbers are preliminary: they do not pass the real code (criteria, hydration, with, ListStatementCap).
// Mode --assistant (part M and the risk "Souběh asistenta") asks the filter assistant through a copy of
// modules/ai-suggest with the fake provider (measureAssistant()).
// Never run against production data.

use App\Audit\AuditLog;
use App\Documents\Counterparties;
use App\Documents\DocumentAccess;
use App\Documents\DocumentListCriteria;
use App\Enums\AuditEventType;
use App\Enums\DeliveryStatus;
use App\Enums\InboxItemStatus;
use App\Models\Counterparty;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentTypeField;
use App\Models\InboxItem;
use App\Models\Module;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Modules\ModuleActivation;
use App\Modules\ModuleRegistry;
use App\Modules\ModuleSettings;
use App\Search\SearchQuery;
use App\Search\TextFolder;
use Database\Seeders\FilterBenchmarkSeeder;
use Database\Seeders\ReportBenchmarkSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Builder;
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
    fwrite(STDERR, "Usage: bash scripts/filter-benchmark.sh [--sql|--assistant|--search]\n");
    exit(2);
}
$sql = in_array('--sql', $argv, true);
$assistant = in_array('--assistant', $argv, true);
$search = in_array('--search', $argv, true);

const VALUE = 'JSON_VALUE(documents.metadata, ?)';
const NUMBER = "CASE WHEN JSON_TYPE(JSON_EXTRACT(documents.metadata, ?)) IN ('INTEGER','DOUBLE') THEN CAST(JSON_EXTRACT(documents.metadata, ?) AS DECIMAL(19,4)) END";
const WARM_UP = 2;
const RUNS = 20;
const PER_PAGE = 25;

$invoice = DocumentType::query()->where('code', ReportBenchmarkSeeder::INVOICE_CODE)->firstOrFail();
$users = [
    'admin' => User::query()->where('email', FilterBenchmarkSeeder::ADMIN_EMAIL)->firstOrFail(),
    'R1' => User::query()->where('email', FilterBenchmarkSeeder::R1_EMAIL)->firstOrFail(),
    'R2' => User::query()->whereHas('role', fn (Builder $role) => $role->where('name', FilterBenchmarkSeeder::R2_ROLE))->firstOrFail(),
];
if ($assistant) {
    measureAssistant($work, $users['admin'], (int) $invoice->id);
    exit(0);
}

/**
 * The versions of the invoice type in which the key has the data type (2A: only versions with the same data type).
 *
 * @return list<int>
 */
function versions(int $type, string $key, string $dataType): array
{
    return array_values(array_map('intval', DocumentTypeField::query()->where('document_type_id', $type)->where('key', $key)->where('data_type', $dataType)->orderBy('version')->pluck('version')->all()));
}

/**
 * @param  Builder<Document>  $query
 * @return Builder<Document>
 */
function dateBetween(Builder $query, int $type, string $key, string $from, string $to): Builder
{
    $path = '$.'.$key;

    return $query->whereIn('documents.type_version', versions($type, $key, 'date'))
        ->whereRaw(VALUE.' BETWEEN ? AND ?', [$path, $from, $to])
        ->whereRaw(VALUE." REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'", [$path])
        ->whereRaw('CAST('.VALUE.' AS DATE) IS NOT NULL', [$path]);
}

/**
 * @param  Builder<Document>  $query
 * @return Builder<Document>
 */
function amountBetween(Builder $query, int $type, string $key, string $currency, string $min, string $max): Builder
{
    return $query->whereIn('documents.type_version', versions($type, $key, 'amount'))
        ->whereRaw(VALUE.' = ?', ['$.'.$key.'.currency', $currency])
        ->whereRaw(NUMBER.' BETWEEN ? AND ?', ['$.'.$key.'.value', '$.'.$key.'.value', $min, $max]);
}

/**
 * @param  Builder<Document>  $query
 * @return Builder<Document>
 */
function textContains(Builder $query, int $type, string $key, string $word): Builder
{
    $stem = SearchQuery::stem($word);

    return $query->whereRaw('MATCH(documents.name, documents.search_text) AGAINST (? IN BOOLEAN MODE)', ['+'.$stem.'*'])
        ->whereIn('documents.type_version', versions($type, $key, 'text'))
        ->whereRaw(VALUE.' REGEXP ?', ['$.'.$key, TextFolder::pattern([$stem])]);
}

/**
 * @param  Builder<Document>  $query
 * @return Builder<Document>
 */
function textEquals(Builder $query, int $type, string $key, string $value): Builder
{
    return $query->whereIn('documents.type_version', versions($type, $key, 'text'))
        ->whereRaw(VALUE.' REGEXP ?', ['$.'.$key, '(?i)^\s*'.TextFolder::regex(trim($value)).'\s*$']);
}

/**
 * @param  Builder<Document>  $query
 * @return Builder<Document>
 */
function choice(Builder $query, int $type, string $key, string $value): Builder
{
    return $query->whereIn('documents.type_version', versions($type, $key, 'select'))->whereRaw(VALUE.' = ?', ['$.'.$key, $value]);
}

$zone = 'Europe/Prague';
$today = Carbon::now($zone)->startOfDay();
$lastMonth = [$today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()];
$year = [$today->copy()->startOfYear()->utc(), $today->copy()->addYearNoOverflow()->startOfYear()->utc()];
/*
 * The business partner of case 5 for each user: the most frequent one among the documents of the combination the user
 * sees, otherwise among all invoices the user sees (a partner the user does not see answers 404, as it should).
 */
$partners = [];
foreach ($users as $who => $user) {
    $listed = fn () => app(DocumentAccess::class)->listedFor(Document::query(), $user)->where('documents.document_type_id', $invoice->id);
    $counts = [];
    foreach ([amountBetween(dateBetween($listed()->where('documents.status', 'approved'), (int) $invoice->id, 'due_date', ...$lastMonth), (int) $invoice->id, 'amount_due', 'CZK', '1000', '5000'), $listed()->orderBy('documents.id')->limit(1000)] as $candidates) {
        $parties = app(Counterparties::class)->forDocuments($user, array_values(array_map('intval', $candidates->pluck('documents.id')->all())));
        $counts = array_count_values(array_merge([], ...array_map(fn (array $rows) => array_column($rows, 'id'), array_values($parties))));
        if ($counts !== []) {
            break;
        }
    }
    arsort($counts);
    $partners[$user->id] = app(Counterparties::class)->visibleFor($user, (int) array_key_first($counts)) ?? throw new RuntimeException("No business partner of case 5 for $who.");
}
$word = FilterBenchmarkSeeder::WORDS[0];
$vs = sprintf('2026%05d', 4321);
$type = (int) $invoice->id;

/** @var array<string, array{page: int, build: Closure(Builder<Document>, User): Builder<Document>}> $cases */
$cases = [
    '1 due_date last_month' => ['page' => 1, 'build' => fn (Builder $q) => dateBetween($q->where('documents.document_type_id', $type), $type, 'due_date', ...$lastMonth)],
    '2 amount_due 1000-5000 CZK' => ['page' => 1, 'build' => fn (Builder $q) => amountBetween($q->where('documents.document_type_id', $type), $type, 'amount_due', 'CZK', '1000', '5000')],
    "3 supplier contains $word" => ['page' => 1, 'build' => fn (Builder $q) => textContains($q->where('documents.document_type_id', $type), $type, 'supplier', $word)],
    "4 vs equals $vs" => ['page' => 1, 'build' => fn (Builder $q) => textEquals($q->where('documents.document_type_id', $type), $type, 'vs', $vs)],
    '5 date + amount + partner + status' => ['page' => 1, 'build' => fn (Builder $q, User $user) => app(Counterparties::class)->filter(
        amountBetween(dateBetween($q->where('documents.document_type_id', $type)->where('documents.status', 'approved'), $type, 'due_date', ...$lastMonth), $type, 'amount_due', 'CZK', '1000', '5000'),
        $user,
        $partners[$user->id],
    )],
    '6 created this_year + no partner, no type' => ['page' => 1, 'build' => fn (Builder $q, User $user) => app(Counterparties::class)->withoutCounterparty($q->where('documents.created_at', '>=', $year[0])->where('documents.created_at', '<', $year[1]), $user)],
    '7 payment = zaplaceno' => ['page' => 1, 'build' => fn (Builder $q) => choice($q->where('documents.document_type_id', $type), $type, 'payment', 'zaplaceno')],
    '8 case 1, page 40' => ['page' => 40, 'build' => fn (Builder $q) => dateBetween($q->where('documents.document_type_id', $type), $type, 'due_date', ...$lastMonth)],
];

/**
 * @param  Builder<Document>  $query
 * @return array{ms: float, total: int, rows: int}
 */
function measureOnce(Builder $query, int $page): array
{
    $start = hrtime(true);
    $total = (clone $query)->toBase()->getCountForPagination();
    $rows = (clone $query)->orderBy('documents.created_at', 'desc')->orderBy('documents.id', 'desc')->forPage($page, PER_PAGE)->toBase()->get(['documents.*']);

    return ['ms' => (hrtime(true) - $start) / 1e6, 'total' => $total, 'rows' => $rows->count()];
}

function freePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new RuntimeException('no free port');
    }
    $name = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr($name, strrpos($name, ':') + 1);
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
 * The default mode (parts A5 and M): the same 8 cases through GET /api/documents of the core (php -S on a free port,
 * tokens of the three users) with the parameters the page sends (with=related,counterparty, tz), so the numbers pass
 * the real code: the criteria, hydration, with, the summaries and ListStatementCap. The limits of the list for the
 * process of the core only are raised, the run would hit them.
 *
 * @param  array<string, User>  $users
 * @param  array<int, Counterparty>  $partners  the partner of case 5 for each user id
 */
function measureThroughTheApi(string $work, array $users, int $type, string $zone, array $partners, string $word, string $vs): void
{
    $port = freePort();
    $log = "$work/core.log";
    $env = [...array_filter(getenv(), 'is_string'), 'FILTER_FIELDS_PER_MINUTE' => '1000000', 'API_PER_MINUTE' => '1000000'];
    $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', public_path(), base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, public_path(), $env);
    register_shutdown_function(function () use ($server) {
        proc_terminate($server);
        proc_close($server);
    });
    waitForPort($port);
    $tokens = array_map(fn (User $user) => $user->createToken('filter-benchmark')->plainTextToken, $users);

    $field = fn (array $fields, array $more = []) => [...$more, 'document_type_id' => $type, 'fields' => $fields];
    $due = ['due_date' => ['period' => 'last_month']];
    $amount = ['amount_due' => ['currency' => 'CZK', 'min' => '1000', 'max' => '5000']];
    $requests = [
        '1 due_date last_month' => $field($due),
        '2 amount_due 1000-5000 CZK' => $field($amount),
        "3 supplier contains $word" => $field(['supplier' => ['contains' => $word]]),
        "4 vs equals $vs" => $field(['vs' => ['equals' => $vs]]),
        '5 date + amount + partner + status' => fn (User $user) => $field([...$due, ...$amount], ['counterparty_id' => $partners[$user->id]->id, 'status' => 'approved']),
        '6 created this_year + no partner, no type' => ['created_period' => 'this_year', 'counterparty_id' => 'none'],
        '7 payment = zaplaceno' => $field(['payment' => ['value' => 'zaplaceno']]),
        '8 case 1, page 40' => $field($due, ['page' => 40]),
    ];

    $results = [];
    foreach ($requests as $label => $params) {
        echo "== $label\n";
        foreach ($users as $who => $user) {
            $url = "http://127.0.0.1:$port/api/documents?".http_build_query([...($params instanceof Closure ? $params($user) : $params), 'with' => 'related,counterparty', 'tz' => $zone]);
            $headers = ['Authorization: Bearer '.$tokens[$who], 'Accept: application/json'];
            $times = [];
            $total = 0;
            $rows = 0;
            for ($i = 0; $i < WARM_UP + RUNS; $i++) {
                $answer = http($url, $headers);
                if ($answer['status'] !== 200) {
                    throw new RuntimeException("$label, $who answered {$answer['status']}: ".substr($answer['body'], 0, 300));
                }
                if ($i >= WARM_UP) {
                    $times[] = $answer['ms'];
                }
                $body = (array) json_decode($answer['body'], true);
                $total = (int) ($body['meta']['total'] ?? 0);
                $rows = count((array) ($body['data'] ?? []));
            }
            $stats = summary($times);
            $results[] = ['case' => $label, 'user' => $who, ...$stats];
            printf("  %-5s total=%-5d page rows=%-3d median=%7.1f ms  p95=%7.1f ms\n", $who, $total, $rows, $stats['median'], $stats['p95']);
        }
    }

    echo "\nDecision rule (brief 0.3) through the API: median <= 500 ms and p95 <= 1000 ms for every case and user\n";
    $within = true;
    foreach ($results as $result) {
        $ok = $result['median'] <= 500 && $result['p95'] <= 1000;
        $within = $within && $ok;
        printf("%-42s %-5s median=%7.1f p95=%7.1f  %s\n", $result['case'], $result['user'], $result['median'], $result['p95'], $ok ? 'OK' : 'OVER LIMITS');
    }
    echo $within ? "RESULT: all cases within the limits -> 1A\n" : "RESULT: some case over the limits -> only the shape of the query may change, otherwise stop and propose B\n";
}

function measureSearch(string $work, array $users, int $type, string $zone, array $partners, string $word, string $vs): void
{
    $port = freePort();
    $log = "$work/core.log";
    $env = [...array_filter(getenv(), 'is_string'), 'FILTER_FIELDS_PER_MINUTE' => '1000000', 'API_PER_MINUTE' => '1000000', 'SEARCH_PER_MINUTE' => '1000000'];
    $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', public_path(), base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, public_path(), $env);
    register_shutdown_function(function () use ($server) {
        proc_terminate($server);
        proc_close($server);
    });
    waitForPort($port);
    $tokens = array_map(fn (User $user) => $user->createToken('search-benchmark')->plainTextToken, $users);
    $listTakesText = in_array('q', DocumentListCriteria::KEYS, true);
    $second = FilterBenchmarkSeeder::WORDS[1];
    $texts = ["1 word $word" => $word, "2 words $word Studio" => "$word Studio", "3 number $vs" => $vs, "4 phrase \"Faktura $second\"" => "\"Faktura $second\"", '5 common word faktura' => 'faktura'];
    $due = ['due_date' => ['period' => 'last_month']];
    $variants = [
        'search' => fn (string $q) => ['/api/search', ['q' => $q, 'per_page' => 25]],
        'search type+status' => fn (string $q) => ['/api/search', ['q' => $q, 'per_page' => 25, 'document_type_id' => $type, 'status' => 'approved']],
        'list' => fn (string $q) => ['/api/documents', ['q' => $q]],
        'list type+status' => fn (string $q) => ['/api/documents', ['q' => $q, 'document_type_id' => $type, 'status' => 'approved']],
        'list partner' => fn (string $q, User $user) => ['/api/documents', ['q' => $q, 'counterparty_id' => $partners[$user->id]->id]],
        'list due last_month' => fn (string $q) => ['/api/documents', ['q' => $q, 'document_type_id' => $type, 'fields' => $due]],
        'list created this_year' => fn (string $q) => ['/api/documents', ['q' => $q, 'created_period' => 'this_year']],
    ];
    if (! $listTakesText) {
        echo "The list does not take q yet (DocumentListCriteria::KEYS): only the /api/search cases are measured.\n";
    }

    $worst = 0.0;
    foreach ($texts as $label => $q) {
        echo "== $label\n";
        foreach ($variants as $variant => $build) {
            if (str_starts_with($variant, 'list') && ! $listTakesText) {
                continue;
            }
            foreach ($users as $who => $user) {
                [$path, $params] = $build($q, $user);
                $url = "http://127.0.0.1:$port$path?".http_build_query([...$params, ...($path === '/api/documents' ? ['with' => 'related,counterparty', 'tz' => $zone] : [])]);
                $headers = ['Authorization: Bearer '.$tokens[$who], 'Accept: application/json'];
                $times = [];
                $total = 0;
                $rows = 0;
                for ($i = 0; $i < WARM_UP + RUNS; $i++) {
                    $answer = http($url, $headers);
                    if ($answer['status'] !== 200) {
                        throw new RuntimeException("$label, $variant, $who answered {$answer['status']}: ".substr($answer['body'], 0, 300));
                    }
                    if ($i >= WARM_UP) {
                        $times[] = $answer['ms'];
                    }
                    $body = (array) json_decode($answer['body'], true);
                    $total = (int) ($body['meta']['total'] ?? 0);
                    $rows = count((array) ($body['data'] ?? []));
                }
                $stats = summary($times);
                $worst = max($worst, $stats['p95']);
                printf("  %-24s %-5s total=%-5d rows=%-3d median=%7.1f ms  p95=%7.1f ms\n", $variant, $who, $total, $rows, $stats['median'], $stats['p95']);
            }
        }
    }
    printf("\nWorst p95 of all cases: %.1f ms\n", $worst);
}

/**
 * Mode --assistant (part M of the brief and the risk "Souběh asistenta"): a copy of modules/ai-suggest is registered in
 * the MODULES_PATH of the run and activated through ModuleActivation like the screen, and its switch Asistent filtrů is
 * switched on through ModuleSettings like Administrace. The core starts with php -S and 2 workers like the web service of
 * the development (contexico.services, web), the module with php -S of public/index.php in one process like
 * bin/ai-suggest serve, with the fake provider and the fixture of the run. Measured: one question of the administrator
 * without a delay of the model, the time of the core without a model (a warm-up, then the median and maximum of 5), and
 * two simultaneous questions with a delay of the model of 5 s (curl_multi, a common start). During them a delivery of an
 * Inbox webhook (inbox.item_text_ready, recorded through AuditLog like the extraction of the Inbox) goes to the module
 * through contexico:webhooks-dispatch started 1 s after the common start; after the answers the command is repeated
 * every 3 s until the delivery is delivered (at most 90 s).
 */
function measureAssistant(string $work, User $admin, int $type): void
{
    $slug = 'ai-suggest-bench';
    $delayMs = 5000;
    $limit = (int) config('contexico.modules.filter_assistant_timeout_seconds');
    $corePort = freePort();
    do {
        $modulePort = freePort();
    } while ($modulePort === $corePort);
    $manifest = (array) json_decode((string) file_get_contents(base_path('modules/ai-suggest/manifest.json')), true);
    $manifest['id'] = $slug;
    $manifest['webhook_url'] = "http://127.0.0.1:$modulePort/webhook";
    mkdir("$work/modules/$slug", 0700, true);
    mkdir("$work/module-data", 0700, true);
    file_put_contents("$work/modules/$slug/manifest.json", (string) json_encode($manifest));
    config(['contexico.modules.path' => "$work/modules"]);
    app(ModuleRegistry::class)->scan();

    $request = Request::create("/api/admin/modules/$slug/activate", 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'filter-benchmark']);
    $request->setUserResolver(fn () => $admin);
    Auth::setUser($admin);
    $activated = app(ModuleActivation::class)->activate($request, Module::query()->where('slug', $slug)->firstOrFail(), $admin);
    $module = $activated['module'];
    app(ModuleSettings::class)->update($request, $module, ['filter_assistant' => true], [], ['filter_assistant']);
    $token = $admin->createToken('filter-benchmark')->plainTextToken;

    // The answer of the fake model in the shape of the model (part C1): invoices due last month.
    $unset = ['period' => '', 'from' => '', 'to' => '', 'min' => '', 'max' => '', 'currency' => '', 'value' => '', 'contains' => '', 'equals' => ''];
    $proposal = ['document_type_id' => $type, 'department_id' => 0, 'status' => '', 'partner' => '', 'without_partner' => false,
        'created' => ['period' => '', 'from' => '', 'to' => ''], 'fields' => [['key' => 'due_date', ...$unset, 'period' => 'last_month']]];
    $fixture = fn (int $delay) => file_put_contents("$work/fixture.json", (string) json_encode([...($delay > 0 ? ['delay_ms' => $delay] : []), 'filter_assistant' => ['default' => $proposal]]));
    $fixture(0);

    $artisanEnv = [...array_filter(getenv(), 'is_string'), 'MODULES_PATH' => "$work/modules"];
    // The minute limit of the assistant (10 questions of a user) only for the core of the run: 6 + 2 questions are near it.
    $coreEnv = [...$artisanEnv, 'PHP_CLI_SERVER_WORKERS' => '2', 'FILTER_ASSISTANT_PER_MINUTE' => '1000'];
    $moduleEnv = ['PATH' => (string) getenv('PATH'), 'AI_PROVIDER' => 'fake', 'AI_ENV' => 'testing', 'AI_MODEL' => 'fake-small', 'AI_FAKE_FIXTURE' => "$work/fixture.json", 'AI_DATA_DIR' => "$work/module-data",
        'CONTEXICO_URL' => "http://127.0.0.1:$corePort", 'CONTEXICO_TOKEN' => (string) $activated['token'], 'CONTEXICO_WEBHOOK_SECRET' => (string) $activated['secret']];
    $serveLog = "$work/serve.log";
    $servers = [
        proc_open([PHP_BINARY, '-S', "127.0.0.1:$corePort", '-t', public_path(), base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], [1 => ['file', "$work/core.log", 'a'], 2 => ['file', "$work/core.log", 'a']], $pipes, public_path(), $coreEnv),
        proc_open([PHP_BINARY, '-S', "127.0.0.1:$modulePort", base_path('modules/ai-suggest/public/index.php')], [1 => ['file', $serveLog, 'a'], 2 => ['file', $serveLog, 'a']], $pipes, base_path('modules/ai-suggest'), $moduleEnv),
    ];
    register_shutdown_function(function () use ($servers) {
        foreach ($servers as $server) {
            stopServer($server);
        }
    });
    waitForPort($corePort);
    waitForPort($modulePort);
    $core = "http://127.0.0.1:$corePort";

    printf("Dataset: %d documents, %d invoices, %d active document types; the copy %s of modules/ai-suggest with the fake provider\n", DB::table('documents')->count(), DB::table('documents')->where('document_type_id', $type)->count(), DB::table('document_types')->where('active', true)->count(), $slug);
    printf("Core: php -S with PHP_CLI_SERVER_WORKERS=2 on :%d (limit for the module %d s); module: php -S of public/index.php, one process, on :%d\n", $corePort, $limit, $modulePort);

    $question = 'faktury po splatnosti za minulý měsíc';
    echo "\nOne question of the administrator without a delay of the model (fake, no delay_ms): a warm-up, then 5 one after another\n";
    $times = [];
    for ($run = 0; $run <= 5; $run++) {
        $curl = assistantRequest($core, $token, $question);
        $body = (string) curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $ms = (float) curl_getinfo($curl, CURLINFO_TOTAL_TIME) * 1000;
        curl_close($curl);
        if (! proposed($status, $body, $type)) {
            throw new RuntimeException("The assistant answered $status: ".substr($body, 0, 300));
        }
        if ($run === 0) {
            printf("  warm-up %.1f ms, proposal %s\n", $ms, (string) json_encode(json_decode($body, true)['data'] ?? null, JSON_UNESCAPED_UNICODE));

            continue;
        }
        $times[] = $ms;
    }
    printf("  runs %s ms\n  median=%7.1f ms  max=%7.1f ms\n", implode(', ', array_map(fn (float $ms) => sprintf('%.1f', $ms), $times)), summary($times)['median'], max($times));

    $fixture($delayMs);
    $item = (new InboxItem)->forceFill(['status' => InboxItemStatus::New, 'original_name' => 'filter-benchmark.pdf', 'source_name' => 'filter-benchmark.pdf', 'source_fingerprint' => hash('sha256', 'filter-benchmark'), 'attempts' => 0]);
    $item->save();
    app(AuditLog::class)->recordInbox(null, AuditEventType::InboxTextExtracted, $item);
    $delivery = WebhookDelivery::query()->where('module_id', $module->id)->sole();
    $questions = ['faktury po splatnosti za minulý měsíc', 'invoices overdue last month'];
    printf("\nTwo simultaneous questions with a delay of the model of %.1f s (curl_multi, a common start) and an Inbox webhook during them\n", $delayMs / 1000);
    printf("  delivery #%d of inbox.item_text_ready to %s before the start: %s\n", $delivery->id, $slug, deliveryState($delivery));
    clearstatcache();
    $logOffset = (int) filesize($serveLog);

    $multi = curl_multi_init();
    $handles = array_map(fn (string $text) => assistantRequest($core, $token, $text), $questions);
    foreach ($handles as $handle) {
        curl_multi_add_handle($multi, $handle);
    }
    $ends = [];
    $runs = [];
    $running = null;
    $clock = trim((string) shell_exec('date +%T'));
    $origin = microtime(true);
    do {
        curl_multi_exec($multi, $active);
        while (($info = curl_multi_info_read($multi)) !== false) {
            $ends[(int) array_search($info['handle'], $handles, true)] = microtime(true) - $origin;
        }
        if ($running === null && $runs === [] && microtime(true) - $origin >= 1.0) {
            $running = startDispatch($artisanEnv, "$work/dispatch-1.log", $origin);
        }
        if ($running !== null && ! ($state = proc_get_status($running['process']))['running']) {
            $runs[] = finishDispatch($running, (int) $state['exitcode'], $delivery, $origin);
            $running = null;
        }
        if ($active > 0) {
            curl_multi_select($multi, 0.05);
        } else {
            usleep(50_000);
        }
    } while ($active > 0 || $running !== null || $runs === []);

    $answers = [];
    foreach ($handles as $index => $handle) {
        $body = (string) curl_multi_getcontent($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $answers[] = ['status' => $status, 'ok' => proposed($status, $body, $type), 'end' => $ends[$index] ?? INF, 'body' => $body];
        curl_multi_remove_handle($multi, $handle);
        curl_close($handle);
    }
    curl_multi_close($multi);
    foreach ($answers as $index => $answer) {
        printf("  question %d \"%s\": HTTP %d, %s, ended %.2f s after the common start\n", $index + 1, $questions[$index], $answer['status'], $answer['ok'] ? 'proposal as in the fixture' : 'NO PROPOSAL '.substr($answer['body'], 0, 200), $answer['end']);
    }

    $answered = microtime(true);
    $idle = 0;
    $number = 1;
    while ($delivery->status === DeliveryStatus::Pending && microtime(true) - $answered < 90) {
        usleep(3_000_000);
        $number++;
        $run = startDispatch($artisanEnv, "$work/dispatch-$number.log", $origin);
        while (($state = proc_get_status($run['process']))['running']) {
            usleep(50_000);
        }
        $result = finishDispatch($run, (int) $state['exitcode'], $delivery, $origin);
        if ($result['attempted'] === 0 && $result['exit'] === 0) {
            $idle++;
        } else {
            $runs[] = $result;
        }
    }
    echo "  contexico:webhooks-dispatch runs that attempted a delivery (times from the common start):\n";
    foreach ($runs as $run) {
        printf("    %6.2f s - %6.2f s: attempted %d, exit %d -> %s\n", $run['started'], $run['ended'], $run['attempted'], $run['exit'], $run['state']);
    }
    printf("    and %d runs every 3 s with nothing due (the next attempt of the core after the backoff of %s s)\n", $idle, implode(', ', (array) config('contexico.modules.webhook_backoff_seconds')));
    printf("  final state of delivery #%d: %s\n", $delivery->id, deliveryState($delivery));
    $served = array_filter(explode("\n", substr((string) file_get_contents($serveLog), $logOffset)), fn (string $line) => str_contains($line, ' Accepted') || str_contains($line, ' Closing'));
    printf("  connections in the log of the module's php -S (whole seconds of the system clock; the common start at %s):\n    %s\n", $clock, implode("\n    ", $served));

    $ended = array_column($answers, 'end');
    sort($ended);
    $serialized = 0.8 * $delayMs / 1000 <= $ended[1] - $ended[0];
    $within = array_filter($answers, fn (array $answer) => ! $answer['ok'] || $answer['end'] > $limit) === [];
    $delivered = $delivery->status === DeliveryStatus::Delivered;
    printf("\nThe two questions ran %s: they ended %.2f s and %.2f s after the common start (%.2f s apart) with a delay of the model of %.1f s\n",
        $serialized ? 'ONE AFTER THE OTHER (the second waited for the first)' : 'CONCURRENTLY', $ended[0], $ended[1], $ended[1] - $ended[0], $delayMs / 1000);
    printf("Criterion (part M, risk Souběh asistenta): both questions answered within the core limit of %d s from the common start: %s; the Inbox webhook delivered in the end: %s (%d attempts)\n",
        $limit, $within ? 'yes' : 'NO', $delivered ? 'yes' : 'NO', $delivery->attempts);
    echo $within && $delivered ? "RESULT: criterion met\n" : "RESULT: criterion NOT met -> a known limitation in docs/administration.md, report to the user for a decision\n";
}

/**
 * A question of the user to POST /api/documents/filter-assistant of the core as the page sends it: JSON in the body and
 * the time zone of the browser.
 */
function assistantRequest(string $core, string $token, string $question): CurlHandle
{
    $curl = curl_init("$core/api/documents/filter-assistant");
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => (string) json_encode(['question' => $question, 'tz' => 'Europe/Prague']), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$token, 'Accept: application/json', 'Content-Type: application/json']]);

    return $curl;
}

/**
 * Whether the answer of the core carries the proposal of the fixture: 200 and the invoice type in the parameters.
 */
function proposed(int $status, string $body, int $type): bool
{
    $params = json_decode($body, true)['data']['params'] ?? null;

    return $status === 200 && is_array($params) && (int) ($params['document_type_id'] ?? 0) === $type;
}

/**
 * Starts php artisan contexico:webhooks-dispatch (the command of the scheduler) with the environment of the core and
 * does not wait for it.
 *
 * @param  array<string, string>  $env
 * @return array{process: resource, log: string, started: float}
 */
function startDispatch(array $env, string $log, float $origin): array
{
    $started = microtime(true) - $origin;
    $process = proc_open([PHP_BINARY, base_path('artisan'), 'contexico:webhooks-dispatch'], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, base_path(), $env);
    if (! is_resource($process)) {
        throw new RuntimeException('contexico:webhooks-dispatch did not start');
    }

    return ['process' => $process, 'log' => $log, 'started' => $started];
}

/**
 * The run of contexico:webhooks-dispatch that has ended: its times from the common start, how many deliveries it
 * attempted (-1 when it printed no count) and the state of the delivery after it.
 *
 * @param  array{process: resource, log: string, started: float}  $run
 * @return array{started: float, ended: float, attempted: int, exit: int, state: string}
 */
function finishDispatch(array $run, int $exit, WebhookDelivery $delivery, float $origin): array
{
    $ended = microtime(true) - $origin;
    proc_close($run['process']);
    preg_match('/Attempted deliveries: (\d+)/', (string) file_get_contents($run['log']), $attempted);

    return ['started' => $run['started'], 'ended' => $ended, 'attempted' => (int) ($attempted[1] ?? -1), 'exit' => $exit, 'state' => deliveryState($delivery)];
}

/**
 * The delivery as the table holds it now.
 */
function deliveryState(WebhookDelivery $delivery): string
{
    $delivery->refresh();

    return sprintf('%s, attempts %d, last HTTP status %s, last error %s', $delivery->status->value, $delivery->attempts, $delivery->last_status_code ?? '-', $delivery->last_error ?? '-');
}

/**
 * Stops a server started with proc_open: the workers php -S forks for PHP_CLI_SERVER_WORKERS first, then the server.
 *
 * @param  resource  $process
 */
function stopServer($process): void
{
    $pid = (int) proc_get_status($process)['pid'];
    foreach (preg_split('/\s+/', trim((string) @file_get_contents("/proc/$pid/task/$pid/children"))) ?: [] as $child) {
        if ((int) $child > 0) {
            posix_kill((int) $child, SIGTERM);
        }
    }
    proc_terminate($process);
    proc_close($process);
}

/**
 * @param  list<float>  $times
 * @return array{median: float, p95: float}
 */
function summary(array $times): array
{
    sort($times);
    $count = count($times);
    $median = $count % 2 === 1 ? $times[intdiv($count, 2)] : ($times[$count / 2 - 1] + $times[$count / 2]) / 2;

    return ['median' => $median, 'p95' => $times[(int) ceil(0.95 * $count) - 1]];
}

/**
 * @param  Builder<Document>  $query
 */
function explain(Builder $query, int $page): string
{
    $lines = [];
    $count = (clone $query)->toBase()->selectRaw('COUNT(*) AS aggregate');
    $list = (clone $query)->orderBy('documents.created_at', 'desc')->orderBy('documents.id', 'desc')->forPage($page, PER_PAGE)->toBase()->select(['documents.*']);
    foreach (['COUNT' => $count, 'page' => $list] as $label => $statement) {
        foreach (DB::select('EXPLAIN '.$statement->toSql(), $statement->getBindings()) as $row) {
            $row = (array) $row;
            $lines[] = sprintf('    %-5s %-18s %-22s %-8s %-40s rows=%-6s %s', $label, (string) $row['select_type'], (string) $row['table'], (string) $row['type'], (string) ($row['key'] ?? '-'), (string) ($row['rows'] ?? '-'), (string) ($row['Extra'] ?? ''));
        }
    }

    return implode("\n", $lines);
}

$documents = DB::table('documents')->count();
$invoices = DB::table('documents')->where('document_type_id', $type)->count();
printf("Dataset: %d documents, %d invoices, %d business partners; today %s (%s), last month %s – %s\n", $documents, $invoices, app(Counterparties::class)->listFor($users['admin'], null)->total(), $today->toDateString(), $zone, ...$lastMonth);
printf("Partners of case 5: %s; MariaDB %s\n\n", implode(', ', array_map(fn (string $who) => sprintf('%s #%d (%d documents)', $who, $partners[$users[$who]->id]->id, count(app(Counterparties::class)->documentsOf($partners[$users[$who]->id]->id))), array_keys($users))), (string) DB::selectOne('SELECT VERSION() AS v')->v);

if ($search) {
    measureSearch($work, $users, $type, $zone, $partners, $word, $vs);
    exit(0);
}

if (! $sql) {
    measureThroughTheApi($work, $users, $type, $zone, $partners, $word, $vs);
    exit(0);
}

$results = [];
foreach ($cases as $label => $case) {
    echo "== $label\n";
    foreach ($users as $who => $user) {
        $query = fn () => ($case['build'])(app(DocumentAccess::class)->listedFor(Document::query(), $user), $user);
        for ($i = 0; $i < WARM_UP; $i++) {
            measureOnce($query(), $case['page']);
        }
        $times = [];
        $last = ['total' => 0, 'rows' => 0];
        for ($i = 0; $i < RUNS; $i++) {
            $last = measureOnce($query(), $case['page']);
            $times[] = $last['ms'];
        }
        $stats = summary($times);
        $results[] = ['case' => $label, 'user' => $who, ...$stats, 'total' => $last['total']];
        printf("  %-5s total=%-5d page rows=%-3d median=%7.1f ms  p95=%7.1f ms\n", $who, $last['total'], $last['rows'], $stats['median'], $stats['p95']);
        if ($who !== 'R1') {
            echo explain($query(), $case['page']), "\n";
        }
    }
}

echo "\nDecision rule (brief 0.3): the limits of the user median <= 500 ms and p95 <= 1000 ms; the reserve of --sql median <= 300 ms and p95 <= 700 ms\n";
$withinLimits = true;
$withinReserve = true;
foreach ($results as $result) {
    $limits = $result['median'] <= 500 && $result['p95'] <= 1000;
    $reserve = $result['median'] <= 300 && $result['p95'] <= 700;
    $withinLimits = $withinLimits && $limits;
    $withinReserve = $withinReserve && $reserve;
    printf("%-42s %-5s median=%7.1f p95=%7.1f  %s\n", $result['case'], $result['user'], $result['median'], $result['p95'], $reserve ? 'OK (reserve)' : ($limits ? 'within limits, outside reserve' : 'OVER LIMITS'));
}
echo $withinLimits ? ($withinReserve ? "RESULT: all cases within the reserve -> 1A\n" : "RESULT: all cases within the limits, some outside the reserve -> 1A, adjust the shape, the HTTP measurement after A5 decides\n") : "RESULT: some case over the limits -> only the shape of the query may change, otherwise stop and propose B\n";
