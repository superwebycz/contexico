<?php

// The helper of the visible scenarios of file 40 (milestone 29, T15): it hides and restores the stored file of an
// attachment or an incoming item of the run and sets up the states the archive check reports, on the dev instance.
// Usage: php tests/scenarios/support/archive-files.php <command> <run> file|item <id>
//   hide            moves the stored file out of the storage root into storage/framework/testing/scenario-40/<key>
//   restore         moves it back into its place in the storage (never over a file that is there)
//   drop-thumbnail  deletes only the image of the thumbnail; the column of the attachment or item stays
//   stuck           sets the text to processing, started and changed two hours ago
// php tests/scenarios/support/archive-files.php thumbnails <run>
//   reads how many attachments and incoming items "Doplnit chybějící náhledy" would queue now, how many of them are
//   data of this run of file 40 and how many are data of people (people): data of no run of the scenarios listed in
//   storage/e2e/scenario-runs.txt, by the rule of scripts/scenario-cleanup.php (the run code and two digits in the
//   name, created after the start of that run); changes nothing.
// php tests/scenarios/support/archive-files.php restore-all
//   moves every hidden file back into its empty place in the storage (afterAll, or after a broken run).
// <run> is RUN of tests/scenarios/support.ts (MMDDhhmmss in UTC, the start of the run). An attachment or item is
// refused unless the name of its document or the name of the item carries the run code <run>40 and it was created
// after the start of the run; a stored file shared with a row that is not such data is refused too. The disks are
// those of scripts/scenario-cleanup.php. SCENARIO_ARCHIVE_HIDDEN (relative to the project or absolute) moves the folder
// of hidden files (tests); SCENARIO_RUN_TOKENS (a file path) replaces the list storage/e2e/scenario-runs.txt (tests).
// Prints one line of JSON; exit code 0 = done, 1 = refused or failed, 2 = unknown command.

namespace Tests\Scenarios\Support;

use App\Documents\Thumbnails;
use App\Enums\ExtractionStatus;
use App\Enums\InboxItemStatus;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

const FILE_CODE = '40';

const KEY_PATTERN = '#^[0-9a-f]{2}/[0-9a-f-]{36}$#';

const THUMBNAIL_PATTERN = '#^(files|inbox)/\d+\.png$#';

/**
 * Prints the answer as one line of JSON and ends the script with the exit code.
 *
 * @param  array<string, mixed>  $answer
 */
function answer(array $answer, int $code = 0): never
{
    echo json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit($code);
}

/**
 * Refuses the command; nothing has changed.
 */
function refuse(string $command, string $reason, int $code = 1): never
{
    answer(['ok' => false, 'command' => $command, 'error' => $reason], $code);
}

/**
 * The start of the run from its token (MMDDhhmmss in UTC): this year, or the last one when that lies in the future.
 */
function runStart(string $run): ?Carbon
{
    if (preg_match('/^\d{10}$/', $run) !== 1) {
        return null;
    }
    $now = Carbon::now('UTC');
    foreach ([$now->year, $now->year - 1] as $year) {
        $start = Carbon::createFromFormat('Y mdHis', $year.' '.$run, 'UTC');
        if ($start instanceof Carbon && $start->format('mdHis') === $run && $start->lessThanOrEqualTo($now->copy()->addHour())) {
            return $start;
        }
    }

    return null;
}

/**
 * Whether a name and a time belong to this run of file 40: the run code in the name, created after the run started.
 */
function ofThisRun(mixed $name, mixed $createdAt, string $run, Carbon $since): bool
{
    return is_string($name) && str_contains($name, $run.FILE_CODE) && is_string($createdAt) && Carbon::parse($createdAt, 'UTC')->greaterThanOrEqualTo($since);
}

/**
 * The attachment (document_files.id) or incoming item (inbox_items.id) of this run, or the reason it is refused.
 *
 * @return array{key: string|null, thumbnail: string|null}|string
 */
function subject(string $kind, int $id, string $run, Carbon $since): array|string
{
    if ($kind === 'file') {
        $row = DB::table('document_files')->join('documents', 'documents.id', '=', 'document_files.document_id')->where('document_files.id', $id)
            ->first(['document_files.storage_key', 'document_files.thumbnail', 'document_files.created_at', 'documents.name', 'documents.created_at as document_created_at']);
        if ($row === null) {
            return "attachment #$id does not exist";
        }
        if (! ofThisRun($row->name, $row->document_created_at, $run, $since) || ! ofThisRun($row->name, $row->created_at, $run, $since)) {
            return "attachment #$id does not belong to a document of this run of file ".FILE_CODE." (run code $run".FILE_CODE.' in the name, created after the start of the run)';
        }
    } else {
        $row = DB::table('inbox_items')->where('id', $id)->first(['storage_key', 'thumbnail', 'created_at', 'original_name']);
        if ($row === null) {
            return "incoming item #$id does not exist";
        }
        if (! ofThisRun($row->original_name, $row->created_at, $run, $since)) {
            return "incoming item #$id is not an item of this run of file ".FILE_CODE." (run code $run".FILE_CODE.' in the name, created after the start of the run)';
        }
    }

    return ['key' => is_string($row->storage_key) ? $row->storage_key : null, 'thumbnail' => is_string($row->thumbnail) ? $row->thumbnail : null];
}

/**
 * Null when every attachment and incoming item with the stored file is data of this run, otherwise the reason.
 */
function sharedOnlyWithThisRun(string $key, string $run, Carbon $since): ?string
{
    $files = DB::table('document_files')->join('documents', 'documents.id', '=', 'document_files.document_id')->where('document_files.storage_key', $key)
        ->get(['document_files.id', 'document_files.created_at', 'documents.name', 'documents.created_at as document_created_at']);
    foreach ($files as $file) {
        if (! ofThisRun($file->name, $file->document_created_at, $run, $since) || ! ofThisRun($file->name, $file->created_at, $run, $since)) {
            return "the stored file is shared with attachment #{$file->id}, which is not data of this run";
        }
    }
    foreach (DB::table('inbox_items')->where('storage_key', $key)->get(['id', 'original_name', 'created_at']) as $item) {
        if (! ofThisRun($item->original_name, $item->created_at, $run, $since)) {
            return "the stored file is shared with incoming item #{$item->id}, which is not data of this run";
        }
    }

    return null;
}

/**
 * The folder of hidden files, outside the storage root.
 */
function hiddenRoot(): string
{
    $configured = Env::get('SCENARIO_ARCHIVE_HIDDEN');
    $folder = is_string($configured) && trim($configured) !== '' ? rtrim(trim($configured), '/') : 'storage/framework/testing/scenario-'.FILE_CODE;

    return str_starts_with($folder, '/') ? $folder : base_path($folder);
}

/**
 * The disk of the stored files (the one of scripts/scenario-cleanup.php) and its root, refused when the folder of
 * hidden files lies inside it (the archive check would list the hidden files).
 *
 * @return array{0: Filesystem, 1: string}
 */
function documentsDisk(string $command): array
{
    $disk = Storage::disk('documents');
    $root = rtrim($disk->path(''), '/');
    $hidden = hiddenRoot();
    if ($root === '' || $hidden === $root || str_starts_with($hidden.'/', $root.'/')) {
        refuse($command, 'the folder of hidden files must lie outside the storage root');
    }

    return [$disk, $root];
}

/**
 * Moves a file, also to another file system (copy, compare, remove); the target never exists before.
 */
function move(string $from, string $to): void
{
    $folder = dirname($to);
    if (! is_dir($folder) && ! @mkdir($folder, 0775, true) && ! is_dir($folder)) {
        throw new RuntimeException('the folder for the file cannot be created');
    }
    if (@rename($from, $to)) {
        return;
    }
    if (! @copy($from, $to) || hash_file('sha256', $from) !== hash_file('sha256', $to)) {
        @unlink($to);
        throw new RuntimeException('the file cannot be moved');
    }
    unlink($from);
}

/**
 * Removes the empty folders above a hidden file, up to the folder of hidden files.
 */
function removeEmptyFolders(string $folder): void
{
    $root = hiddenRoot();
    while (str_starts_with($folder, $root.'/') && @rmdir($folder)) {
        $folder = dirname($folder);
    }
}

$arguments = array_values(array_map(fn (mixed $argument) => is_scalar($argument) ? (string) $argument : '', (array) ($_SERVER['argv'] ?? [])));
$command = $arguments[1] ?? '';
$usage = 'Usage: php tests/scenarios/support/archive-files.php hide|restore|drop-thumbnail|stuck <run> file|item <id> | thumbnails <run> | restore-all';

if ($command === 'restore-all') {
    [$disk] = documentsDisk($command);
    $root = hiddenRoot();
    $restored = 0;
    $left = [];
    if (is_dir($root)) {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isFile()) {
                continue;
            }
            $key = substr($file->getPathname(), strlen($root) + 1);
            $known = preg_match(KEY_PATTERN, $key) === 1
                && (DB::table('document_files')->where('storage_key', $key)->exists() || DB::table('inbox_items')->where('storage_key', $key)->exists());
            if (! $known || is_file($disk->path($key))) {
                $left[] = $key;

                continue;
            }
            move($file->getPathname(), $disk->path($key));
            removeEmptyFolders(dirname($file->getPathname()));
            $restored++;
        }
    }
    answer(['ok' => true, 'command' => $command, 'restored' => $restored, 'left' => count($left)]);
}

if (! in_array($command, ['hide', 'restore', 'drop-thumbnail', 'stuck', 'thumbnails'], true)) {
    fwrite(STDERR, $usage."\n");
    refuse($command, 'unknown command', 2);
}

$run = $arguments[2] ?? '';
$since = runStart($run);
if ($since === null) {
    refuse($command, "\"$run\" is not the token RUN of a run (MMDDhhmmss in UTC, not in the future)", 2);
}

if ($command === 'thumbnails') {
    if (! Thumbnails::enabled()) {
        answer(['ok' => true, 'command' => $command, 'enabled' => false, 'total' => 0, 'run' => 0, 'other' => 0, 'people' => 0]);
    }
    $configured = Env::get('SCENARIO_RUN_TOKENS');
    $tokensFile = is_string($configured) && trim($configured) !== '' ? trim($configured) : base_path('storage/e2e/scenario-runs.txt');
    $lines = is_file($tokensFile) ? file($tokensFile) : false;
    $tokens = array_values(array_filter(array_map('trim', $lines === false ? [] : $lines), fn (string $token) => preg_match('/^\d{8,}$/', $token) === 1));
    $ofScenarios = fn (mixed $name, mixed $createdAt): bool => is_string($name) && is_string($createdAt) && array_filter($tokens, function (string $token) use ($name, $createdAt) {
        $start = runStart($token);

        return $start !== null && preg_match('/'.$token.'\d{2}/', $name) === 1 && Carbon::parse($createdAt, 'UTC')->greaterThanOrEqualTo($start);
    }) !== [];
    $thumbnails = app(Thumbnails::class);
    $total = 0;
    $ofRun = 0;
    $people = 0;
    $files = DB::table('document_files')->join('documents', 'documents.id', '=', 'document_files.document_id')->whereNull('document_files.removed_at')
        ->whereIn('document_files.mime_type', Thumbnails::MIME_TYPES)->orderBy('document_files.id')
        ->select(['document_files.thumbnail', 'document_files.created_at', 'documents.name', 'documents.created_at as document_created_at'])->cursor();
    foreach ($files as $file) {
        if (! $thumbnails->exists(is_string($file->thumbnail) ? $file->thumbnail : null)) {
            $total++;
            $mine = ofThisRun($file->name, $file->document_created_at, $run, $since) && ofThisRun($file->name, $file->created_at, $run, $since);
            $ofRun += $mine ? 1 : 0;
            $people += ! $mine && ! $ofScenarios($file->name, $file->document_created_at) ? 1 : 0;
        }
    }
    $items = DB::table('inbox_items')->whereNotNull('storage_key')->whereIn('mime_type', Thumbnails::MIME_TYPES)->where('status', '!=', InboxItemStatus::Converted->value)
        ->orderBy('id')->select(['thumbnail', 'created_at', 'original_name'])->cursor();
    foreach ($items as $item) {
        if (! $thumbnails->exists(is_string($item->thumbnail) ? $item->thumbnail : null)) {
            $total++;
            $mine = ofThisRun($item->original_name, $item->created_at, $run, $since);
            $ofRun += $mine ? 1 : 0;
            $people += ! $mine && ! $ofScenarios($item->original_name, $item->created_at) ? 1 : 0;
        }
    }
    answer(['ok' => true, 'command' => $command, 'enabled' => true, 'total' => $total, 'run' => $ofRun, 'other' => $total - $ofRun, 'people' => $people]);
}

$kind = $arguments[3] ?? '';
$id = $arguments[4] ?? '';
if (! in_array($kind, ['file', 'item'], true) || preg_match('/^[1-9]\d*$/', $id) !== 1) {
    fwrite(STDERR, $usage."\n");
    refuse($command, 'name an attachment (file <id>) or an incoming item (item <id>)', 2);
}
$id = (int) $id;
$subject = subject($kind, $id, $run, $since);
if (is_string($subject)) {
    refuse($command, $subject);
}
$name = "$kind #$id";

try {
    if ($command === 'stuck') {
        $ago = Carbon::now()->subHours(2);
        [$table, $column] = $kind === 'file' ? ['document_file_texts', 'document_file_id'] : ['inbox_item_texts', 'inbox_item_id'];
        $changed = DB::table($table)->where($column, $id)->update(['status' => ExtractionStatus::Processing->value, 'started_at' => $ago, 'finished_at' => null, 'updated_at' => $ago]);
        if ($changed === 0) {
            refuse($command, "$name has no record of its text");
        }
        answer(['ok' => true, 'command' => $command, 'subject' => $name, 'stuck_since' => $ago->toIso8601String()]);
    }

    if ($command === 'drop-thumbnail') {
        $thumbnail = $subject['thumbnail'];
        if ($thumbnail === null || preg_match(THUMBNAIL_PATTERN, $thumbnail) !== 1) {
            refuse($command, "$name has no thumbnail");
        }
        $disk = Storage::disk((string) config('contexico.thumbnails.disk'));
        if (! $disk->exists($thumbnail)) {
            answer(['ok' => true, 'command' => $command, 'subject' => $name, 'dropped' => false, 'already' => true]);
        }
        $disk->delete($thumbnail);
        answer(['ok' => true, 'command' => $command, 'subject' => $name, 'dropped' => true]);
    }

    $key = $subject['key'];
    if ($key === null || preg_match(KEY_PATTERN, $key) !== 1) {
        refuse($command, "$name has no stored file of the usual form");
    }
    $shared = sharedOnlyWithThisRun($key, $run, $since);
    if ($shared !== null) {
        refuse($command, $shared);
    }
    [$disk] = documentsDisk($command);
    $stored = $disk->path($key);
    $hidden = hiddenRoot().'/'.$key;

    if ($command === 'hide') {
        if (is_file($hidden) && ! is_file($stored)) {
            answer(['ok' => true, 'command' => $command, 'subject' => $name, 'hidden' => false, 'already' => true]);
        }
        if (is_file($hidden)) {
            refuse($command, "a hidden copy of the file of $name exists and the stored file is in place too; look at them by hand");
        }
        if (! is_file($stored)) {
            refuse($command, "the stored file of $name is not in the storage");
        }
        move($stored, $hidden);
        answer(['ok' => true, 'command' => $command, 'subject' => $name, 'hidden' => true]);
    }

    if (! is_file($hidden)) {
        if (is_file($stored)) {
            answer(['ok' => true, 'command' => $command, 'subject' => $name, 'restored' => false, 'already' => true]);
        }
        refuse($command, "the file of $name is neither hidden nor in the storage");
    }
    if (is_file($stored)) {
        refuse($command, "the stored file of $name is in place; its hidden copy is kept");
    }
    move($hidden, $stored);
    removeEmptyFolders(dirname($hidden));
    answer(['ok' => true, 'command' => $command, 'subject' => $name, 'restored' => true]);
} catch (Throwable $exception) {
    refuse($command, "$name: ".$exception->getMessage());
}
