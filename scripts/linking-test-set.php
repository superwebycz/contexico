<?php

// A test set for the linking of milestone 18 on the dev instance: 50 orders, each with its invoice and its framework
// contract (150 PDF documents, 150 expected links: invoice → order, invoice → contract, order → contract), in five
// variants (Czech; English; slashes and leading zeros; label on the next line and a number with spaces; English with
// the own number of the order only in its name). All companies, numbers and people are fictitious (numbers of the year
// 2027, company IDs fail the IČO check digit). The documents go the whole way: PDF in the inbox directory, scan, text
// extraction, filing through POST /api/inbox/{id}/convert (the same request as the screen, as the administrator) into
// the department "Testovací sada propojení"; triples 26–50 are filed invoice first, so their links appear later.
//
// Usage: php scripts/linking-test-set.php make            PDFs and manifest into storage/e2e/linking-test-set
//        php scripts/linking-test-set.php import [--triples=N]  scan and file the first N triples not filed yet (default all)
//        php scripts/linking-test-set.php verify          expected links against the register and the links
//        php scripts/linking-test-set.php remove          delete the set (documents of the department, its items, the department)
// Make a backup first (bash scripts/backup.sh) and switch the AI worker off (Settings → Služby při startu): the AI
// module would otherwise send the 150 texts to its model.

use App\Documents\LinkingSettings;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

const SET_DEPARTMENT = 'Testovací sada propojení';
const SET_PREFIX = 'propojeni-2027-';
const TRIPLES = 50;
$out = base_path('storage/e2e/linking-test-set');

/**
 * Fictitious company IDs: eight digits whose last digit is never the right check digit.
 */
function fakeIco(int $seed): string
{
    $digits = str_pad((string) (2300000 + $seed * 7919 % 7000000), 7, '0', STR_PAD_LEFT);
    $sum = 0;
    foreach (str_split($digits) as $i => $digit) {
        $sum += (int) $digit * (8 - $i);
    }
    $check = (11 - $sum % 11) % 10;

    return $digits.(($check + 1) % 10);
}

/**
 * @return list<array<string, mixed>>
 */
function plan(): array
{
    $companies = ['Kancelář Alfa s.r.o.', 'Northwind Components Ltd.', 'Beta nábytek a.s.', 'Harbor Tools GmbH', 'Gama stavby s.r.o.', 'Brightline Supply Ltd.', 'Delta tisk s.r.o.', 'Stonebridge Office Inc.', 'Epsilon servis s.r.o.', 'Crestline Parts Ltd.'];
    $goods = ['kancelářské židle', 'network switches', 'stoly do zasedačky', 'cordless drills', 'tonerové kazety', 'standing desks', 'papír A4', 'monitor arms', 'skříně na spisy', 'label printers'];
    $docs = [];
    for ($i = 1; $i <= TRIPLES; $i++) {
        $v = ($i - 1) % 5;
        $company = $companies[($i - 1) % count($companies)];
        $item = $goods[($i - 1) % count($goods)];
        $ico = fakeIco($i);
        $english = in_array($v, [1, 4], true);
        $contract = match ($v) {
            1 => sprintf('CTR-2027-%03d', $i), 4 => sprintf('AGR-2027-%03d', $i), default => sprintf('SML-2027-%03d', $i)
        };
        $order = ($english ? 'PO-2027-' : 'OBJ-2027-').(1000 + $i);
        $invoice = sprintf($english ? 'INV-2027-%04d' : 'FV-2027-%04d', $i);
        $day = 1 + ($i % 27);
        $amount = number_format(1000 * (3 + $i % 17), 2, ',', ' ');

        $contractText = match ($v) {
            1 => "SUPPLY AGREEMENT\nContract No.: $contract\nSupplier: $company, Company ID: $ico\nCustomer: Contexico Test Customer Inc.\nSubject: framework supply of $item\nSigned: 2027-01-".sprintf('%02d', $day)."\nValid until: 2028-12-31\n",
            4 => "FRAMEWORK AGREEMENT\nAgreement No.: $contract\nSupplier: $company, Company ID: $ico\nCustomer: Contexico Test Customer Inc.\nSubject: framework supply of $item\nSigned: 2027-01-".sprintf('%02d', $day)."\n",
            default => "RÁMCOVÁ KUPNÍ SMLOUVA\nČíslo smlouvy: $contract\nProdávající: $company, IČO: $ico\nKupující: Testovací odběratel a.s.\nPředmět: průběžné dodávky – $item\nDatum podpisu: $day. 1. 2027\nPlatnost do: 31. 12. 2028\n",
        };
        $orderText = match ($v) {
            1 => "PURCHASE ORDER\nPO Number: $order\nVendor: $company\nShip to: Contexico Test Customer Inc.\nUnder Contract No. $contract\nItems: 12 × $item\nOrder date: 2027-02-".sprintf('%02d', $day)."\nTotal: $amount EUR\n",
            2 => "OBJEDNÁVKA\nObjednávka č.\t\t\tDatum objednávky\n$order\t\t\t$day. 2. 2027\nDodavatel: $company, IČO: $ico\nNa základě rámcové smlouvy č. ".str_replace('-', '/', $contract)." u Vás objednáváme: $item\nCelkem: $amount Kč\n",
            3 => "Objednávka č. $order\nDodavatel: $company, IČO: $ico\nObjednáváme ke smlouvě č. $contract:\n$item, 20 ks\nCelkem: $amount Kč\n",
            4 => "ORDER CONFIRMATION\n$order\nVendor: $company\nAgreement No. $contract\nItems: 6 × $item\nTotal: $amount EUR\n",
            default => "OBJEDNÁVKA č. $order\nDodavatel: $company, IČO: $ico\nOdběratel: Testovací odběratel a.s.\nNa základě rámcové smlouvy č. $contract u Vás objednáváme:\n$item, 40 ks\nDatum objednávky: $day. 2. 2027\nCelkem bez DPH: $amount Kč\n",
        };
        $invoiceText = match ($v) {
            1 => "INVOICE\nInvoice No.: $invoice\nVendor: $company\nYour PO number: $order\nContract No.: $contract\nInvoice date: 2027-03-".sprintf('%02d', $day)."\nTotal due: $amount EUR\n",
            2 => "Faktura – daňový doklad č. $invoice\nDodavatel: $company, IČO: $ico\nVaše objednávka č.: ".str_replace('OBJ-2027-', 'OBJ-2027-0', $order)."\nPlněno ke smlouvě č. ".str_replace('-', '/', $contract)."\nDatum splatnosti: $day. 3. 2027\nCelkem k úhradě: $amount Kč\n",
            3 => "Faktura\nČíslo faktury: $invoice\nDodavatel: $company, IČO: $ico\nČíslo objednávky:\n".str_replace('-', ' ', $order)."\nDle smlouvy č. $contract\nCelkem k úhradě: $amount Kč\n",
            4 => "INVOICE\nInvoice number: $invoice\nVendor: $company\nOrder No.: $order\nAgreement No.: $contract\nTotal due: $amount EUR\n",
            default => "Faktura – daňový doklad\nČíslo faktury: $invoice\nDodavatel: $company, IČO: $ico\nČíslo objednávky: $order\nDle smlouvy č. $contract\nDatum splatnosti: $day. 3. 2027\nCelkem k úhradě: $amount Kč\n",
        };

        $file = fn (string $kind, string $number) => sprintf('%s%02d-%s-%s', SET_PREFIX, $i, $kind, strtolower(str_replace(['/', ' '], '-', $number)));
        $docs[] = ['triple' => $i, 'variant' => $v, 'kind' => 'contract', 'number' => $contract, 'file' => $file('smlouva', $contract), 'text' => $contractText,
            'name' => ($english ? 'Supply agreement ' : 'Rámcová smlouva ').$contract.' '.$company,
            'metadata' => ['contract_number' => $contract, 'contract_kind' => 'rámcová', 'counterparty' => $company, 'counterparty_ico' => $ico, 'subject' => 'Dodávky – '.$item, 'signed_date' => sprintf('2027-01-%02d', $day), 'valid_from' => sprintf('2027-01-%02d', $day)]];
        $docs[] = ['triple' => $i, 'variant' => $v, 'kind' => 'order', 'number' => $order, 'file' => $file('objednavka', $order), 'text' => $orderText,
            'name' => ($english ? 'Purchase order ' : 'Objednávka ').$order.' '.$company, 'metadata' => [], 'cites' => ['contract' => $contract]];
        $docs[] = ['triple' => $i, 'variant' => $v, 'kind' => 'invoice', 'number' => $invoice, 'file' => $file('faktura', $invoice), 'text' => $invoiceText,
            'name' => ($english ? 'Invoice ' : 'Faktura ').$invoice.' '.$company,
            'metadata' => ['invoice_number' => $invoice, 'supplier' => $company, 'supplier_ico' => $ico, 'due_date' => sprintf('2027-03-%02d', $day)], 'cites' => ['order' => $order, 'contract' => $contract]];
    }

    return $docs;
}

/**
 * The filing order: triples 1–25 contract, order, invoice; triples 26–50 invoice, order, contract.
 *
 * @param  list<array<string, mixed>>  $docs
 * @return list<array<string, mixed>>
 */
function filingOrder(array $docs): array
{
    $ordered = [];
    foreach (array_chunk($docs, 3) as $triple) {
        array_push($ordered, ...($triple[0]['triple'] <= 25 ? $triple : array_reverse($triple)));
    }

    return $ordered;
}

/**
 * A request through the HTTP kernel as the administrator: the same route, middleware and validation as the screen.
 *
 * @param  array<string, mixed>  $body
 * @return array{0: int, 1: mixed}
 */
function api(string $method, string $uri, array $body = []): array
{
    $admin = User::query()->get()->first(fn (User $user) => $user->isAdmin() && ! str_ends_with($user->email, '@example.test'));
    app('auth')->guard('sanctum')->setUser($admin);
    app('auth')->shouldUse('sanctum');
    $request = Request::create('/api'.$uri, $method, [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'], $body === [] ? null : (string) json_encode($body));
    $kernel = app(HttpKernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
}

/**
 * @return array<string, int>
 */
function types(): array
{
    $types = [];
    foreach (DocumentType::query()->where('active', true)->get() as $type) {
        $kind = LinkingSettings::kind($type->name, $type->code);
        if ($kind !== null && ! isset($types[$kind])) {
            $types[$kind] = $type->id;
        }
    }
    foreach (['invoice', 'order', 'contract'] as $kind) {
        if (! isset($types[$kind])) {
            throw new RuntimeException("No active document type for $kind.");
        }
    }

    return $types;
}

$command = $argv[1] ?? '';
$option = fn (string $name) => collect($argv)->first(fn (string $arg) => str_starts_with($arg, "--$name="));

if ($command === 'make') {
    File::ensureDirectoryExists($out.'/txt');
    File::ensureDirectoryExists($out.'/pdf');
    File::cleanDirectory($out.'/txt');
    File::cleanDirectory($out.'/pdf');
    $docs = plan();
    foreach ($docs as $doc) {
        file_put_contents($out.'/txt/'.$doc['file'].'.txt', $doc['text']);
    }
    $files = array_map(fn (array $doc) => $out.'/txt/'.$doc['file'].'.txt', $docs);
    foreach (array_chunk($files, 30) as $chunk) {
        exec('soffice --headless --convert-to pdf --outdir '.escapeshellarg($out.'/pdf').' '.implode(' ', array_map('escapeshellarg', $chunk)).' >/dev/null 2>&1', $ignored, $code);
        if ($code !== 0) {
            throw new RuntimeException('soffice failed');
        }
    }
    file_put_contents($out.'/manifest.json', json_encode(array_map(fn (array $doc) => array_diff_key($doc, ['text' => 1]), $docs), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    echo count(glob($out.'/pdf/*.pdf') ?: [])." PDFs in $out/pdf\n";
    exit(0);
}

if ($command === 'import') {
    $types = types();
    $docs = filingOrder(plan());
    $limit = $option('triples') === null ? TRIPLES : (int) substr((string) $option('triples'), 10);
    $department = Department::query()->where('name', SET_DEPARTMENT)->first();
    if ($department === null) {
        [$status, $body] = api('POST', '/departments', ['name' => SET_DEPARTMENT]);
        if ($status !== 201) {
            throw new RuntimeException("Department not created ($status): ".json_encode($body));
        }
        $department = Department::query()->findOrFail($body['data']['id']);
    }
    $filed = Document::query()->where('department_id', $department->id)->pluck('name')->all();
    $wanted = array_values(array_filter($docs, fn (array $doc) => $doc['triple'] <= $limit && ! in_array($doc['name'], $filed, true)));
    if ($wanted === []) {
        echo "Nothing to file.\n";
        exit(0);
    }

    $inbox = (string) config('contexico.inbox.path');
    foreach ($wanted as $doc) {
        if (InboxItem::query()->where('original_name', $doc['file'].'.pdf')->doesntExist()) {
            copy($out.'/pdf/'.$doc['file'].'.pdf', $inbox.'/'.$doc['file'].'.pdf');
        }
    }
    for ($attempt = 0; $attempt < 30; $attempt++) {
        Artisan::call('contexico:inbox-scan', ['--limit' => 200]);
        $items = InboxItem::query()->whereIn('original_name', array_map(fn (array $doc) => $doc['file'].'.pdf', $wanted))->pluck('id', 'original_name');
        if (count($items) === count($wanted)) {
            break;
        }
        sleep(5);
    }
    echo count($items).' of '.count($wanted)." items in Příchozí, waiting for their text\n";
    for ($attempt = 0; $attempt < 120; $attempt++) {
        $done = DB::table('inbox_item_texts')->whereIn('inbox_item_id', $items->values())->where('status', 'done')->count();
        if ($done === count($items)) {
            break;
        }
        sleep(5);
    }
    echo "texts done: $done\n";

    $count = 0;
    foreach ($wanted as $doc) {
        $id = $items[$doc['file'].'.pdf'] ?? null;
        if ($id === null) {
            echo "missing item {$doc['file']}\n";

            continue;
        }
        [$status, $body] = api('POST', "/inbox/$id/convert", ['document_type_id' => $types[$doc['kind']], 'department_id' => $department->id, 'name' => $doc['name'], 'metadata' => $doc['metadata']]);
        if ($status === 429) {
            sleep(60);
            [$status, $body] = api('POST', "/inbox/$id/convert", ['document_type_id' => $types[$doc['kind']], 'department_id' => $department->id, 'name' => $doc['name'], 'metadata' => $doc['metadata']]);
        }
        if ($status !== 201) {
            echo "{$doc['file']}: HTTP $status ".mb_substr((string) json_encode($body, JSON_UNESCAPED_UNICODE), 0, 300)."\n";

            continue;
        }
        $count++;
    }
    echo "filed: $count\n";
    exit(0);
}

if ($command === 'verify') {
    $department = Department::query()->where('name', SET_DEPARTMENT)->firstOrFail();
    $ids = Document::query()->where('department_id', $department->id)->pluck('id', 'name');
    $expected = 0;
    $found = 0;
    $missing = [];
    foreach (plan() as $doc) {
        foreach ($doc['cites'] ?? [] as $kind => $number) {
            $expected++;
            $target = collect(plan())->first(fn (array $other) => $other['kind'] === $kind && $other['number'] === $number);
            $from = $ids[$doc['name']] ?? null;
            $to = $target === null ? null : ($ids[$target['name']] ?? null);
            [$a, $b] = $from === null || $to === null ? [0, 0] : DocumentLink::pair($from, $to);
            $link = DocumentLink::query()->where('document_a_id', $a)->where('document_b_id', $b)->whereNull('removed_at')->first();
            if ($link !== null && $link->cites($from)) {
                $found++;
            } else {
                $missing[] = "{$doc['number']} → $number (triple {$doc['triple']}, variant {$doc['variant']})";
            }
        }
    }
    $setIds = $ids->values()->all();
    $all = DocumentLink::query()->whereNull('removed_at')->where(fn ($q) => $q->whereIn('document_a_id', $setIds)->orWhereIn('document_b_id', $setIds))->get();
    $outside = $all->filter(fn (DocumentLink $link) => ! in_array($link->document_a_id, $setIds, true) || ! in_array($link->document_b_id, $setIds, true))->count();
    echo 'documents: '.count($ids)."\nexpected links: $expected, found: $found, links of the set in all: ".$all->count().", to documents outside the set: $outside, marked for review: ".$all->whereNotNull('needs_review_at')->count()."\n";
    echo 'origins: '.json_encode($all->countBy('origin')->all())."\n";
    foreach ($missing as $line) {
        echo "missing: $line\n";
    }
    exit($found === $expected && $all->count() === $expected && $outside === 0 ? 0 : 1);
}

if ($command === 'remove') {
    $department = Department::query()->where('name', SET_DEPARTMENT)->first();
    $documents = $department === null ? [] : Document::query()->where('department_id', $department->id)->pluck('id')->all();
    $items = InboxItem::query()->where('original_name', 'like', SET_PREFIX.'%')->pluck('id')->all();
    if (count($documents) > 3 * TRIPLES || Document::query()->whereIn('id', $documents)->where('name', 'not like', '%2027%')->exists()) {
        echo "Refusing: the department holds documents that are not of the set.\n";
        exit(1);
    }
    $keys = [];
    DB::transaction(function () use ($department, $documents, $items, &$keys) {
        $keys = DB::table('inbox_items')->whereIn('id', $items)->whereNotNull('storage_key')->pluck('storage_key')->all();
        foreach (['inbox_item_suggestions', 'inbox_item_external_suggestions', 'inbox_item_texts'] as $table) {
            DB::table($table)->whereIn('inbox_item_id', $items)->delete();
        }
        $findings = Schema::hasTable('archive_check_findings');
        if ($findings) {
            DB::table('archive_check_findings')->whereIn('inbox_item_id', $items)->delete();
        }
        DB::table('inbox_items')->whereIn('id', $items)->delete();
        $files = DB::table('document_files')->whereIn('document_id', $documents)->pluck('id');
        $keys = [...$keys, ...DB::table('document_files')->whereIn('id', $files)->pluck('storage_key')->all()];
        DB::table('document_file_texts')->whereIn('document_file_id', $files)->delete();
        if ($findings) {
            DB::table('archive_check_findings')->whereIn('document_file_id', $files)->delete();
        }
        DB::table('document_files')->whereIn('id', $files)->delete();
        DB::table('idempotency_keys')->whereIn('document_id', $documents)->delete();
        DB::table('documents')->whereIn('id', $documents)->delete();
        if ($department !== null) {
            DB::table('departments')->where('id', $department->id)->delete();
        }
    });
    $used = DB::table('document_files')->pluck('storage_key')->merge(DB::table('inbox_items')->whereNotNull('storage_key')->pluck('storage_key'))->all();
    foreach (array_unique(array_diff($keys, $used)) as $key) {
        Storage::disk('documents')->delete($key);
    }
    echo 'removed documents: '.count($documents).', incoming items: '.count($items)."\n";
    exit(0);
}

echo "Usage: php scripts/linking-test-set.php make | import [--triples=N] | verify | remove\n";
exit(1);
