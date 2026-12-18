<?php

namespace Tests\Feature;

use App\Enums\InboxItemStatus;
use App\Models\ArchiveCheckFinding;
use App\Models\ArchiveCheckRun;
use App\Models\Document;
use App\Models\InboxItem;
use App\Storage\DocumentStorage;
use App\Storage\FilesystemDocumentStorage;
use App\Storage\ThumbnailStorage;
use App\System\ArchiveCheck;
use App\System\ArchiveKeys;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\BuildsArchive;
use Tests\Fakes\RecordingDocumentStorage;
use Tests\Fakes\ScriptedDocumentStorage;
use Tests\TestCase;

/**
 * Milestone 29, part B (T4, T5, T6): the archive check on the fake disks. Every kind of finding with its severity,
 * the owner of a shared key, removed attachments and items of every state as references, the rules of thumbnails and
 * of the originals of incoming items, the storage that cannot be reached, the order database → listing, the cursor
 * that never doubles a unit, the rotation of verified_at without updated_at, the cap of findings, the automatic
 * nightly amount and the runs kept.
 */
class ArchiveCheckTest extends TestCase
{
    use BuildsArchive, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.inbox.enabled' => false, 'contexico.thumbnails.enabled' => false]);
    }

    private function scripted(): ScriptedDocumentStorage
    {
        $storage = new ScriptedDocumentStorage(new FilesystemDocumentStorage(Storage::disk('documents')));
        $this->app->instance(DocumentStorage::class, $storage);

        return $storage;
    }

    public function test_a_healthy_archive_has_no_findings_and_stamps_verified_at_without_touching_updated_at(): void
    {
        $file = $this->attachment('first');
        $removed = $this->attachment('removed', ['removed_at' => Carbon::now()]);
        $item = $this->inboxItem('own file', ['status' => InboxItemStatus::Discarded->value]);
        $shared = (string) DB::table('document_files')->where('id', $file)->value('storage_key');
        $filed = $this->inboxItem(false, ['status' => InboxItemStatus::Converted->value, 'storage_key' => $shared, 'size_bytes' => 5, 'sha256' => hash('sha256', 'first')]);
        DB::table('document_files')->update(['updated_at' => '2026-01-01 10:00:00']);
        DB::table('inbox_items')->update(['updated_at' => '2026-01-01 10:00:00']);
        $recorder = new RecordingDocumentStorage(app(DocumentStorage::class));
        $this->app->instance(DocumentStorage::class, $recorder);

        $run = $this->runCheck();

        $this->assertSame([ArchiveCheckRun::DONE, ArchiveCheckRun::PHASE_DONE, []], [$run->status, $run->phase, $this->kinds($run)]);
        $this->assertSame([3, 5 + 7 + 8, 3, 0], [$run->files_done, $run->bytes_done, $run->files_total, $run->findings_stored]);
        $this->assertNotNull(DB::table('document_files')->where('id', $file)->value('verified_at'));
        $this->assertNotNull(DB::table('document_files')->where('id', $removed)->value('verified_at'), 'Removed attachments stay archived and are verified too.');
        $this->assertNotNull(DB::table('inbox_items')->where('id', $item)->value('verified_at'));
        $this->assertNull(DB::table('inbox_items')->where('id', $filed)->value('verified_at'), 'A shared key is verified once, by its attachment.');
        $this->assertSame(['2026-01-01 10:00:00'], DB::table('document_files')->pluck('updated_at')->merge(DB::table('inbox_items')->pluck('updated_at'))->unique()->values()->all(), 'verified_at never moves updated_at (the import reads it).');
        $this->assertSame([[], [], []], [$recorder->written, $recorder->deleted, $recorder->moved], 'The check only reads.');
    }

    public function test_every_kind_of_file_finding_has_its_severity_and_a_shared_key_is_reported_once(): void
    {
        $missing = $this->attachment('missing', stored: false);
        $resized = $this->attachment('twelve bytes', stored: 'longer content!');
        $changed = $this->attachment('same size', stored: 'SAME SIZE');
        $removed = $this->attachment('removed', ['removed_at' => Carbon::now()], stored: false);
        $discarded = $this->inboxItem(false, ['status' => InboxItemStatus::Discarded->value]);
        $importing = $this->inboxItem(false, ['status' => InboxItemStatus::Importing->value, 'imported_at' => null]);
        $sharedKey = $this->archiveKey();
        $sharedFile = $this->attachment('shared', stored: false, key: $sharedKey);
        $this->inboxItem(false, ['status' => InboxItemStatus::Converted->value, 'storage_key' => $sharedKey]);

        $run = $this->runCheck();

        $this->assertEqualsCanonicalizing([
            "file_hash/error/$changed/-/9/9",
            "file_missing/error/$missing/-/7/-",
            "file_missing/error/$removed/-/7/-",
            "file_missing/error/$sharedFile/-/6/-",
            "file_missing/error/-/$discarded/7/-",
            "file_missing/error/-/$importing/7/-",
            "file_size/error/$resized/-/12/15",
        ], $this->findingsOf($run), 'Removed attachments and items of every state are references; the shared key belongs to the attachment.');
        $this->assertSame(['file_hash' => ['error' => 1], 'file_missing' => ['error' => 5], 'file_size' => ['error' => 1]], $this->kinds($run));
        $this->assertSame(['error' => 7, 'warning' => 0, 'info' => 0], ArchiveCheck::totals($run->counts));
        $this->assertNull(DB::table('document_files')->where('id', $changed)->value('verified_at'), 'A different content clears verified_at: first again the next night.');
        $this->assertNull(DB::table('document_files')->where('id', $resized)->value('verified_at'), 'A file of another size is left to the light phase.');
    }

    public function test_orphans_older_than_an_hour_are_counted_with_their_bytes_anywhere_but_the_quarantine(): void
    {
        $this->attachment('kept');
        $disk = Storage::disk('documents');
        foreach (['ab/old-orphan' => 'orphan!', 'ab/young-orphan' => 'young', 'stray-in-root' => '12345', 'zz/foreign/deep' => '123', DocumentStorage::QUARANTINE.'/2026-11-25/cd/moved' => 'quarantined'] as $key => $content) {
            $disk->put($key, $content);
            $this->ageFile($key, $key === 'ab/young-orphan' ? 59 * 60 : 2 * 3600);
        }
        $listed = [];

        $check = app(ArchiveCheck::class);
        $run = $check->start(ArchiveCheckRun::LIGHT, 'terminal', 0);
        $this->assertNotNull($run);
        $check->advance($run, null, function (string $key, int $size, int $age) use (&$listed) {
            $listed[$key] = [$size, intdiv($age, 3600)];
        });
        $run->refresh();

        $this->assertSame(['orphan_files' => ['warning' => 3]], $this->kinds($run));
        $this->assertSame(7 + 5 + 3, $run->counts['orphan_bytes'] ?? null);
        ksort($listed);
        $this->assertSame(['ab/old-orphan' => [7, 2], 'stray-in-root' => [5, 2], 'zz/foreign/deep' => [3, 2]], $listed, 'Only the terminal gets the keys.');
        $this->assertSame(0, $run->findings_stored, 'Orphans are only counted.');
        $this->assertStringNotContainsString('old-orphan', (string) json_encode($run->counts), 'The counts carry no key.');
        $this->assertStringNotContainsString('stray', (string) json_encode($run->counts));
        $this->assertSame(0, $run->files_done, '--limit=0: no content verification.');
    }

    public function test_the_keys_of_a_subdirectory_come_from_the_database_before_its_listing(): void
    {
        $storage = $this->scripted();
        $this->attachment('present', key: $this->archiveKey('ab'));
        $log = &$storage->log;
        DB::listen(function (QueryExecuted $query) use (&$log) {
            if (str_contains($query->sql, 'document_files') && in_array('ab/', $query->bindings, true)) {
                $log[] = 'db:ab';
            }
        });
        $late = null;
        $storage->before = function (string $method, string $argument) use (&$late) {
            if ($method === 'keys' && $argument === 'ab' && $late === null) {
                $late = $this->attachment('written meanwhile', key: $this->archiveKey('ab'));
            }
        };

        $run = $this->runCheck(0);

        $this->assertLessThan(array_search('keys:ab', $storage->log, true), array_search('db:ab', $storage->log, true), 'Database first, then the listing.');
        $this->assertSame([], $this->kinds($run), 'A file and row written between the two are a young orphan, never a missing file.');
    }

    public function test_storage_the_check_cannot_reach_gives_one_summary_finding_instead_of_missing_files(): void
    {
        foreach (range(1, 3) as $file) {
            $this->attachment("file $file", stored: false);
        }
        $this->inboxItem(false);

        $run = $this->runCheck();

        $this->assertSame(['storage_unavailable' => ['error' => 4]], $this->kinds($run), 'An empty root while the database has keys: a disconnected disk.');
        $this->assertSame(['storage_unavailable/error/-/-/-/-'], $this->findingsOf($run));
        $this->assertContains(ArchiveCheck::SKIPPED_CONTENT, (array) ($run->counts['skipped'] ?? []));
        $this->assertSame(0, $run->files_done, 'No content verification of unreachable files.');

        DB::table('archive_check_runs')->delete();
        DB::table('document_files')->delete();
        DB::table('inbox_items')->delete();
        $this->assertSame([], $this->kinds($this->runCheck()), 'A new installation: an empty storage and no keys.');
    }

    public function test_a_subdirectory_that_cannot_be_listed_gives_one_summary_finding_and_the_check_goes_on(): void
    {
        $storage = $this->scripted();
        $this->attachment('hidden one', key: $this->archiveKey('ab'));
        $this->attachment('hidden two', stored: false, key: $this->archiveKey('ab'));
        Storage::disk('documents')->put('ab/orphan', 'x');
        $this->ageFile('ab/orphan', 7200);
        $lost = $this->attachment('lost', stored: false, key: $this->archiveKey('cd'));
        $storage->unlistable = ['ab'];

        $run = $this->runCheck(0);

        $this->assertSame(['file_missing' => ['error' => 1], 'storage_unavailable' => ['error' => 2]], $this->kinds($run));
        $this->assertEqualsCanonicalizing(["file_missing/error/$lost/-/4/-", 'storage_unavailable/error/-/-/-/-'], $this->findingsOf($run), 'Keys of ab are neither missing nor are its files orphans.');
    }

    public function test_keys_outside_the_form_are_checked_one_by_one_and_their_files_are_no_orphans(): void
    {
        $upper = 'AB/'.strtolower((string) Str::uuid());
        $this->attachment('upper case', key: $upper);
        $this->attachment('in the root', key: 'root-file');
        $gone = $this->attachment('gone', stored: false, key: 'áb/gone');
        $this->ageFile($upper, 7200);
        $this->ageFile('root-file', 7200);

        $run = $this->runCheck();

        $this->assertSame(["file_missing/error/$gone/-/4/-"], $this->findingsOf($run));
        $this->assertSame(['file_missing' => ['error' => 1]], $this->kinds($run), 'A referenced file outside the form is no orphan.');
    }

    public function test_thumbnails_lost_missing_and_orphan_images_follow_their_rules(): void
    {
        config(['contexico.thumbnails.enabled' => true]);
        $images = Storage::disk('thumbnails');
        $images->put('files/ok.png', 'png');
        $images->put('inbox/filed.png', 'png');
        $images->put('files/orphan.png', 'png');
        $this->attachment('a', ['mime_type' => 'application/pdf', 'thumbnail' => 'files/ok.png']);
        $lost = $this->attachment('b', ['mime_type' => 'application/pdf', 'thumbnail' => 'files/lost.png']);
        $this->attachment('c', ['mime_type' => 'application/pdf', 'thumbnail' => 'files/removed.png', 'removed_at' => Carbon::now()]);
        $this->attachment('d', ['mime_type' => 'image/png']);
        $this->attachment('e', ['mime_type' => 'text/csv']);
        $this->attachment('f', ['mime_type' => 'image/jpeg', 'removed_at' => Carbon::now()]);
        $item = $this->inboxItem('g', ['mime_type' => 'application/pdf', 'thumbnail' => 'inbox/lost.png']);
        $this->inboxItem('h', ['mime_type' => 'application/pdf', 'thumbnail' => 'inbox/filed.png', 'status' => InboxItemStatus::Converted->value]);
        $this->inboxItem('i', ['mime_type' => 'application/pdf', 'thumbnail' => 'inbox/filed-lost.png', 'status' => InboxItemStatus::Converted->value]);
        $this->inboxItem('j', ['mime_type' => 'image/jpeg']);

        $run = $this->runCheck(0);

        $this->assertEqualsCanonicalizing(["thumbnail_lost/warning/$lost/-/-/-", "thumbnail_lost/warning/-/$item/-/-"], $this->findingsOf($run), 'Never for a removed attachment or a filed item.');
        $this->assertSame(['text_unprocessed' => ['warning' => 5], 'thumbnail_lost' => ['warning' => 2], 'thumbnail_none' => ['info' => 2], 'thumbnail_orphans' => ['info' => 1]], $this->kinds($run), 'The image of a filed item is a reference.');

        config(['contexico.thumbnails.enabled' => false]);
        $off = $this->runCheck(0);
        $this->assertSame(['text_unprocessed' => ['warning' => 5]], $this->kinds($off));
        $this->assertContains(ArchiveCheck::SKIPPED_THUMBNAILS_OFF, (array) ($off->counts['skipped'] ?? []));
    }

    public function test_originals_of_incoming_items_only_where_the_original_really_moved(): void
    {
        $inbox = storage_path('framework/testing/archive-inbox-'.getmypid().'-'.bin2hex(random_bytes(4)));
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($inbox));
        File::ensureDirectoryExists($inbox.'/_zpracovano/2026/11');
        config(['contexico.inbox.enabled' => true, 'contexico.inbox.path' => $inbox, 'contexico.inbox.processed_path' => '', 'contexico.inbox.rejected_path' => '']);
        $original = fn (string $name, string $content) => file_put_contents("$inbox/_zpracovano/2026/11/$name", $content);
        $processed = ['archive_kind' => InboxItem::ARCHIVE_PROCESSED];

        $original('ok.pdf', 'item');
        $this->inboxItem('item', [...$processed, 'archive_path' => '2026/11/ok.pdf']);
        $new = $this->inboxItem('item', [...$processed, 'archive_path' => '2026/11/gone.pdf']);
        $original('bigger.pdf', 'bigger item');
        $discarded = $this->inboxItem('item', [...$processed, 'archive_path' => '2026/11/bigger.pdf', 'status' => InboxItemStatus::Discarded->value]);
        $converted = $this->inboxItem('item', [...$processed, 'archive_path' => '2026/11/filed.pdf', 'status' => InboxItemStatus::Converted->value]);
        $this->inboxItem('item', [...$processed, 'archive_path' => '2026/11/importing.pdf', 'status' => InboxItemStatus::Importing->value, 'imported_at' => null]);
        $this->inboxItem(null, [...$processed, 'archive_path' => '2026/11/failed.pdf', 'status' => InboxItemStatus::Failed->value, 'imported_at' => null]);
        $this->inboxItem('item', ['archive_kind' => InboxItem::ARCHIVE_REJECTED, 'archive_path' => '2026/11/rejected.pdf']);
        $this->inboxItem('item', [...$processed, 'archive_path' => '2026/11/never-imported.pdf', 'imported_at' => null]);

        $run = $this->runCheck(0);

        $this->assertEqualsCanonicalizing([
            "inbox_original/info/-/$converted/4/-",
            "inbox_original/warning/-/$new/4/-",
            "inbox_original/warning/-/$discarded/4/11",
        ], $this->findingsOf($run), 'A filed item only informs; importing, failed, rejected and never imported items are not checked.');
        $this->assertSame(['inbox_original' => ['info' => 1, 'warning' => 2]], $this->kinds($run));

        File::deleteDirectory($inbox.'/_zpracovano');
        $gone = $this->runCheck(0);
        $this->assertSame(['inbox_archive_unavailable' => ['warning' => 4]], $this->kinds($gone), 'A missing archive: one summary warning for the items, none for each item.');
        $this->assertSame(0, $gone->findings_stored);

        config(['contexico.inbox.enabled' => false]);
        $off = $this->runCheck(0);
        $this->assertSame([], $this->kinds($off));
        $this->assertContains(ArchiveCheck::SKIPPED_INBOX_OFF, (array) ($off->counts['skipped'] ?? []));
    }

    /**
     * Milestone 30 (T15): an item from email has its stored file and no original (archive_kind NULL); the check of
     * originals leaves it out whether the folder is on or off, and its file and content are verified as any other.
     */
    public function test_an_item_from_email_has_no_original_and_only_its_stored_file_and_content_are_verified(): void
    {
        $inbox = storage_path('framework/testing/archive-inbox-'.getmypid().'-'.bin2hex(random_bytes(4)));
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($inbox));
        File::ensureDirectoryExists($inbox.'/_zpracovano');
        config(['contexico.inbox.enabled' => true, 'contexico.inbox.path' => $inbox, 'contexico.inbox.processed_path' => '', 'contexico.inbox.rejected_path' => '']);
        $mail = ['source_kind' => InboxItem::SOURCE_MAIL, 'source_name' => 'mail:1/1/7/2', 'archive_kind' => null, 'archive_path' => null];
        $kept = $this->inboxItem('z e-mailu', $mail);
        $changed = $this->inboxItem('z e-mailu', [...$mail, 'sha256' => hash('sha256', 'jiný obsah')]);
        $filed = $this->inboxItem('z e-mailu', [...$mail, 'status' => InboxItemStatus::Converted->value]);

        $run = $this->runCheck();

        $this->assertSame(["file_hash/error/-/$changed/9/9"], $this->findingsOf($run), 'No inbox_original for an item from email; its content is verified like any stored file.');
        $this->assertNotNull(DB::table('inbox_items')->where('id', $kept)->value('verified_at'));
        $this->assertNotNull(DB::table('inbox_items')->where('id', $filed)->value('verified_at'));
        $this->assertNotContains(ArchiveCheck::SKIPPED_INBOX_OFF, (array) ($run->counts['skipped'] ?? []), 'The originals of the folder were checked.');

        config(['contexico.inbox.enabled' => false]);
        $off = $this->runCheck();
        $this->assertSame(['file_hash' => ['error' => 1]], $this->kinds($off), 'With email only the content is checked the same way.');
        $this->assertContains(ArchiveCheck::SKIPPED_INBOX_OFF, (array) ($off->counts['skipped'] ?? []));
    }

    public function test_more_originals_than_one_unit_are_checked_over_several_units(): void
    {
        $inbox = storage_path('framework/testing/archive-inbox-'.getmypid().'-'.bin2hex(random_bytes(4)));
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($inbox));
        File::ensureDirectoryExists($inbox.'/_zpracovano');
        config(['contexico.inbox.enabled' => true, 'contexico.inbox.path' => $inbox, 'contexico.inbox.processed_path' => '', 'contexico.inbox.rejected_path' => '']);
        $rows = [];
        foreach (range(1, ArchiveCheck::ORIGINALS_PER_UNIT + 2) as $index) {
            $rows[] = ['status' => InboxItemStatus::New->value, 'original_name' => "$index.pdf", 'source_name' => "$index.pdf", 'source_fingerprint' => hash('sha256', (string) $index), 'attempts' => 0,
                'storage_key' => null, 'archive_kind' => InboxItem::ARCHIVE_PROCESSED, 'archive_path' => "$index.pdf", 'imported_at' => Carbon::now(), 'size_bytes' => 1];
        }
        DB::table('inbox_items')->insert($rows);
        DB::table('inbox_items')->update(['storage_key' => DB::raw("concat('ff/', id)")]);
        foreach (DB::table('inbox_items')->pluck('storage_key') as $key) {
            Storage::disk('documents')->put((string) $key, 'x');
        }

        $run = $this->runCheck(0);

        $this->assertSame(['inbox_original' => ['warning' => ArchiveCheck::ORIGINALS_PER_UNIT + 2]], $this->kinds($run));
    }

    public function test_the_cap_keeps_errors_over_warnings_and_the_counts_stay_complete(): void
    {
        config(['contexico.thumbnails.enabled' => true]);
        $document = Document::factory()->create();
        $rows = [];
        foreach (range(1, ArchiveCheck::FINDINGS_CAP + 100) as $index) {
            $key = sprintf('%02x/lost-%05d', $index % 256, $index);
            Storage::disk('documents')->put($key, 'x');
            $rows[] = ['document_id' => $document->id, 'original_name' => 'a.pdf', 'storage_key' => $key, 'sha256' => hash('sha256', 'x'), 'size' => 1, 'mime_type' => 'application/pdf', 'uploaded_by' => $document->created_by,
                'thumbnail' => "files/$index.png", 'verified_at' => Carbon::now()->subHour()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('document_files')->insert($chunk);
        }
        $broken = $this->attachment('original', stored: 'ORIGINAL');

        $run = $this->runCheck(1);

        $this->assertSame(['file_hash' => ['error' => 1], 'text_unprocessed' => ['warning' => ArchiveCheck::FINDINGS_CAP + 100], 'thumbnail_lost' => ['warning' => ArchiveCheck::FINDINGS_CAP + 100]], $this->kinds($run), 'The counts are complete.');
        $this->assertSame(ArchiveCheck::FINDINGS_CAP - 1, ArchiveCheckFinding::query()->where('run_id', $run->id)->where('severity', 'warning')->count(), 'The error replaced the oldest warning.');
        $this->assertFalse(ArchiveCheckFinding::query()->where('run_id', $run->id)->where('document_file_id', DB::table('document_files')->min('id'))->exists());
        $this->assertSame(ArchiveCheck::FINDINGS_CAP, $run->findings_stored);
        $this->assertSame(ArchiveCheck::FINDINGS_CAP, ArchiveCheckFinding::query()->where('run_id', $run->id)->count());
        $this->assertSame([$broken], ArchiveCheckFinding::query()->where('run_id', $run->id)->where('severity', 'error')->pluck('document_file_id')->all(), 'The error found last is stored.');
        $this->assertSame(1, $run->files_done, 'The never verified file goes first, then the amount of one byte ends the verification.');

        DB::table('archive_check_runs')->delete();
        DB::table('document_files')->update(['thumbnail' => null]);
        Storage::disk('documents')->deleteDirectory('0a');
        $rows = DB::table('document_files')->where('storage_key', '>=', '0a/')->where('storage_key', '<', '0a0')->count();
        $missing = $this->runCheck(0);
        $this->assertGreaterThan(0, $rows);
        $this->assertSame(min(ArchiveCheck::FINDINGS_CAP, $rows), $missing->findings_stored);
    }

    public function test_the_cap_counts_an_error_beyond_a_cap_full_of_errors_without_storing_it(): void
    {
        $document = Document::factory()->create();
        $rows = [];
        foreach (range(1, ArchiveCheck::FINDINGS_CAP + 2) as $index) {
            $rows[] = ['document_id' => $document->id, 'original_name' => 'a.pdf', 'storage_key' => sprintf('%02x/missing-%05d', $index % 256, $index), 'sha256' => hash('sha256', 'x'), 'size' => 1,
                'mime_type' => 'application/x-test', 'uploaded_by' => $document->created_by];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('document_files')->insert($chunk);
        }
        Storage::disk('documents')->put('ee/present', 'x');

        $run = $this->runCheck(0);

        $this->assertSame(['file_missing' => ['error' => ArchiveCheck::FINDINGS_CAP + 2]], $this->kinds($run));
        $this->assertSame(ArchiveCheck::FINDINGS_CAP, $run->findings_stored);
        $this->assertSame(ArchiveCheck::FINDINGS_CAP, ArchiveCheckFinding::query()->where('run_id', $run->id)->count());
    }

    public function test_a_broken_file_does_not_stop_the_verification_and_a_repeated_unit_writes_nothing_twice(): void
    {
        $storage = $this->scripted();
        $first = $this->attachment('first');
        $broken = $this->attachment('broken', stored: 'BROKEN');
        $last = $this->attachment('last one');
        $orphanKey = $this->archiveKey('ab');
        Storage::disk('documents')->put($orphanKey, 'orphan');
        $this->ageFile($orphanKey, 7200);
        $check = app(ArchiveCheck::class);
        $run = $check->start(ArchiveCheckRun::FULL, 'terminal', null);
        $this->assertNotNull($run);
        $nested = ['keys' => false, 'read' => false];
        $storage->before = function (string $method, string $argument) use (&$nested, $check, $run, $broken) {
            $brokenKey = DB::table('document_files')->where('id', $broken)->value('storage_key');
            if (($method === 'keys' && $argument === 'ab' && ! $nested['keys']) || ($method === 'readStream' && $argument === $brokenKey && ! $nested['read'])) {
                $nested[$method === 'keys' ? 'keys' : 'read'] = true;
                $check->advance($run, 0.0);
            }
        };

        for ($slice = 0; $slice < 50 && ! $check->advance($run, 1.0); $slice++) {
            $this->assertLessThan(10, $run->refresh()->files_done, 'The verification never picks a file twice.');
        }
        $run->refresh();

        $this->assertSame(ArchiveCheckRun::DONE, $run->status, 'A broken file does not keep the check from its end.');
        $this->assertSame(['file_hash' => ['error' => 1], 'orphan_files' => ['warning' => 1]], $this->kinds($run), 'The unit done twice at once is written once.');
        $this->assertSame(["file_hash/error/$broken/-/6/6"], $this->findingsOf($run));
        $this->assertSame([3, 3], [$run->files_done, $run->files_total]);
        $this->assertSame(6, $run->counts['orphan_bytes'] ?? null);
        $this->assertSame([true, true], array_values($nested));
        $this->assertNull(DB::table('document_files')->where('id', $broken)->value('verified_at'));
        $this->assertSame(2, DB::table('document_files')->whereIn('id', [$first, $last])->whereNotNull('verified_at')->count());
    }

    public function test_the_rotation_verifies_the_never_verified_first_then_the_oldest_within_the_amount(): void
    {
        $old = $this->attachment('ten bytes!', ['verified_at' => Carbon::now()->subDays(2)]);
        $never = $this->attachment('ten bytes?');
        $oldest = $this->attachment('ten bytes.', ['verified_at' => Carbon::now()->subDays(5)]);
        $order = [];

        foreach (range(1, 3) as $night) {
            $this->travel(1)->days();
            $before = DB::table('document_files')->pluck('verified_at', 'id')->all();
            $run = $this->runCheck(10);
            $after = DB::table('document_files')->pluck('verified_at', 'id')->all();
            $order[] = array_keys(array_diff_assoc($after, $before));
            $this->assertSame([1, 10, 10], [$run->files_done, $run->bytes_done, $run->bytes_total]);
        }

        $this->assertSame([[$never], [$oldest], [$old]], $order);
    }

    public function test_a_full_check_verifies_every_file_once_whatever_its_last_verification(): void
    {
        $same = Carbon::now()->subDays(3)->startOfSecond();
        $ids = [
            $this->attachment('never one'),
            $this->attachment('tied one', ['verified_at' => $same]),
            $this->attachment('broken', ['verified_at' => Carbon::now()->subDays(9)], stored: 'BROKEN'),
            $this->attachment('tied two', ['verified_at' => $same]),
            $this->attachment('never two'),
        ];
        $this->travel(1)->minutes();

        $run = $this->runCheck();

        $this->assertSame([5, 5], [$run->files_done, $run->files_total], 'Each file once: never verified, then by time, a tie by id.');
        $this->assertSame(["file_hash/error/{$ids[2]}/-/6/6"], $this->findingsOf($run));
        $this->assertSame(4, DB::table('document_files')->where('verified_at', '>=', $run->started_at)->count());
    }

    public function test_the_rotation_reaches_incoming_items_whatever_the_nightly_amount(): void
    {
        $files = [$this->attachment('fifteen bytes 1'), $this->attachment('fifteen bytes 2'), $this->attachment('fifteen bytes 3')];
        $item = $this->inboxItem('twelve bytes');
        $nights = [];

        foreach (range(1, 2) as $night) {
            $this->travel(1)->days();
            $before = DB::table('document_files')->pluck('verified_at', 'id')->all();
            $itemBefore = DB::table('inbox_items')->where('id', $item)->value('verified_at');
            $this->runCheck(30);
            $nights[] = [
                ...array_keys(array_diff_assoc(DB::table('document_files')->pluck('verified_at', 'id')->all(), $before)),
                ...(DB::table('inbox_items')->where('id', $item)->value('verified_at') !== $itemBefore ? ["item $item"] : []),
            ];
        }

        $this->assertSame([[$files[0], $files[1]], [$files[0], $files[2], "item $item"]], $nights, 'Never verified first over both tables, attachments first on a tie, then the oldest verification.');
        $this->assertSame(0, DB::table('document_files')->whereNull('verified_at')->count() + DB::table('inbox_items')->whereNull('verified_at')->count(), 'The whole archive within total / amount nights.');
    }

    public function test_a_full_check_right_after_another_verifies_every_file_again_within_the_same_second(): void
    {
        Carbon::setTestNow('2026-11-25 10:00:00');
        $file = $this->attachment('same size');
        $item = $this->inboxItem('own file');

        $first = $this->runCheck();
        $this->assertSame([2, 2, []], [$first->files_done, $first->files_total, $this->kinds($first)]);

        Storage::disk('documents')->put((string) DB::table('document_files')->where('id', $file)->value('storage_key'), 'SAME SIZE');
        $second = $this->runCheck();

        $this->assertSame([2, 2], [$second->files_done, $second->files_total], 'A file stamped by the previous check in the same second is verified again.');
        $this->assertSame(["file_hash/error/$file/-/9/9"], $this->findingsOf($second));
        $this->assertNotNull(DB::table('inbox_items')->where('id', $item)->value('verified_at'));

        $third = $this->runCheck();
        $this->assertSame([2, 2], [$third->files_done, $third->files_total], 'Each file once a check, however close the checks are.');
        Carbon::setTestNow();
    }

    public function test_a_check_whose_cursor_ended_while_it_was_still_running_is_closed(): void
    {
        $check = app(ArchiveCheck::class);
        $run = $check->start(ArchiveCheckRun::LIGHT, 'terminal', 0);
        $this->assertNotNull($run);
        DB::table('archive_check_runs')->update(['cursor' => json_encode(['step' => 'end'])]);

        $this->assertTrue($check->advance($run));
        $this->assertSame(ArchiveCheckRun::DONE, $run->refresh()->status);
    }

    public function test_the_automatic_nightly_amount_is_a_thirtieth_of_the_archive_and_at_least_two_gb(): void
    {
        $check = app(ArchiveCheck::class);
        $this->assertSame(2 * ArchiveCheck::GB, $check->automaticHashBytes(), 'An empty archive.');

        $this->attachment('a', ['size' => 90 * ArchiveCheck::GB], stored: false);
        $this->assertSame(3 * ArchiveCheck::GB, $check->automaticHashBytes());

        $own = $this->inboxItem(false, ['size_bytes' => ArchiveCheck::GB]);
        $this->assertSame(4 * ArchiveCheck::GB, $check->automaticHashBytes(), 'An item with its own file counts, rounded up to whole GB.');

        $key = (string) DB::table('inbox_items')->where('id', $own)->value('storage_key');
        $this->attachment('b', ['size' => 0], stored: false, key: $key);
        $this->inboxItem(false, ['size_bytes' => 500 * ArchiveCheck::GB, 'storage_key' => $key]);
        $this->assertSame(3 * ArchiveCheck::GB, $check->automaticHashBytes(), 'A key shared with an attachment counts once, by the attachment.');
    }

    public function test_the_last_thirty_runs_are_kept_with_their_findings(): void
    {
        foreach (range(1, ArchiveCheck::KEEP_RUNS + 2) as $index) {
            $run = new ArchiveCheckRun;
            $run->forceFill(['kind' => 'light', 'source' => 'terminal', 'status' => ArchiveCheckRun::DONE, 'phase' => 'done', 'counts' => [], 'started_at' => Carbon::now(), 'finished_at' => Carbon::now()])->save();
            DB::table('archive_check_findings')->insert(['run_id' => $run->id, 'kind' => ArchiveCheck::STORAGE_UNAVAILABLE, 'severity' => 'error', 'created_at' => Carbon::now()]);
        }
        $oldest = (int) ArchiveCheckRun::query()->min('id');

        $latest = $this->runCheck(0);

        $this->assertSame(ArchiveCheck::KEEP_RUNS, ArchiveCheckRun::query()->count());
        $this->assertSame($oldest + 3, (int) ArchiveCheckRun::query()->min('id'));
        $this->assertTrue(ArchiveCheckRun::query()->whereKey($latest->id)->exists());
        $this->assertSame(ArchiveCheck::KEEP_RUNS - 1, DB::table('archive_check_findings')->count(), 'Findings go with their run.');
    }

    public function test_one_check_at_a_time_and_a_dead_one_is_marked_failed(): void
    {
        $check = app(ArchiveCheck::class);
        $first = $check->start(ArchiveCheckRun::LIGHT, 'terminal', 0);
        $this->assertNotNull($first);
        $this->assertNull($check->start(ArchiveCheckRun::FULL, 'admin', null), 'A check runs already.');
        $this->assertSame($first->id, $check->active()?->id);

        DB::table('archive_check_runs')->update(['updated_at' => Carbon::now()->subMinutes(59)]);
        $this->assertNull($check->start(ArchiveCheckRun::LIGHT, 'terminal', 0), 'Not dead before an hour.');

        DB::table('archive_check_runs')->update(['updated_at' => Carbon::now()->subMinutes(61)]);
        DB::table('jobs')->insert(['queue' => 'extraction', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => time() - 7200, 'created_at' => time() - 7200]);
        $this->assertNull($check->start(ArchiveCheckRun::LIGHT, 'terminal', 0), 'Not dead while the attachment queue holds a job (a batch waits behind a long queue).');

        DB::table('jobs')->delete();
        $second = $check->start(ArchiveCheckRun::LIGHT, 'terminal', 0);
        $this->assertNotNull($second);
        $this->assertSame([ArchiveCheckRun::FAILED, 'interrupted'], [$first->refresh()->status, $first->error]);
        $this->assertSame(ArchiveCheckRun::RUNNING, $second->status);

        $held = Cache::lock(ArchiveCheck::START_LOCK, 30);
        $this->assertTrue($held->get());
        DB::table('archive_check_runs')->update(['status' => ArchiveCheckRun::DONE]);
        $this->assertNull($check->start(ArchiveCheckRun::LIGHT, 'terminal', 0), 'Another request is starting a check right now.');
        $held->release();

        $this->assertTrue($check->advance($first), 'A failed check does no more work.');
        $this->assertSame(['step' => 'root'], $first->refresh()->cursor);
    }

    public function test_a_key_missing_from_the_listing_is_looked_up_once_more_before_it_is_reported(): void
    {
        $storage = $this->scripted();
        $key = $this->archiveKey('cd');
        $this->attachment('flicker', key: $key);
        $path = Storage::disk('documents')->path($key);
        $storage->before = function (string $method, string $argument) use ($key, $path) {
            if ($method === 'keys' && $argument === 'cd') {
                rename($path, $path.'.away');
            }
            if ($method === 'exists' && $argument === $key && is_file($path.'.away')) {
                rename($path.'.away', $path);
            }
        };

        $run = $this->runCheck(0);

        $this->assertSame([], $this->kinds($run), 'The file is there when looked up again: not missing.');
        $this->assertContains('exists:'.$key, $storage->log);
    }

    public function test_a_root_listing_that_fails_after_the_subdirectories_gives_one_finding_and_a_foreign_directory_is_left_out(): void
    {
        $storage = $this->scripted();
        $this->attachment('kept', key: $this->archiveKey('ab'));
        Storage::disk('documents')->put('lost+found/x', 'x');
        $this->ageFile('lost+found/x', 7200);
        $storage->unlistable = ['lost+found'];

        $this->assertSame([], $this->kinds($this->runCheck(0)), 'A foreign directory that cannot be listed (lost+found of a mount point) is left out.');

        $storage->unlistable = [''];
        $run = $this->runCheck(0);
        $this->assertSame(['storage_unavailable' => ['error' => 1]], $this->kinds($run), 'The root became unreadable after the subdirectories.');
    }

    public function test_a_thumbnail_storage_that_cannot_be_listed_skips_the_thumbnails(): void
    {
        config(['contexico.thumbnails.enabled' => true]);
        $disk = $this->createStub(Filesystem::class);
        $disk->method('files')->willThrowException(new RuntimeException('Permission denied'));
        $this->app->instance(ThumbnailStorage::class, new ThumbnailStorage($disk));
        $this->attachment('a', ['mime_type' => 'application/pdf', 'thumbnail' => 'files/1.png']);

        $run = $this->runCheck(0);

        $this->assertSame(['text_unprocessed' => ['warning' => 1]], $this->kinds($run), 'No thumbnail finding without a listing.');
        $this->assertContains(ArchiveCheck::SKIPPED_THUMBNAILS_UNAVAILABLE, (array) ($run->counts['skipped'] ?? []));
    }

    public function test_a_stream_that_breaks_while_it_is_read_is_an_unreadable_file(): void
    {
        $storage = $this->scripted();
        $broken = $this->attachment('breaks while read');
        $storage->brokenStreams = [(string) DB::table('document_files')->where('id', $broken)->value('storage_key')];

        $run = $this->runCheck();

        $this->assertSame(["file_unreadable/error/$broken/-/17/-"], $this->findingsOf($run));
        $this->assertSame(ArchiveCheckRun::DONE, $run->status);
    }

    public function test_the_tables_of_the_check_carry_no_key_and_no_path(): void
    {
        $this->assertSame(['id', 'run_id', 'kind', 'severity', 'document_file_id', 'inbox_item_id', 'expected_size', 'actual_size', 'created_at'], array_column(Schema::getColumns('archive_check_findings'), 'name'));
        $this->assertSame([
            'id', 'kind', 'source', 'requested_by', 'status', 'phase', 'cursor', 'files_total', 'files_done', 'bytes_total', 'bytes_done', 'hash_limit_bytes', 'counts', 'findings_stored', 'error',
            'started_at', 'finished_at', 'created_at', 'updated_at',
        ], array_column(Schema::getColumns('archive_check_runs'), 'name'));
        $foreign = collect(Schema::getForeignKeys('archive_check_findings'))->mapWithKeys(fn (array $key) => [$key['columns'][0] => $key['foreign_table'].'/'.strtolower((string) $key['on_delete'])])->sortKeys()->all();
        $this->assertSame(['document_file_id' => 'document_files/restrict', 'inbox_item_id' => 'inbox_items/restrict', 'run_id' => 'archive_check_runs/cascade'], $foreign);
        $this->assertSame(['requested_by' => 'users/restrict'], collect(Schema::getForeignKeys('archive_check_runs'))->mapWithKeys(fn (array $key) => [$key['columns'][0] => $key['foreign_table'].'/'.strtolower((string) $key['on_delete'])])->all());
        $this->assertContains('run_id,severity', collect(Schema::getIndexes('archive_check_findings'))->pluck('columns')->map(fn (array $columns) => implode(',', $columns))->all());
        $this->assertContains('verified_at,id', collect(Schema::getIndexes('document_files'))->pluck('columns')->map(fn (array $columns) => implode(',', $columns))->all());
        $this->assertSame(['00', 'ff', 256], [ArchiveKeys::prefixes()[0], ArchiveKeys::prefixes()[255], count(ArchiveKeys::prefixes())]);
    }
}
