<?php

// Removes the data the visible scenarios created in the dev instance, except the data of scenario files
// that failed (kept for investigation). Run by scripts/user-tests.sh in step UT-4.
// Usage: php scripts/scenario-cleanup.php <run-start ISO time> <run tokens file> <playwright json report> [<report of the rerun>]
// A record is scenario data only when its name contains a run token of this run (tests/scenarios/support.ts
// RUN, followed by the two-digit code of the scenario file) AND it was created during the run. Data of
// scenario files that failed in their final run is kept. Before deleting it prints the counts and refuses
// (exit 1, nothing deleted) when more than SCENARIO_CLEANUP_MAX (default 500) records would go or when a
// record to delete is older than the start of the run. Users are never deleted (P-21): users created by the
// scenarios (scenario.*@example.test with the run code in the name) are only deactivated. Remembered names of
// counterparties (milestone 19) with the run code in the name go too, with the identifiers they gave. Counterparties
// (milestone 22) created during the run go after the documents of the run, also without the run code in the name,
// when no document left has them, no remembered name left points to them and no person named them: no name, only a
// name a document proposed, or a name with the run code of a scenario file that did not fail. Merged ones go before
// those they went into; one that a counterparty which stays went into stays. Mailboxes (milestone 30) with the run
// code in the name, also deleted ones, go with their message records and their incoming items, also items without
// the run code in the name; message records are not counted towards SCENARIO_CLEANUP_MAX.

use App\Inbox\InboxConfig;
use App\Models\Counterparty;
use App\Models\InboxItem;
use App\Models\Module;
use App\Models\User;
use App\Modules\ModuleSettings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../vendor/autoload.php';

/*
 * The switches of the filter assistant the scenario 34 turned off (milestone 23, U17): when the run broke before its
 * afterAll, the cleanup gives every module its value back through the service of Administrace and removes the file.
 */
const FILTER_ASSISTANT_SWITCHES = '.run34-filter-assistant.json';

/*
 * The switches of AI u dokladu the scenario 36 turned off (milestone 25), restored the same way.
 */
const DOCUMENT_ASSISTANT_SWITCHES = '.run36-document-assistant.json';

/*
 * Each state file of switches with the one setting it may restore and the label of its line in the output.
 */
const SWITCH_FILES = [
    FILTER_ASSISTANT_SWITCHES => ['setting' => 'filter_assistant', 'label' => 'Filter assistant'],
    DOCUMENT_ASSISTANT_SWITCHES => ['setting' => 'document_assistant', 'label' => 'Document assistant'],
];
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$since, $reports] = [Carbon::parse($argv[1] ?? 'now')->utc(), array_slice($argv, 3)];
$tokens = array_values(array_filter(array_map('trim', is_file($argv[2] ?? '') ? (array) file((string) $argv[2]) : []), fn (string $t) => preg_match('/^\d{8,}$/', $t) === 1));

$modulesPath = (string) config('contexico.modules.path');
foreach (SWITCH_FILES as $file => ['setting' => $setting, 'label' => $label]) {
    $switches = $modulesPath.'/'.$file;
    if ($modulesPath === '' || ! str_contains($modulesPath, 'scenario-modules') || ! is_file($switches)) {
        continue;
    }
    $restored = 0;
    foreach ((array) json_decode((string) file_get_contents($switches), true) as $entry) {
        $module = is_array($entry) && is_string($entry['slug'] ?? null) && ($entry['setting'] ?? null) === $setting ? Module::query()->where('slug', $entry['slug'])->first() : null;
        if ($module !== null) {
            app(ModuleSettings::class)->update(Request::create('/'), $module, [$setting => (bool) ($entry['value'] ?? false)], [], [$setting]);
            $restored++;
        }
    }
    unlink($switches);
    echo "$label switches restored: $restored\n";
}

if ($tokens === []) {
    echo "No scenario run tokens, nothing removed.\n";
    exit(0);
}
$until = Carbon::now()->utc()->addMinute();

/**
 * Two-digit codes of scenario files whose final result (the last report wins) has a failed test.
 *
 * @param  list<string>  $reports
 * @return list<string>
 */
function failedFileCodes(array $reports): array
{
    $status = [];
    $walk = function (array $suite) use (&$walk, &$status): void {
        foreach ($suite['suites'] ?? [] as $child) {
            $walk($child);
        }
        foreach ($suite['specs'] ?? [] as $spec) {
            if (preg_match('/(?:^|\/)(\d{2})-[^\/]+\.spec\.ts$/', (string) ($spec['file'] ?? $suite['file'] ?? ''), $m) !== 1) {
                continue;
            }
            foreach ($spec['tests'] ?? [] as $test) {
                foreach ($test['results'] ?? [] as $result) {
                    $status[$m[1]][] = (string) ($result['status'] ?? 'failed');
                }
            }
        }
    };
    $final = [];
    foreach ($reports as $report) {
        $status = [];
        $walk(json_decode((string) file_get_contents($report), true) ?: []);
        foreach ($status as $code => $results) {
            $final[$code] = count(array_diff($results, ['passed', 'skipped'])) > 0;
        }
    }

    return array_map(fn (int|string $code) => str_pad((string) $code, 2, '0', STR_PAD_LEFT), array_keys(array_filter($final)));
}

$failed = failedFileCodes(array_values(array_filter($reports, 'is_file')));
foreach ($failed as $code) {
    echo "keeping data of failed scenario file $code-*.spec.ts\n";
}

$ofPassedFile = function (string $name) use ($tokens, $failed): bool {
    foreach ($tokens as $token) {
        if (preg_match('/'.$token.'(\d{2})/', $name, $m) === 1) {
            return ! in_array($m[1], $failed, true);
        }
    }

    return false;
};

$scenario = function (string $table, string $column = 'name') use ($since, $until, $ofPassedFile): array {
    return DB::table($table)->whereBetween('created_at', [$since, $until])->get(['id', $column])
        ->filter(fn (object $row) => $ofPassedFile((string) $row->{$column}))->pluck('id')->map(fn ($id) => (int) $id)->all();
};

/**
 * Counterparties created during the run that go once the documents and remembered names of the run are gone: none
 * of the documents that stay has them, no remembered name that stays points to them, and no person named them (no
 * name, a name a document only proposed, or a name with the run code of a file that passed). A counterparty that
 * stays keeps the one it was merged into.
 *
 * @param  list<int>  $documents
 * @param  list<int>  $names
 * @return list<int>
 */
$scenarioCounterparties = function (array $documents, array $names) use ($since, $until, $ofPassedFile): array {
    $candidates = DB::table('counterparties')->whereBetween('created_at', [$since, $until])->get(['id', 'name', 'name_source'])
        ->filter(fn (object $party) => $party->name === null || $party->name_source === Counterparty::NAME_FROM_DOCUMENT || $ofPassedFile((string) $party->name))
        ->pluck('id')->map(fn ($id) => (int) $id)->all();
    $kept = [
        ...DB::table('document_counterparties')->whereIn('counterparty_id', $candidates)->whereNotIn('document_id', $documents)->pluck('counterparty_id')->all(),
        ...DB::table('remembered_names')->whereIn('counterparty_id', $candidates)->whereNotIn('id', $names)->pluck('counterparty_id')->all(),
    ];
    $parties = array_values(array_diff($candidates, array_map('intval', $kept)));
    do {
        $held = array_map('intval', DB::table('counterparties')->whereIn('merged_into_id', $parties)->whereNotIn('id', $parties)->pluck('merged_into_id')->all());
        $parties = array_values(array_diff($parties, $held));
    } while ($held !== []);

    return $parties;
};

/**
 * Bulk changes of documents (milestone 31, T18) that go with the documents of the run: those with an item of a
 * document of the run, whoever started them, and those the scenario users of a passed file started during the run,
 * also without any item. A change with an item of a document that stays (a document of a failed file or of a person)
 * stays with all its items, and so does the change an undo that stays undoes.
 *
 * @param  list<int>  $documents
 * @param  list<int>  $users
 * @return list<int>
 */
$scenarioBatches = function (array $documents, array $users) use ($since, $until): array {
    $candidates = array_values(array_unique(array_map('intval', [
        ...DB::table('document_batch_items')->whereIn('document_id', $documents)->distinct()->pluck('document_batch_id')->all(),
        ...DB::table('document_batches')->whereIn('user_id', $users)->whereBetween('created_at', [$since, $until])->pluck('id')->all(),
    ])));
    $staying = DB::table('document_batch_items')->whereIn('document_batch_id', $candidates)->whereNotIn('document_id', $documents)->distinct()->pluck('document_batch_id')->all();
    $batches = array_values(array_diff($candidates, array_map('intval', $staying)));
    do {
        $held = array_map('intval', DB::table('document_batches')->whereIn('undo_of', $batches)->whereNotIn('id', $batches)->pluck('undo_of')->all());
        $batches = array_values(array_diff($batches, $held));
    } while ($held !== []);

    return $batches;
};

$counts = [];
$storageKeys = [];
$thumbnails = [];
$moduleSlugs = [];
$originals = [];
$maximum = max(1, (int) (getenv('SCENARIO_CLEANUP_MAX') ?: 500));

try {
    DB::transaction(function () use ($scenario, $scenarioCounterparties, $scenarioBatches, $ofPassedFile, $since, $until, $maximum, &$counts, &$storageKeys, &$thumbnails, &$moduleSlugs, &$originals) {
        $mail = Schema::hasTable('mail_accounts');
        $mailboxes = $mail ? DB::table('mail_accounts')->where('created_at', '<=', $until)->get(['id', 'name'])
            ->filter(fn (object $row) => $ofPassedFile((string) $row->name))->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
        $items = $scenario('inbox_items', 'original_name');
        if ($mailboxes !== []) {
            $items = array_values(array_unique([...$items, ...DB::table('inbox_items')->whereIn('mail_account_id', $mailboxes)->pluck('id')->map(fn ($id) => (int) $id)->all()]));
        }
        $storageKeys = DB::table('inbox_items')->whereIn('id', $items)->whereNotNull('storage_key')->pluck('storage_key')->all();
        $originals = DB::table('inbox_items')->whereIn('id', $items)->whereNotNull('archive_kind')->whereNotNull('archive_path')->get(['archive_kind', 'archive_path'])->all();
        $findings = Schema::hasTable('archive_check_findings');
        if (Schema::hasColumn('inbox_items', 'thumbnail')) {
            $thumbnails = DB::table('inbox_items')->whereIn('id', $items)->whereNotNull('thumbnail')->pluck('thumbnail')->all();
        }
        DB::table('inbox_item_suggestions')->whereIn('inbox_item_id', $items)->delete();
        DB::table('inbox_item_external_suggestions')->whereIn('inbox_item_id', $items)->delete();
        DB::table('inbox_item_texts')->whereIn('inbox_item_id', $items)->delete();
        DB::table('inbox_items')->whereIn('duplicate_of_item_id', $items)->update(['duplicate_of_item_id' => null]);

        $rules = $scenario('classification_rules');
        DB::table('inbox_item_suggestions')->whereIn('rule_id', $rules)->update(['rule_id' => null]);
        DB::table('classification_rule_conditions')->whereIn('classification_rule_id', $rules)->delete();
        DB::table('classification_rules')->whereIn('id', $rules)->delete();

        $types = $scenario('document_types');
        $departments = $scenario('departments');
        $roles = DB::table('roles')->whereIn('id', $scenario('roles'))->where('is_system', false)->where('is_admin', false)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $groups = $scenario('document_groups');
        $names = $scenario('remembered_names');
        $documents = DB::table('documents')->whereIn('id', $scenario('documents'))
            ->orWhereIn('document_type_id', $types)->orWhereIn('department_id', $departments)->pluck('id')->all();
        $parties = $scenarioCounterparties(array_map('intval', $documents), $names);
        $filters = $scenario('document_filters');
        $bulk = Schema::hasTable('document_batches');
        $runUsers = DB::table('users')->whereIn('id', $scenario('users'))->where('email', 'like', 'scenario.%@example.test')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $batches = $bulk ? $scenarioBatches(array_map('intval', $documents), $runUsers) : [];
        $planned = ['documents' => count($documents), 'document types' => count($types), 'departments' => count($departments), 'incoming items' => count($items), 'rules' => count($rules), 'roles' => count($roles), 'document groups' => count($groups), 'remembered names' => count($names), 'counterparties' => count($parties), 'document filters' => count($filters), 'mailboxes' => count($mailboxes), 'bulk changes' => count($batches)];
        echo 'Scenario data to remove: '.implode(', ', array_map(fn ($k, $v) => "$k $v", array_keys($planned), $planned))."\n";

        if (array_sum($planned) > $maximum) {
            throw new RuntimeException('refusing to remove '.array_sum($planned)." records (more than $maximum)");
        }

        foreach (['documents' => $documents, 'document_types' => $types, 'departments' => $departments, 'inbox_items' => $items, 'classification_rules' => $rules, 'roles' => $roles, 'document_groups' => $groups, 'counterparties' => $parties, 'document_filters' => $filters, 'mail_accounts' => $mailboxes, ...($bulk ? ['document_batches' => $batches] : [])] as $table => $ids) {
            if (DB::table($table)->whereIn('id', $ids)->where('created_at', '<', $since)->exists()) {
                throw new RuntimeException("refusing to remove $table created before the run started");
            }
        }
        if ($bulk && DB::table('document_batch_items')->whereIn('document_id', $documents)->whereNotIn('document_batch_id', $batches)->exists()) {
            throw new RuntimeException('refusing to remove documents of a bulk change that stays');
        }

        DB::table('document_filters')->whereIn('id', $filters)->delete();
        DB::table('inbox_items')->whereIn('document_id', $documents)->whereNotIn('id', $items)->update(['document_id' => null]);
        if ($findings) {
            DB::table('archive_check_findings')->whereIn('inbox_item_id', $items)->delete();
        }
        DB::table('inbox_items')->whereIn('id', $items)->delete();
        $records = 0;
        if ($mail) {
            $records = DB::table('mail_messages')->whereIn('mail_account_id', $mailboxes)->delete();
            DB::table('mail_accounts')->whereIn('id', $mailboxes)->delete();
        }
        $batchItems = 0;
        if ($bulk) {
            $batchItems = DB::table('document_batch_items')->whereIn('document_batch_id', $batches)->delete();
            DB::table('document_batches')->whereIn('id', $batches)->whereNotNull('undo_of')->delete();
            DB::table('document_batches')->whereIn('id', $batches)->delete();
        }

        $files = DB::table('document_files')->whereIn('document_id', $documents)->pluck('id');
        $storageKeys = [...$storageKeys, ...DB::table('document_files')->whereIn('id', $files)->pluck('storage_key')->all()];
        if (Schema::hasColumn('document_files', 'thumbnail')) {
            $thumbnails = [...$thumbnails, ...DB::table('document_files')->whereIn('id', $files)->whereNotNull('thumbnail')->pluck('thumbnail')->all()];
        }
        DB::table('document_file_texts')->whereIn('document_file_id', $files)->delete();
        if ($findings) {
            DB::table('archive_check_findings')->whereIn('document_file_id', $files)->delete();
        }
        DB::table('document_files')->whereIn('id', $files)->delete();
        $instances = DB::table('approval_instances')->whereIn('document_id', $documents)->orWhereIn('department_id', $departments)->pluck('id');
        $steps = DB::table('approval_steps')->whereIn('approval_instance_id', $instances)->pluck('id');
        DB::table('approval_step_approvers')->whereIn('approval_step_id', $steps)->delete();
        DB::table('approval_steps')->whereIn('id', $steps)->delete();
        DB::table('approval_instances')->whereIn('id', $instances)->delete();
        DB::table('idempotency_keys')->whereIn('document_id', $documents)->delete();
        DB::table('documents')->whereIn('id', $documents)->delete();
        DB::table('remembered_names')->whereIn('id', $names)->delete();
        DB::table('counterparties')->whereIn('id', $parties)->whereNotNull('merged_into_id')->delete();
        DB::table('counterparties')->whereIn('id', $parties)->delete();

        DB::table('inbox_item_suggestions')->whereIn('document_type_id', $types)->orWhereIn('department_id', $departments)->delete();
        DB::table('inbox_item_external_suggestions')->whereIn('document_type_id', $types)->orWhereIn('department_id', $departments)->delete();
        DB::table('classification_rules')->whereIn('document_type_id', $types)->orWhereIn('department_id', $departments)->get(['id'])
            ->each(function (object $rule) {
                DB::table('classification_rule_conditions')->where('classification_rule_id', $rule->id)->delete();
                DB::table('classification_rules')->where('id', $rule->id)->delete();
            });
        DB::table('field_extraction_rules')->whereIn('document_type_id', $types)->delete();
        DB::table('document_type_fields')->whereIn('document_type_id', $types)->delete();
        DB::table('document_types')->whereIn('id', $types)->delete();
        $levels = DB::table('workflow_levels')->whereIn('department_id', $departments)->pluck('id');
        DB::table('workflow_level_approvers')->whereIn('workflow_level_id', $levels)->delete();
        DB::table('workflow_levels')->whereIn('id', $levels)->delete();
        DB::table('departments')->whereIn('id', $departments)->delete();

        $standard = DB::table('roles')->where('is_default', true)->orderBy('id')->value('id');
        if ($roles !== [] && $standard === null) {
            throw new RuntimeException('no default role, scenario roles cannot be emptied');
        }
        DB::table('users')->whereIn('role_id', $roles)->update(['role_id' => $standard]);
        DB::table('role_document_types')->whereIn('role_id', $roles)->delete();
        DB::table('roles')->whereIn('id', $roles)->delete();
        DB::table('document_types')->whereIn('group_id', $groups)->update(['group_id' => null]);
        DB::table('document_groups')->whereIn('id', $groups)->delete();

        $modules = $scenario('modules', 'slug');
        $clients = DB::table('api_clients')->whereIn('module_id', $modules)->pluck('id');
        DB::table('inbox_item_external_suggestions')->whereIn('api_client_id', $clients)->delete();
        DB::table('api_clients')->whereIn('id', $clients)->update(['module_id' => null, 'revoked_at' => Carbon::now()]);
        DB::table('webhook_deliveries')->whereIn('module_id', $modules)->delete();
        $moduleSlugs = DB::table('modules')->whereIn('id', $modules)->pluck('slug')->all();
        DB::table('modules')->whereIn('id', $modules)->delete();

        $users = DB::table('users')->whereIn('id', $scenario('users'))->where('email', 'like', 'scenario.%@example.test')->where('active', true)->pluck('id');
        DB::table('users')->whereIn('id', $users)->update(['active' => false, 'deactivated_at' => Carbon::now()]);
        DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $users)->delete();
        $counts = [...array_diff_key($planned, ['bulk changes' => true]), 'mail records' => $records, 'modules' => count($modules), 'bulk changes' => count($batches), 'bulk change items' => $batchItems, 'deactivated scenario users' => count($users)];
    });
} catch (RuntimeException $e) {
    echo 'Scenario cleanup stopped, nothing removed: '.$e->getMessage()."\n";
    exit(1);
}

$used = DB::table('document_files')->pluck('storage_key')->merge(DB::table('inbox_items')->whereNotNull('storage_key')->pluck('storage_key'))->all();
$disk = Storage::disk('documents');
$removedFiles = 0;
foreach (array_unique(array_diff($storageKeys, $used)) as $key) {
    if ($disk->exists($key)) {
        $disk->delete($key);
        $removedFiles++;
    }
}

$thumbnailDisk = Storage::disk((string) config('contexico.thumbnails.disk'));
foreach (array_unique($thumbnails) as $path) {
    if ($thumbnailDisk->exists($path)) {
        $thumbnailDisk->delete($path);
        $removedFiles++;
    }
}

$inbox = (string) config('contexico.inbox.path');
$removedOriginals = 0;
if ($inbox !== '' && str_contains($inbox, 'scenario-inbox')) {
    $config = app(InboxConfig::class);
    $roots = [InboxItem::ARCHIVE_PROCESSED => $config->processedPath(), InboxItem::ARCHIVE_REJECTED => $config->rejectedPath()];
    foreach ($originals as $original) {
        $root = $roots[$original->archive_kind] ?? '';
        $realRoot = str_contains($root, 'scenario-inbox') ? realpath($root) : false;
        $path = $realRoot === false ? false : realpath($root.'/'.$original->archive_path);
        if ($realRoot === false || $path === false || ! str_starts_with($path, $realRoot.'/') || ! is_file($path)) {
            continue;
        }
        unlink($path);
        $removedOriginals++;
        $directory = dirname($path);
        while (str_starts_with($directory, $realRoot.'/') && @rmdir($directory)) {
            $directory = dirname($directory);
        }
    }
}

if ($modulesPath !== '' && str_contains($modulesPath, 'scenario-modules')) {
    foreach ($moduleSlugs as $slug) {
        File::deleteDirectory($modulesPath.'/'.$slug);
    }
}

echo 'Scenario data removed: '.implode(', ', array_map(fn ($k, $v) => "$k $v", array_keys($counts), $counts)).", stored files $removedFiles, originals $removedOriginals\n";
