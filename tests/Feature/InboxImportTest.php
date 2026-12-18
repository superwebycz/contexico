<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\Inbox\InboxConfig;
use App\Inbox\InboxImporter;
use App\Inbox\InboxScanner;
use App\Models\AuditEvent;
use App\Models\InboxItem;
use App\Models\InboxItemText;
use App\Storage\DocumentStorage;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\BuildsInbox;
use Tests\Fakes\CrashingDocumentStorage;
use Tests\Fakes\FailingDocumentStorage;
use Tests\TestCase;

class InboxImportTest extends TestCase
{
    use BuildsInbox, RefreshDatabase;

    public function test_file_is_moved_into_the_processed_archive_and_becomes_a_new_item(): void
    {
        Carbon::setTestNow('2026-10-05 14:30:12');
        $content = (string) file_get_contents(base_path('tests/Fixtures/files/sample.pdf'));
        $this->drop('faktura-122.pdf', $content);

        $summary = $this->scan();

        $item = $this->onlyItem();
        $this->assertSame(['result' => 'ok', 'imported' => 1, 'rejected' => 0, 'skipped' => 0, 'failed' => 0, 'pending' => 0, 'recovered' => 0], $summary);
        $this->assertSame(InboxItemStatus::New, $item->status);
        $this->assertSame('faktura-122.pdf', $item->original_name);
        $this->assertSame('application/pdf', $item->mime_type);
        $this->assertSame(strlen($content), $item->size_bytes);
        $this->assertSame(hash('sha256', $content), $item->sha256);
        $this->assertNotNull($item->imported_at);
        $this->assertSame([], $this->rootFiles(), 'The original is gone from the root.');
        $this->assertMatchesRegularExpression('#^2026/10/20261005T143012_[a-z0-9]{8}_faktura-122\.pdf$#', (string) $item->archive_path);
        $this->assertSame(['_zpracovano/'.$item->archive_path], $this->tree());
        $this->assertSame($content, file_get_contents($this->processed($item)));
        $this->assertSame($content, Storage::disk('documents')->get((string) $item->storage_key));
    }

    public function test_archive_by_day_and_month_and_year_boundaries_use_the_take_over_time_not_the_mtime(): void
    {
        foreach ([['2026-12-31 23:59:59', 'month', '2026/12'], ['2027-01-01 00:00:00', 'month', '2027/01'], ['2026-02-03 08:00:00', 'day', '2026/02/03']] as [$now, $depth, $directory]) {
            Carbon::setTestNow($now);
            config(['contexico.inbox.archive_depth' => $depth]);
            $this->drop('f'.str_replace('/', '', $directory).'.txt', "obsah $directory", 86400 * 400);

            $this->scan();

            $item = InboxItem::query()->latest('id')->firstOrFail();
            $this->assertStringStartsWith($directory.'/'.str_replace(['-', ' ', ':'], ['', 'T', ''], $now).'_', (string) $item->archive_path);
            $this->assertFileExists($this->processed($item));
        }
    }

    public function test_steps_run_in_the_binding_order_and_a_storage_failure_keeps_the_file_in_the_archive(): void
    {
        $this->app->instance(DocumentStorage::class, new FailingDocumentStorage);
        $this->dropFixture('sample.pdf', 'faktura.pdf');

        $this->scan();

        $item = $this->onlyItem();
        $this->assertSame(InboxItemStatus::Failed, $item->status);
        $this->assertSame(InboxError::StorageFailed, $item->error_code);
        $this->assertNull($item->storage_key);
        $this->assertFileExists($this->processed($item), 'The original reached the archive before the storage was touched.');
        $this->assertSame([], $this->rootFiles());
    }

    public function test_storage_failure_is_retried_from_the_archive_never_from_the_folder(): void
    {
        $this->app->instance(DocumentStorage::class, new FailingDocumentStorage);
        $this->dropFixture('sample.pdf', 'faktura.pdf');
        $this->scan();
        $this->app->forgetInstance(DocumentStorage::class);
        Storage::fake('documents');
        $item = $this->onlyItem();
        $item->forceFill(['status' => InboxItemStatus::Importing, 'attempts' => 0, 'error_code' => null])->save();

        $this->assertSame(InboxImporter::IMPORTED, $this->app->make(InboxImporter::class)->resume($item));

        $this->assertSame(InboxItemStatus::New, $item->refresh()->status);
        $this->assertFileExists($this->processed($item));
        $this->assertSame(1, InboxItem::query()->count());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: InboxError}>
     */
    public static function rejectedFiles(): array
    {
        return [
            'executable with a pdf extension' => ['program.pdf', 'program.exe', InboxError::UnsupportedType],
            'extension not allowed' => ['program.exe', 'program.exe', InboxError::UnsupportedType],
            'zip archive' => ['balik.zip', 'plain.zip', InboxError::UnsupportedType],
            'html' => ['stranka.txt', 'page.html', InboxError::UnsupportedType],
        ];
    }

    #[DataProvider('rejectedFiles')]
    public function test_files_that_cannot_be_taken_over_move_on_into_the_rejected_archive(string $name, string $fixture, InboxError $error): void
    {
        Carbon::setTestNow('2026-10-05 14:30:15');
        $this->dropFixture($fixture, $name);

        $summary = $this->scan();

        $item = $this->onlyItem();
        $this->assertSame(1, $summary['rejected']);
        $this->assertSame(InboxItemStatus::Failed, $item->status);
        $this->assertSame($error, $item->error_code);
        $this->assertSame(InboxItem::ARCHIVE_REJECTED, $item->archive_kind);
        $this->assertMatchesRegularExpression('#^2026/10/20261005T143015_[a-z0-9]{8}_'.preg_quote($name, '#').'$#', (string) $item->archive_path);
        $this->assertSame(['_odmitnuto/'.$item->archive_path], $this->tree());
        $this->assertNull($item->storage_key);
        $this->assertSame([], Storage::disk('documents')->allFiles());
    }

    public function test_empty_and_too_large_files_are_rejected(): void
    {
        config(['contexico.documents.max_file_size_kb' => 1]);
        $this->drop('prazdny.pdf', '');
        $this->drop('velky.txt', str_repeat('a', 1025));
        $this->drop('presne.txt', str_repeat('a', 1024));

        $this->scan();

        $this->assertSame(InboxError::EmptyFile, InboxItem::query()->where('original_name', 'prazdny.pdf')->sole()->error_code);
        $this->assertSame(InboxError::TooLarge, InboxItem::query()->where('original_name', 'velky.txt')->sole()->error_code);
        $this->assertSame(InboxItemStatus::New, InboxItem::query()->where('original_name', 'presne.txt')->sole()->status);
    }

    public function test_scan_takes_only_regular_files_from_the_root_and_ignores_hidden_temporary_and_system_files(): void
    {
        $ignored = ['.skryty.pdf', '~$dokument.docx', 'stahuje.pdf.part', 'docasny.tmp', 'stahovani.pdf.crdownload', 'Thumbs.db', 'desktop.ini', '.DS_Store', 'NAHRAVA.PDF.PART'];
        foreach ($ignored as $name) {
            $this->drop($name, 'obsah');
        }
        mkdir($this->inbox.'/podadresar');
        file_put_contents($this->inbox.'/podadresar/vnoreny.txt', 'vnořený');
        mkdir($this->inbox.'/_zpracovano/2026/01', 0775, true);
        file_put_contents($this->inbox.'/_zpracovano/2026/01/stary.txt', 'starý');
        $this->drop('bezny.txt', 'běžný soubor');

        $this->scan();

        $this->assertSame(['bezny.txt'], InboxItem::query()->pluck('original_name')->all());
        foreach ($ignored as $name) {
            $this->assertFileExists($this->inbox.'/'.$name);
        }
        $this->assertFileExists($this->inbox.'/podadresar/vnoreny.txt');
        $this->assertFileExists($this->inbox.'/_zpracovano/2026/01/stary.txt');
    }

    public function test_symbolic_links_are_never_followed_or_imported(): void
    {
        $outside = storage_path('framework/testing/outside-'.getmypid().'.txt');
        file_put_contents($outside, 'tajné mimo adresář');
        $this->beforeApplicationDestroyed(fn () => @unlink($outside));
        $this->drop('cil.txt', 'cíl uvnitř', 120);
        symlink($outside, $this->inbox.'/ven.txt');
        symlink($this->inbox.'/cil.txt', $this->inbox.'/odkaz.txt');
        symlink('/etc', $this->inbox.'/adresar');

        $this->scan();

        $this->assertSame(['cil.txt'], InboxItem::query()->pluck('original_name')->all());
        $this->assertTrue(is_link($this->inbox.'/ven.txt'));
        $this->assertTrue(is_link($this->inbox.'/odkaz.txt'));
        $this->assertFileExists($outside);
        $this->assertSame('tajné mimo adresář', file_get_contents($outside));
    }

    public function test_file_younger_than_the_settle_time_is_skipped_until_it_settles(): void
    {
        config(['contexico.inbox.settle_seconds' => 30]);
        $this->drop('cerstvy.txt', 'právě se kopíruje', 5);
        $this->drop('usazeny.txt', 'hotovo', 31);

        $this->scan();
        $this->assertSame(['usazeny.txt'], InboxItem::query()->pluck('original_name')->all());

        touch($this->inbox.'/cerstvy.txt', time() - 31);
        $this->scan();
        $this->assertSame(2, InboxItem::query()->count());
    }

    public function test_file_that_changes_between_the_two_checks_of_one_run_is_skipped(): void
    {
        $this->drop('roste.txt', 'začátek');
        $this->fs->growing = 'roste.txt';
        $this->scan();

        $this->assertSame(0, InboxItem::query()->count());
        $this->assertSame(['roste.txt'], $this->rootFiles());
    }

    public function test_batch_size_takes_the_oldest_files_first(): void
    {
        $this->drop('treti.txt', 'c', 100);
        $this->drop('prvni.txt', 'a', 300);
        $this->drop('druhy.txt', 'b', 200);

        $this->scan(2);

        $this->assertSame(['druhy.txt', 'prvni.txt'], InboxItem::query()->orderBy('original_name')->pluck('original_name')->all());
        $this->assertSame(['treti.txt'], $this->rootFiles());

        config(['contexico.inbox.batch_size' => 1]);
        $this->scan();
        $this->assertSame(3, InboxItem::query()->count());
    }

    public function test_repeated_scans_are_idempotent(): void
    {
        $this->drop('a.txt', 'jedna');
        $this->drop('b.txt', 'dva');

        $this->scan();
        $tree = $this->tree();
        $second = $this->scan();

        $this->assertSame(0, $second['imported']);
        $this->assertSame(2, InboxItem::query()->count());
        $this->assertSame($tree, $this->tree());
    }

    public function test_lost_database_rows_never_cause_a_second_processing_of_archived_files(): void
    {
        $this->drop('a.txt', 'jedna');
        $this->drop('b.pdf', 'není pdf');
        $this->scan();
        $tree = $this->tree();

        InboxItemText::query()->delete();
        InboxItem::query()->delete();
        $this->scan();

        $this->assertSame(0, InboxItem::query()->count(), 'Archived files are not in the root, so nothing is taken again.');
        $this->assertSame($tree, $this->tree());
    }

    public function test_second_parallel_scan_does_nothing(): void
    {
        $this->drop('a.txt', 'jedna');
        $lock = InboxScanner::lock();
        $this->assertTrue($lock->get());

        $summary = $this->scan();

        $this->assertSame('locked', $summary['result']);
        $this->assertSame(0, InboxItem::query()->count());
        $this->assertSame(['a.txt'], $this->rootFiles());
        $lock->release();
        $this->assertSame(1, $this->scan()['imported']);
    }

    public function test_cross_filesystem_move_uses_a_verified_copy_and_deletes_the_source_only_afterwards(): void
    {
        $this->fs->renameFails = true;
        $deletedBeforeCopy = null;
        $this->fs->before = function (string $operation, string $path) use (&$deletedBeforeCopy) {
            if ($operation === 'delete' && str_ends_with($path, '/a.txt')) {
                $deletedBeforeCopy ??= glob($this->inbox.'/_zpracovano/*/*/*_a.txt') === [];
            }
        };
        $this->drop('a.txt', 'obsah přes kopii');

        $this->scan();

        $item = $this->onlyItem();
        $this->assertSame(InboxItemStatus::New, $item->status);
        $this->assertFalse($deletedBeforeCopy, 'The verified copy existed under its final name before the source was deleted.');
        $this->assertSame([], $this->rootFiles());
        $this->assertSame('obsah přes kopii', file_get_contents($this->processed($item)));
        $this->assertSame([], glob($this->inbox.'/_zpracovano/*/*/.*.part') ?: []);
    }

    public function test_copy_that_does_not_match_keeps_the_source_and_retries_without_duplicate_rows(): void
    {
        $this->fs->renameFails = true;
        $this->fs->copyCorrupts = true;
        $this->drop('a.txt', 'původní obsah');

        foreach ([1, 2] as $attempt) {
            $this->assertSame(1, $this->scan()['pending']);
            $item = $this->onlyItem();
            $this->assertSame(InboxItemStatus::Importing, $item->status);
            $this->assertSame($attempt, $item->attempts);
            $this->assertSame(['a.txt'], $this->rootFiles(), 'The source stays when the copy does not match.');
            $this->assertSame([], glob($this->inbox.'/_zpracovano/*/*/*') ?: []);
        }

        $this->assertSame(1, $this->scan()['failed']);
        $item = $this->onlyItem();
        $this->assertSame(InboxItemStatus::Failed, $item->status);
        $this->assertSame(InboxError::MoveFailed, $item->error_code);
        $this->assertSame(3, $item->attempts);
        $this->assertSame('původní obsah', file_get_contents($this->inbox.'/a.txt'));

        $this->assertSame(1, $this->scan()['skipped'], 'After three attempts the item waits for a manual retry.');
        $this->assertSame(1, InboxItem::query()->count());
    }

    public function test_move_failure_by_permissions_keeps_the_file_in_the_folder(): void
    {
        $this->fs->renameFails = true;
        $this->fs->copyFails = true;
        $this->drop('a.txt', 'obsah');

        $this->scan();

        $this->assertSame(InboxItemStatus::Importing, $this->onlyItem()->status);
        $this->assertSame(['a.txt'], $this->rootFiles());
    }

    public function test_source_that_cannot_be_deleted_after_the_copy_leaves_no_second_copy(): void
    {
        $this->fs->renameFails = true;
        $this->fs->deleteFails = true;
        $this->drop('a.txt', 'obsah');

        $this->scan();

        $this->assertSame(InboxItemStatus::Importing, $this->onlyItem()->status);
        $this->assertSame(['a.txt'], $this->tree(), 'The file is either in the folder or in the archive, never in both.');
    }

    public function test_crash_after_step_one_recovers_from_the_folder(): void
    {
        $this->drop('a.txt', 'obsah');
        $this->fs->before = fn (string $operation) => $operation === 'rename' ? throw new RuntimeException('killed') : null;
        $this->scan();
        $this->assertSame(InboxItemStatus::Importing, $this->onlyItem()->status);
        $this->assertSame(['a.txt'], $this->rootFiles());

        $this->fs->before = null;
        $this->travel(11)->minutes();
        $summary = $this->scan();

        $this->assertSame(1, $summary['recovered']);
        $this->assertSame(InboxItemStatus::New, $this->onlyItem()->status);
        $this->assertSame([], $this->rootFiles());
    }

    public function test_crash_after_step_two_recovers_from_the_archive(): void
    {
        $this->drop('a.txt', 'obsah');
        $this->app->instance(DocumentStorage::class, new CrashingDocumentStorage);
        $this->scan();
        $item = $this->onlyItem();
        $item->forceFill(['status' => InboxItemStatus::Importing, 'error_code' => null])->save();
        $this->assertFileExists($this->processed($item));

        $this->app->forgetInstance(DocumentStorage::class);
        $this->travel(11)->minutes();
        $this->scan();

        $this->assertSame(InboxItemStatus::New, $item->refresh()->status);
        $this->assertSame(1, InboxItem::query()->count());
    }

    public function test_crash_after_step_three_stores_again_and_creates_no_second_item(): void
    {
        $this->drop('a.txt', 'obsah');
        $this->scan();
        $item = $this->onlyItem();
        $item->forceFill(['status' => InboxItemStatus::Importing, 'storage_key' => null, 'imported_at' => null])->save();

        $this->travel(11)->minutes();
        $this->scan();

        $this->assertSame(InboxItemStatus::New, $item->refresh()->status);
        $this->assertNotNull($item->storage_key);
        $this->assertSame(1, InboxItem::query()->count());
    }

    public function test_crash_with_the_file_nowhere_ends_as_unreadable_without_guessing(): void
    {
        $this->drop('a.txt', 'obsah');
        $this->scan();
        $item = $this->onlyItem();
        unlink($this->processed($item));
        $item->forceFill(['status' => InboxItemStatus::Importing])->save();

        $this->travel(11)->minutes();
        $this->scan();

        $this->assertSame(InboxItemStatus::Failed, $item->refresh()->status);
        $this->assertSame(InboxError::Unreadable, $item->error_code);
    }

    public function test_fresh_importing_item_is_not_recovered_before_ten_minutes(): void
    {
        $this->drop('a.txt', 'obsah');
        $this->scan();
        $item = $this->onlyItem();
        unlink($this->processed($item));
        $item->forceFill(['status' => InboxItemStatus::Importing])->save();

        $this->travel(9)->minutes();
        $this->assertSame(0, $this->scan()['recovered']);
        $this->assertSame(InboxItemStatus::Importing, $item->refresh()->status);
    }

    public function test_same_content_again_creates_a_new_item_marked_as_probable_duplicate(): void
    {
        $this->drop('a.txt', 'stejný obsah');
        $this->scan();
        $this->drop('b.txt', 'stejný obsah');
        $this->scan();
        $this->drop('a.txt', 'stejný obsah', 60);
        $this->scan();

        $items = InboxItem::query()->orderBy('id')->get()->all();
        $this->assertCount(3, $items);
        [$first, $second, $third] = $items;
        $this->assertNull($first->duplicate_of_item_id);
        $this->assertSame($first->id, $second->duplicate_of_item_id);
        $this->assertSame($first->id, $third->duplicate_of_item_id);
        $this->assertSame([InboxItemStatus::New, InboxItemStatus::New, InboxItemStatus::New], array_map(fn (InboxItem $item) => $item->status, $items), 'A duplicate is never blocked.');
    }

    public function test_dangerous_names_are_cleaned_in_the_archive_and_kept_as_user_content(): void
    {
        $long = str_repeat('dlouhý-název-', 15).'.txt';
        $this->drop("ridici\x01\x1Fznaky.txt", 'obsah a');
        $this->drop('<img src=x onerror=alert(1)>.txt', 'obsah b');
        $this->drop($long, 'obsah c');
        $this->drop("neplatne-\xff\xfe.txt", 'obsah d');

        $this->scan();

        $items = InboxItem::query()->get()->keyBy('original_name');
        $this->assertCount(4, $items);
        $this->assertArrayHasKey('ridiciznaky.txt', $items->all());
        $this->assertArrayHasKey('<img src=x onerror=alert(1)>.txt', $items->all());
        foreach ($items as $item) {
            $this->assertSame(InboxItemStatus::New, $item->status, $item->original_name.' '.$item->error_code?->value);
            $name = basename((string) $item->archive_path);
            $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F\/\\\\]/', $name);
            $this->assertLessThanOrEqual(16 + 9 + 100, mb_strlen($name));
            $this->assertStringEndsWith('.txt', $name);
            $this->assertTrue(mb_check_encoding($item->original_name, 'UTF-8'));
        }
        $this->assertSame([], $this->rootFiles());
    }

    public function test_configuration_errors_do_nothing_and_are_reported(): void
    {
        $this->drop('a.txt', 'obsah');

        foreach ([
            [['contexico.inbox.path' => 'relativni/cesta'], 'inbox', 'not_absolute'],
            [['contexico.inbox.path' => $this->inbox.'/neexistuje'], 'inbox', 'missing'],
            [['contexico.inbox.processed_path' => $this->inbox.'/archiv', 'contexico.inbox.rejected_path' => $this->inbox.'/archiv'], 'rejected', 'same_as_processed'],
            [['contexico.inbox.processed_path' => $this->inbox], 'processed', 'same_as_inbox'],
            [['contexico.inbox.archive_depth' => 'year'], 'archive_depth', 'invalid'],
        ] as [$config, $target, $code]) {
            $saved = config('contexico.inbox');
            config($config);

            $summary = $this->scan();

            $this->assertSame('config_error', $summary['result'], $code);
            $this->assertContains(['target' => $target, 'code' => $code], app(InboxConfig::class)->problems(), $code);
            $this->assertSame('config_error', Cache::get(InboxScanner::LAST_RUN)['result']);
            config(['contexico.inbox' => $saved]);
        }

        $this->assertSame(0, InboxItem::query()->count());
        $this->assertSame(['a.txt'], $this->rootFiles());
    }

    public function test_folder_that_is_not_writable_is_a_configuration_error(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores permissions');
        }
        $this->drop('a.txt', 'obsah');
        $this->scan();
        $this->drop('b.txt', 'obsah');
        chmod($this->inbox, 0555);

        $this->assertSame('config_error', $this->scan()['result']);
        $this->assertContains(['target' => 'inbox', 'code' => 'not_writable'], app(InboxConfig::class)->problems());
        chmod($this->inbox, 0775);
        $this->assertSame(['b.txt'], $this->rootFiles());
    }

    public function test_disabled_import_does_nothing_without_an_error(): void
    {
        $this->drop('a.txt', 'obsah');

        foreach ([['contexico.inbox.enabled' => false], ['contexico.inbox.enabled' => true, 'contexico.inbox.path' => '']] as $config) {
            config($config);
            $summary = $this->scan();
            $this->assertSame(['result' => 'disabled', 'imported' => 0], ['result' => $summary['result'], 'imported' => $summary['imported']]);
        }

        $this->assertSame(0, InboxItem::query()->count());
        $this->assertSame(['a.txt'], $this->rootFiles());
    }

    public function test_take_over_and_failure_are_audited_as_system_events_without_paths(): void
    {
        $this->drop('dobry.txt', 'obsah');
        $this->dropFixture('program.exe', 'spatny.pdf');

        $this->scan();

        $events = AuditEvent::query()->where('subject_type', 'inbox_item')->orderBy('id')->get();
        $this->assertEqualsCanonicalizing([AuditEventType::InboxItemImported->value, AuditEventType::InboxItemFailed->value], $events->pluck('event')->all());
        foreach ($events as $event) {
            $this->assertNull($event->actor_id);
            $this->assertNull($event->ip_address);
            $json = (string) json_encode($event->context);
            $this->assertStringNotContainsString($this->inbox, $json);
            $this->assertStringNotContainsString('_zpracovano', $json);
            $this->assertStringNotContainsString('_odmitnuto', $json);
        }
        $imported = $events->firstWhere('event', AuditEventType::InboxItemImported->value);
        $this->assertSame(['item_id', 'size', 'mime_type'], array_keys((array) $imported?->context));
        $failed = $events->firstWhere('event', AuditEventType::InboxItemFailed->value);
        $this->assertSame(['item_id' => $failed?->subject_id, 'error_code' => 'unsupported_type'], $failed?->context);
    }

    public function test_command_prints_a_summary_and_is_scheduled_every_minute_without_overlapping(): void
    {
        $this->drop('a.txt', 'obsah');
        $this->dropFixture('program.exe', 'b.pdf');

        $this->assertSame(0, Artisan::call('contexico:inbox-scan'));
        $this->assertStringContainsString('Taken over: 1, rejected: 1', Artisan::output());
        $this->assertSame(0, Artisan::call('contexico:inbox-scan', ['--limit' => 5]));
        $this->assertStringContainsString('Taken over: 0', Artisan::output());
        config(['contexico.inbox.enabled' => false]);
        $this->assertSame(0, Artisan::call('contexico:inbox-scan'));
        $this->assertStringContainsString('disabled', Artisan::output());

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'contexico:inbox-scan'));
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->runInBackground);
    }
}
