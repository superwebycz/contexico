<?php

// Keeps the language of the account the visible scenarios and the screenshots log in with (SCENARIO_EMAIL), the
// default language of the instance (milestone 21, part D1) and the number of attachment workers of Settings → Startup
// services (milestone 28; the scenarios of file 39 switch it) as they were before the run.
// Usage: php scripts/scenario-locale.php save|force|restore
//   save     stores the id and e-mail of the SCENARIO_EMAIL account, its users.locale, the state of the default_locale
//            setting (whether the row exists and its value) and the number of attachment workers ("auto" or 1 to 4,
//            StartupServices::extractionWorkers) with the time, only when the state file does not exist:
//            after an interrupted run the original values are never replaced by the forced ones (an older file is
//            reported with its age and kept).
//   force    sets the saved account to cs for the run only when it has another own choice; without a choice (null) it
//            stays as it is, the cookie cs of the scenarios keeps it Czech. The default language is never forced.
//   restore  puts back the language of the saved account (by id, null too), the default_locale row (no row = null)
//            and the number of attachment workers through the services of the screen (UserAccounts::setLocale,
//            AppSettings::set, StartupServices::setExtractionWorkers; a change of a setting is audited with the saved
//            account as the actor), each only when it differs, then deletes the state file. A state file saved before
//            0.28 has no number of attachment workers; it is still read and that setting is left as it is.
//            Without a state file it does nothing, so it can run any number of times.
// The state file is storage/e2e/scenario-locale.json, or SCENARIO_LOCALE_STATE (a path relative to the project or
// absolute). Exit code 0 = done, 1 = refused or failed (the message says why), 2 = unknown command.

use App\Documents\DocumentBatchSettings;
use App\Models\User;
use App\Settings\AppSettings;
use App\Settings\Locales;
use App\System\ArchiveCheckSettings;
use App\System\StartupServices;
use App\System\WorkerCount;
use App\Users\UserAccounts;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$command = $argv[1] ?? '';
if (! in_array($command, ['save', 'force', 'restore'], true)) {
    fwrite(STDERR, "Usage: php scripts/scenario-locale.php save|force|restore\n");
    exit(2);
}

$configured = Env::get('SCENARIO_LOCALE_STATE');
$file = is_string($configured) && trim($configured) !== '' ? trim($configured) : 'storage/e2e/scenario-locale.json';
$path = str_starts_with($file, '/') ? $file : base_path($file);

/**
 * The stored default_locale row as it is (null = no row), never the effective language.
 *
 * @return array{exists: bool, value: mixed}
 */
function storedDefaultLocale(): array
{
    $row = DB::table('settings')->where('key', AppSettings::DEFAULT_LOCALE)->first(['value']);

    return ['exists' => $row !== null, 'value' => $row === null || $row->value === null ? null : json_decode((string) $row->value, true)];
}

/**
 * @param  array{exists: bool, value: mixed}  $row
 */
function describeRow(array $row): string
{
    return $row['exists'] ? 'row '.json_encode($row['value']) : 'no row';
}

function describeLocale(mixed $locale): string
{
    return $locale === null ? 'null' : (string) json_encode($locale);
}

/**
 * The number of attachment workers as it is stored: "auto" or 1 to 4.
 */
function describeWorkers(string|int $workers): string
{
    return (string) json_encode($workers);
}

/**
 * Whether a saved number of attachment workers can be stored again: "auto" or a whole number 1 to 4.
 */
function validWorkers(mixed $workers): bool
{
    return $workers === StartupServices::AUTOMATIC || (is_int($workers) && $workers >= 1 && $workers <= WorkerCount::MAX);
}

/**
 * The keys of the three rows of the nightly archive check (milestone 29) with their default, which the setter stores
 * as no row.
 *
 * @return array<string, bool|string>
 */
function archiveCheckDefaults(): array
{
    return [ArchiveCheckSettings::ENABLED => true, ArchiveCheckSettings::TIME => ArchiveCheckSettings::DEFAULT_TIME, ArchiveCheckSettings::LIMIT_GB => ArchiveCheckSettings::AUTOMATIC];
}

/**
 * The stored rows of the nightly archive check as they are (whether each row exists and its value), never the
 * effective values.
 *
 * @return array<string, array{exists: bool, value: mixed}>
 */
function storedArchiveCheck(): array
{
    $rows = DB::table('settings')->whereIn('key', array_keys(archiveCheckDefaults()))->get(['key', 'value'])->keyBy('key');
    $stored = [];
    foreach (array_keys(archiveCheckDefaults()) as $key) {
        $row = $rows->get($key);
        $stored[$key] = ['exists' => $row !== null, 'value' => $row === null || $row->value === null ? null : json_decode((string) $row->value, true)];
    }

    return $stored;
}

/**
 * Whether a saved state of the nightly archive check names exactly its three rows, each with exists and value.
 */
function validArchiveCheck(mixed $saved): bool
{
    $expected = array_keys(archiveCheckDefaults());
    $keys = is_array($saved) ? array_keys($saved) : [];
    sort($expected);
    sort($keys);
    if (! is_array($saved) || $keys !== $expected) {
        return false;
    }
    foreach ($saved as $row) {
        if (! is_array($row) || ! is_bool($row['exists'] ?? null) || ! array_key_exists('value', $row)) {
            return false;
        }
    }

    return true;
}

/**
 * Whether a saved value of a row of the nightly archive check can be stored again through ArchiveCheckSettings.
 */
function validArchiveValue(string $key, mixed $value): bool
{
    return match ($key) {
        ArchiveCheckSettings::ENABLED => is_bool($value),
        ArchiveCheckSettings::TIME => is_string($value) && preg_match(ArchiveCheckSettings::TIME_PATTERN, $value) === 1,
        default => $value === ArchiveCheckSettings::AUTOMATIC || (is_int($value) && $value >= 1 && $value <= ArchiveCheckSettings::MAX_GB),
    };
}

/**
 * @param  array<string, array{exists: bool, value: mixed}>  $rows
 */
function describeArchiveCheck(array $rows): string
{
    return 'nightly archive check ('.implode(', ', array_map(fn (string $key, array $row) => substr($key, strlen('archive_check.')).' '.describeRow($row), array_keys($rows), $rows)).')';
}

/**
 * The stored row of the limit of the bulk changes (milestone 31) as it is (whether the row exists and its value), never
 * the limit in effect.
 *
 * @return array{exists: bool, value: mixed}
 */
function storedBatchLimit(): array
{
    $row = DB::table('settings')->where('key', DocumentBatchSettings::LIMIT)->first(['value']);

    return ['exists' => $row !== null, 'value' => $row === null || $row->value === null ? null : json_decode((string) $row->value, true)];
}

/**
 * Whether a saved state of the limit of the bulk changes has exists and value.
 */
function validBatchLimitRow(mixed $saved): bool
{
    return is_array($saved) && is_bool($saved['exists'] ?? null) && array_key_exists('value', $saved);
}

/**
 * Whether a saved limit of the bulk changes can be stored again through DocumentBatchSettings: a whole number from 1
 * to DocumentBatchSettings::MAX_LIMIT.
 */
function validBatchLimit(mixed $value): bool
{
    return is_int($value) && $value >= 1 && $value <= DocumentBatchSettings::MAX_LIMIT;
}

/**
 * @param  array{exists: bool, value: mixed}  $row
 */
function describeBatchLimit(array $row): string
{
    return 'bulk change limit '.describeRow($row);
}

function describeAge(int $seconds): string
{
    $minutes = intdiv(max(0, $seconds), 60);

    return match (true) {
        $minutes < 60 => "$minutes min",
        $minutes < 1440 => intdiv($minutes, 60).' h '.($minutes % 60).' min',
        default => intdiv($minutes, 1440).' d '.intdiv($minutes % 1440, 60).' h',
    };
}

/**
 * The saved state, or null when the file does not exist; an unreadable file stops the script (it is kept for a look).
 *
 * @return array{user_id: int, email: string, locale: mixed, default_locale: array{exists: bool, value: mixed}, extraction_workers?: 'auto'|int, archive_check?: array<string, array{exists: bool, value: mixed}>, saved_at: string}|null
 */
function savedState(string $path): ?array
{
    if (! is_file($path)) {
        return null;
    }
    $state = json_decode((string) file_get_contents($path), true);
    if (! is_array($state) || ! is_int($state['user_id'] ?? null) || ! is_string($state['email'] ?? null) || ! array_key_exists('locale', $state)
        || ! is_array($state['default_locale'] ?? null) || ! is_bool($state['default_locale']['exists'] ?? null) || ! array_key_exists('value', $state['default_locale'])
        || (array_key_exists('extraction_workers', $state) && ! validWorkers($state['extraction_workers']))
        || (array_key_exists('archive_check', $state) && ! validArchiveCheck($state['archive_check']))
        || (array_key_exists('document_batches_limit', $state) && ! validBatchLimitRow($state['document_batches_limit']))) {
        echo "The scenario locale state $path cannot be read; nothing changed. Look at it, put the values back by hand and delete it.\n";
        exit(1);
    }

    return [
        'user_id' => $state['user_id'], 'email' => $state['email'], 'locale' => $state['locale'],
        'default_locale' => ['exists' => $state['default_locale']['exists'], 'value' => $state['default_locale']['value']],
        ...(array_key_exists('extraction_workers', $state) ? ['extraction_workers' => $state['extraction_workers']] : []),
        ...(array_key_exists('archive_check', $state) ? ['archive_check' => $state['archive_check']] : []),
        ...(array_key_exists('document_batches_limit', $state) ? ['document_batches_limit' => ['exists' => $state['document_batches_limit']['exists'], 'value' => $state['document_batches_limit']['value']]] : []),
        'saved_at' => is_string($state['saved_at'] ?? null) ? $state['saved_at'] : '',
    ];
}

/**
 * @param  array{user_id: int, email: string, locale: mixed, default_locale: array{exists: bool, value: mixed}, extraction_workers?: 'auto'|int, archive_check?: array<string, array{exists: bool, value: mixed}>, saved_at: string}  $state
 */
function describeState(array $state): string
{
    return "account #{$state['user_id']} {$state['email']} (users.locale ".describeLocale($state['locale']).'), default_locale '.describeRow($state['default_locale'])
        .(isset($state['extraction_workers']) ? ', attachment workers '.describeWorkers($state['extraction_workers']) : '')
        .(isset($state['archive_check']) ? ', '.describeArchiveCheck($state['archive_check']) : '')
        .(isset($state['document_batches_limit']) ? ', '.describeBatchLimit($state['document_batches_limit']) : '');
}

/**
 * When the state was saved: its own time, else the time of the file.
 *
 * @param  array{saved_at: string}  $state
 */
function savedAt(array $state, string $path): Carbon
{
    try {
        return Carbon::parse($state['saved_at'] !== '' ? $state['saved_at'] : '@'.(int) filemtime($path));
    } catch (Throwable) {
        return Carbon::createFromTimestamp((int) filemtime($path));
    }
}

function scenarioAccount(): User
{
    $email = Env::get('SCENARIO_EMAIL');
    if (! is_string($email) || trim($email) === '') {
        echo "SCENARIO_EMAIL (.env.scenarios) is not set; nothing changed.\n";
        exit(1);
    }
    $user = User::query()->where('email', trim($email))->first();
    if (! $user instanceof User) {
        echo 'There is no account with SCENARIO_EMAIL '.trim($email)."; nothing changed.\n";
        exit(1);
    }

    return $user;
}

$state = savedState($path);

if ($command === 'save') {
    $account = scenarioAccount();
    if ($state !== null) {
        $savedAt = savedAt($state, $path);
        $older = "an older scenario locale state from {$savedAt->toIso8601String()} (".describeAge((int) $savedAt->diffInSeconds(Carbon::now(), true)).' old)';
        if (strcasecmp($state['email'], (string) $account->email) !== 0 || $state['user_id'] !== $account->id) {
            echo ucfirst($older).' belongs to '.describeState($state).", not to SCENARIO_EMAIL {$account->email}; nothing changed. Run php scripts/scenario-locale.php restore first.\n";
            exit(1);
        }
        echo "WARNING: $older was found and kept, not overwritten: ".describeState($state).". These values are restored after this run.\n";
        exit(0);
    }

    $saved = [
        'user_id' => $account->id, 'email' => (string) $account->email, 'locale' => $account->getRawOriginal('locale'), 'default_locale' => storedDefaultLocale(),
        'extraction_workers' => app(StartupServices::class)->extractionWorkers(), 'archive_check' => storedArchiveCheck(), 'document_batches_limit' => storedBatchLimit(),
        'saved_at' => Carbon::now()->toIso8601String(),
    ];
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0775, true);
    }
    $handle = @fopen($path, 'x');
    if ($handle === false) {
        echo "The scenario locale state $path could not be created; nothing changed.\n";
        exit(1);
    }
    fwrite($handle, json_encode($saved, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    fclose($handle);
    echo "Scenario locale state saved at {$saved['saved_at']}: ".describeState($saved).".\n";
    exit(0);
}

if ($command === 'force') {
    if ($state === null) {
        echo "No saved scenario locale state; nothing changed. Run php scripts/scenario-locale.php save first.\n";
        exit(1);
    }
    $account = User::query()->find($state['user_id']);
    if (! $account instanceof User) {
        echo "The saved account #{$state['user_id']} {$state['email']} does not exist; nothing changed.\n";
        exit(1);
    }
    $own = $account->getRawOriginal('locale');
    if ($own === null || $own === 'cs') {
        echo "Account #{$account->id} {$account->email}: own language ".describeLocale($own).' kept'.($own === null ? ' (the cookie cs keeps it Czech)' : '').'; the default language is not forced ('.describeRow(storedDefaultLocale()).").\n";
        exit(0);
    }
    app(UserAccounts::class)->setLocale($account, 'cs');
    echo "Account #{$account->id} {$account->email}: own language ".describeLocale($own).' set to "cs" for the run; the default language is not forced ('.describeRow(storedDefaultLocale()).").\n";
    exit(0);
}

if ($state === null) {
    echo "No saved scenario locale state; nothing to restore.\n";
    exit(0);
}

$failed = false;
$account = User::query()->find($state['user_id']);
if (! $account instanceof User) {
    echo "The saved account #{$state['user_id']} {$state['email']} does not exist; its language cannot be restored.\n";
    $failed = true;
} else {
    $current = $account->getRawOriginal('locale');
    $target = Locales::supported($state['locale']);
    if ($target !== $state['locale']) {
        echo 'WARNING: the saved users.locale '.describeLocale($state['locale'])." is not a supported language; the account gets null, which is read the same way.\n";
    }
    if ($current === $target) {
        echo "Account #{$account->id} {$account->email}: users.locale ".describeLocale($current)." unchanged.\n";
    } else {
        app(UserAccounts::class)->setLocale($account, $target);
        echo "Account #{$account->id} {$account->email}: users.locale ".describeLocale($current).' restored to '.describeLocale($target).".\n";
    }
}

$current = storedDefaultLocale();
$saved = $state['default_locale'];
if ($current === $saved) {
    echo 'default_locale: '.describeRow($current)." unchanged.\n";
} else {
    $target = $saved['exists'] ? Locales::supported($saved['value']) : null;
    if ($saved['exists'] && $target === null) {
        echo 'WARNING: the saved default_locale '.describeRow($saved)." is not a supported language and cannot be stored again; the row is removed, which is read the same way.\n";
    }
    $request = Request::create('/api/admin/settings', 'PUT', server: ['REMOTE_ADDR' => '127.0.0.1']);
    $request->setUserResolver(fn () => $account);
    app(AppSettings::class)->set($request, $account, AppSettings::DEFAULT_LOCALE, $target);
    $after = storedDefaultLocale();
    echo 'default_locale: '.describeRow($current).($after === $current ? ' left as it is' : ' restored to '.describeRow($after).' (audited as settings.updated by '.($account instanceof User ? "account #{$account->id} {$account->email}" : 'nobody').')').".\n";
}

$services = app(StartupServices::class);
$workers = $services->extractionWorkers();
if (! isset($state['extraction_workers'])) {
    echo 'Attachment workers: '.describeWorkers($workers)." left as it is (the state was saved before 0.28 and has no number of attachment workers).\n";
} elseif ($workers === $state['extraction_workers']) {
    echo 'Attachment workers: '.describeWorkers($workers)." unchanged.\n";
} elseif (! $account instanceof User) {
    echo 'Attachment workers: '.describeWorkers($workers).' cannot be restored to '.describeWorkers($state['extraction_workers'])." without the saved account; choose it in Settings → Startup services.\n";
    $failed = true;
} else {
    $request = Request::create('/api/admin/services/queue', 'PUT', server: ['REMOTE_ADDR' => '127.0.0.1']);
    $request->setUserResolver(fn () => $account);
    $services->setExtractionWorkers($request, $account, $state['extraction_workers']);
    echo 'Attachment workers: '.describeWorkers($workers).' restored to '.describeWorkers($services->extractionWorkers())." (audited as settings.updated by account #{$account->id} {$account->email}).\n";
}

if (! isset($state['archive_check'])) {
    echo ucfirst(describeArchiveCheck(storedArchiveCheck()))." left as it is (the state was saved before 0.29 and has no settings of the nightly archive check).\n";
} else {
    $effective = [ArchiveCheckSettings::ENABLED => 'enabled', ArchiveCheckSettings::TIME => 'time', ArchiveCheckSettings::LIMIT_GB => 'limit'];
    foreach (archiveCheckDefaults() as $key => $default) {
        $current = storedArchiveCheck()[$key];
        $saved = $state['archive_check'][$key];
        if ($current === $saved) {
            echo "$key: ".describeRow($current)." unchanged.\n";

            continue;
        }
        if (! $account instanceof User) {
            echo "$key: ".describeRow($current).' cannot be restored to '.describeRow($saved)." without the saved account; set it in Settings → Nightly archive check.\n";
            $failed = true;

            continue;
        }
        $target = $saved['exists'] ? $saved['value'] : $default;
        if (! validArchiveValue($key, $target)) {
            echo "WARNING: the saved $key ".describeRow($saved)." cannot be stored again; the row is removed, which is read the same way.\n";
            $target = $default;
        }
        $archive = app(ArchiveCheckSettings::class);
        $before = $archive->values()[$effective[$key]];
        $request = Request::create('/api/admin/archive-check/settings', 'PUT', server: ['REMOTE_ADDR' => '127.0.0.1']);
        $request->setUserResolver(fn () => $account);
        match ($key) {
            ArchiveCheckSettings::ENABLED => $archive->setEnabled($request, $account, (bool) $target),
            ArchiveCheckSettings::TIME => $archive->setTime($request, $account, (string) $target),
            default => $archive->setLimit($request, $account, is_int($target) ? $target : ArchiveCheckSettings::AUTOMATIC),
        };
        $audited = $archive->values()[$effective[$key]] !== $before;
        echo "$key: ".describeRow($current).' restored to '.describeRow(storedArchiveCheck()[$key]).($audited ? " (audited as settings.updated by account #{$account->id} {$account->email})" : ' (the same effective value, not audited)').".\n";
    }
}

$limitKey = DocumentBatchSettings::LIMIT;
$current = storedBatchLimit();
if (! isset($state['document_batches_limit'])) {
    echo ucfirst(describeBatchLimit($current))." left as it is (the state was saved before 0.31 and has no limit of the bulk changes).\n";
} elseif ($current === $state['document_batches_limit']) {
    echo "$limitKey: ".describeRow($current)." unchanged.\n";
} elseif (! $account instanceof User) {
    echo "$limitKey: ".describeRow($current).' cannot be restored to '.describeRow($state['document_batches_limit'])." without the saved account; set it in Settings → Bulk changes.\n";
    $failed = true;
} else {
    $saved = $state['document_batches_limit'];
    $target = $saved['exists'] ? $saved['value'] : DocumentBatchSettings::DEFAULT_LIMIT;
    if (! validBatchLimit($target)) {
        echo "WARNING: the saved $limitKey ".describeRow($saved)." cannot be stored again; the row is removed, which is read the same way.\n";
        $target = DocumentBatchSettings::DEFAULT_LIMIT;
    }
    $batchSettings = app(DocumentBatchSettings::class);
    $before = $batchSettings->limit();
    $request = Request::create('/api/admin/document-batches/settings', 'PUT', server: ['REMOTE_ADDR' => '127.0.0.1']);
    $request->setUserResolver(fn () => $account);
    $batchSettings->setLimit($request, $account, (int) $target);
    $audited = $batchSettings->limit() !== $before;
    echo "$limitKey: ".describeRow($current).' restored to '.describeRow(storedBatchLimit()).($audited ? " (audited as settings.updated by account #{$account->id} {$account->email})" : ' (the same effective value, not audited)').".\n";
}

unlink($path);
echo "Scenario locale state from {$state['saved_at']} restored and removed.\n";
exit($failed ? 1 : 0);
