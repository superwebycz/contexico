<?php

namespace Tests\Feature;

use App\Enums\InboxItemStatus;
use App\Models\ArchiveCheckRun;
use App\Storage\DocumentStorage;
use App\Storage\FilesystemDocumentStorage;
use App\Storage\StorageUnavailableException;
use App\System\ArchiveCheck;
use App\System\ArchiveQuarantine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\BuildsArchive;
use Tests\Fakes\FailingDocumentStorage;
use Tests\Fakes\ScriptedDocumentStorage;
use Tests\TestCase;

/**
 * Milestone 29, part B (T10): contexico:archive-check in the terminal. Exit code 1 only for an error, 0 for warnings
 * and information, 2 while a check runs; options that do not fit are refused before any work; keys of orphan files
 * only in this terminal. --quarantine moves orphans older than an hour into _quarantine/<date>/ within its cap, asks
 * the database and the age again right before each move, never moves a referenced file and never changes the database.
 */
class CheckArchiveCommandTest extends TestCase
{
    use BuildsArchive, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.inbox.enabled' => false, 'contexico.thumbnails.enabled' => false]);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function command(array $options = []): PendingCommand
    {
        $command = $this->artisan('contexico:archive-check', $options);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    /**
     * A snapshot of what the quarantine must never change.
     *
     * @return array{list<mixed>, list<mixed>}
     */
    private function database(): array
    {
        return [array_values(DB::table('document_files')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all()), array_values(DB::table('inbox_items')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all())];
    }

    public function test_a_clean_archive_ends_with_zero_and_prints_the_summary(): void
    {
        $this->attachment('content');

        $this->command(['--full' => true])->expectsOutputToContain('Úplná kontrola archivu č.')->expectsOutputToContain('Ověřen obsah 1 souborů')
            ->expectsOutputToContain('Kontrola nic nenašla.')->expectsOutputToContain('Chyby: 0, varování: 0.')->assertExitCode(0)->run();

        $this->assertSame([ArchiveCheckRun::FULL, 'terminal', null, ArchiveCheckRun::DONE], [ArchiveCheckRun::query()->sole()->kind, ArchiveCheckRun::query()->sole()->source, ArchiveCheckRun::query()->sole()->hash_limit_bytes, ArchiveCheckRun::query()->sole()->status]);
    }

    public function test_an_error_ends_with_one_and_warnings_alone_with_zero_and_nothing_is_deleted(): void
    {
        $orphan = $this->archiveKey();
        Storage::disk('documents')->put($orphan, 'orphan');
        $this->ageFile($orphan, 7200);
        $this->attachment('kept');

        $this->command(['--limit' => '0'])->expectsOutputToContain('bez ověření obsahu')->expectsOutputToContain('Osiřelé soubory: 1')->expectsOutputToContain('Chyby: 0, varování: 1.')->assertExitCode(0)->run();
        $this->assertSame([0, 0], [ArchiveCheckRun::query()->latest('id')->firstOrFail()->hash_limit_bytes, ArchiveCheckRun::query()->latest('id')->firstOrFail()->files_done]);

        $this->attachment('missing', stored: false);
        app()->setLocale('en');
        $this->command()->expectsOutputToContain('File missing: 1')->expectsOutputToContain('Orphan files: 1')->expectsOutputToContain('Errors: 1, warnings: 1.')->assertExitCode(1)->run();
        app()->setLocale('cs');

        Storage::disk('documents')->assertExists($orphan);
        $this->assertSame(2, DB::table('document_files')->count());
        $this->assertSame(2 * ArchiveCheck::GB, ArchiveCheckRun::query()->latest('id')->firstOrFail()->hash_limit_bytes, 'Without options: the automatic nightly amount.');
    }

    public function test_a_running_check_ends_with_two_and_starts_nothing(): void
    {
        $running = app(ArchiveCheck::class)->start(ArchiveCheckRun::LIGHT, 'admin', 0);
        $this->assertNotNull($running);

        $this->command()->expectsOutputToContain("Kontrola archivu už běží (č. {$running->id}).")->assertExitCode(2)->run();

        $this->assertSame(1, ArchiveCheckRun::query()->count());
    }

    public function test_the_keys_of_orphans_are_listed_only_in_the_terminal(): void
    {
        $orphan = $this->archiveKey();
        Storage::disk('documents')->put($orphan, 'orphan!');
        $this->ageFile($orphan, 3 * 3600);
        $log = Log::spy();

        $this->command(['--list-orphans' => true, '--limit' => '0'])->expectsOutputToContain('Osiřelé soubory (klíč, velikost, stáří):')->expectsOutputToContain("$orphan  7 B  3 h")->assertExitCode(0)->run();
        $this->command(['--limit' => '0'])->doesntExpectOutputToContain($orphan)->assertExitCode(0)->run();

        $this->assertStringNotContainsString($orphan, (string) json_encode([DB::table('archive_check_runs')->get(), DB::table('archive_check_findings')->get()]));
        $log->shouldNotHaveReceived('info');
        $log->shouldNotHaveReceived('warning');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusedOptions(): array
    {
        return [
            'quarantine with full' => [['--quarantine' => true, '--full' => true], 'Volbu --quarantine nelze kombinovat s --full, --limit ani --list-orphans.'],
            'quarantine with limit' => [['--quarantine' => true, '--limit' => '1'], 'Volbu --quarantine nelze kombinovat s --full, --limit ani --list-orphans.'],
            'quarantine with the list' => [['--quarantine' => true, '--list-orphans' => true], 'Volbu --quarantine nelze kombinovat s --full, --limit ani --list-orphans.'],
            'max without quarantine' => [['--max' => '5'], 'Volba --max platí jen s --quarantine a musí být kladné celé číslo.'],
            'max zero' => [['--quarantine' => true, '--max' => '0'], 'Volba --max platí jen s --quarantine a musí být kladné celé číslo.'],
            'max not a number' => [['--quarantine' => true, '--max' => 'all'], 'Volba --max platí jen s --quarantine a musí být kladné celé číslo.'],
            'full with limit' => [['--full' => true, '--limit' => '3'], 'Volby --full a --limit nelze kombinovat.'],
            'negative limit' => [['--limit' => '-1'], 'Volba --limit musí být celé číslo 0 nebo větší (GB).'],
            'fractional limit' => [['--limit' => '1.5'], 'Volba --limit musí být celé číslo 0 nebo větší (GB).'],
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    #[DataProvider('refusedOptions')]
    public function test_options_that_do_not_fit_are_refused_before_any_work(array $options, string $message): void
    {
        $orphan = $this->archiveKey();
        Storage::disk('documents')->put($orphan, 'orphan');
        $this->ageFile($orphan, 7200);

        $this->command($options)->expectsOutputToContain($message)->assertExitCode(1)->run();

        $this->assertSame(0, ArchiveCheckRun::query()->count());
        Storage::disk('documents')->assertExists($orphan);
    }

    public function test_the_quarantine_moves_only_old_orphans_within_its_cap_and_never_changes_the_database(): void
    {
        Carbon::setTestNow('2026-11-25 10:00:00');
        $disk = Storage::disk('documents');
        $this->attachment('active');
        $this->attachment('removed', ['removed_at' => Carbon::now()]);
        foreach ([InboxItemStatus::Importing, InboxItemStatus::New, InboxItemStatus::Converted, InboxItemStatus::Discarded, InboxItemStatus::Failed] as $status) {
            $this->inboxItem('item '.$status->value, ['status' => $status->value]);
        }
        foreach (DB::table('document_files')->pluck('storage_key')->merge(DB::table('inbox_items')->pluck('storage_key')) as $key) {
            $this->ageFile((string) $key, 30 * 86400);
        }
        $orphans = ['ab/one', 'cd/two', 'ef/three', 'stray-in-root'];
        foreach ($orphans as $orphan) {
            $disk->put($orphan, 'orphan');
            $this->ageFile($orphan, 2 * 3600);
        }
        $disk->put('ab/young', 'young');
        $this->ageFile('ab/young', 30 * 60);
        $database = $this->database();
        $log = Log::spy();

        $this->command(['--quarantine' => true, '--max' => '2'])->expectsOutputToContain('Přesunuto do karantény (_quarantine/2026-11-25/ v úložišti příloh): 2, přeskočeno 0, osiřelých souborů zbývá 2.')->assertExitCode(0)->run();
        $this->assertSame(['ab/one', 'cd/two'], array_values(array_filter($orphans, fn (string $key) => $disk->exists(DocumentStorage::QUARANTINE.'/2026-11-25/'.$key))));
        $this->assertSame('orphan', $disk->get(DocumentStorage::QUARANTINE.'/2026-11-25/ab/one'));
        $disk->assertMissing('ab/one');

        $this->command(['--quarantine' => true])->expectsOutputToContain(': 2, přeskočeno 0, osiřelých souborů zbývá 0.')->assertExitCode(0)->run();
        foreach ($orphans as $orphan) {
            $disk->assertMissing($orphan);
            $disk->assertExists(DocumentStorage::QUARANTINE.'/2026-11-25/'.$orphan);
        }
        $disk->assertExists('ab/young');
        foreach (DB::table('document_files')->pluck('storage_key')->merge(DB::table('inbox_items')->pluck('storage_key')) as $key) {
            $disk->assertExists((string) $key);
        }
        $this->assertSame($database, $this->database(), 'The database never changes.');
        $this->assertSame(0, ArchiveCheckRun::query()->count(), 'The quarantine starts no check.');
        $log->shouldHaveReceived('info')->with('Archive quarantine finished', ['moved' => 2, 'skipped' => 0, 'remaining' => 2])->once();
        $log->shouldHaveReceived('info')->with('Archive quarantine finished', ['moved' => 2, 'skipped' => 0, 'remaining' => 0])->once();

        $this->command(['--limit' => '0'])->expectsOutputToContain('Kontrola nic nenašla.')->assertExitCode(0)->run();
        Carbon::setTestNow();
    }

    public function test_the_quarantine_asks_the_database_and_the_age_again_right_before_a_move(): void
    {
        $storage = new ScriptedDocumentStorage(new FilesystemDocumentStorage(Storage::disk('documents')));
        $this->app->instance(DocumentStorage::class, $storage);
        foreach (['ab/claimed', 'cd/touched', 'ef/moved'] as $orphan) {
            Storage::disk('documents')->put($orphan, 'orphan');
            $this->ageFile($orphan, 2 * 3600);
        }
        $seen = [];
        $storage->before = function (string $method, string $key) use (&$seen) {
            if ($method !== 'lastModified') {
                return;
            }
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            if ($key === 'ab/claimed' && $seen[$key] === 1) {
                $this->attachment('claimed', stored: false, key: 'AB/CLAIMED');
            }
            if ($key === 'cd/touched' && $seen[$key] === 2) {
                touch(Storage::disk('documents')->path($key));
            }
        };

        $this->command(['--quarantine' => true])->expectsOutputToContain(': 1, přeskočeno 2, osiřelých souborů zbývá 0.')->assertExitCode(0)->run();

        Storage::disk('documents')->assertExists('ab/claimed');
        Storage::disk('documents')->assertExists('cd/touched');
        Storage::disk('documents')->assertMissing('ef/moved');
        $this->assertSame(['move:ef/moved'], array_values(array_filter($storage->log, fn (string $entry) => str_starts_with($entry, 'move:'))), 'A key that differs only in case counts as referenced; a file changed meanwhile is too young.');
        $this->assertSame(['ab/claimed' => 1, 'cd/touched' => 2, 'ef/moved' => 2], $seen, 'The age is read again right before a move.');
    }

    public function test_a_check_that_breaks_or_is_stopped_meanwhile_ends_with_one_and_is_marked_failed(): void
    {
        $storage = new ScriptedDocumentStorage(new FilesystemDocumentStorage(Storage::disk('documents')));
        $this->app->instance(DocumentStorage::class, $storage);
        $this->attachment('content');
        $storage->before = function (string $method, string $argument) {
            if ($method === 'keys' && $argument === '00') {
                throw new RuntimeException('/srv/secret/path is gone');
            }
        };
        $log = Log::spy();

        $this->command()->expectsOutputToContain('selhala (RuntimeException)')->doesntExpectOutputToContain('/srv/secret')->assertExitCode(1)->run();
        $this->assertSame([ArchiveCheckRun::FAILED, 'exception'], [ArchiveCheckRun::query()->sole()->status, ArchiveCheckRun::query()->sole()->error]);
        $log->shouldHaveReceived('warning')->with('Archive check failed', Mockery::on(fn (array $context) => $context['exception'] === RuntimeException::class && ! str_contains((string) json_encode($context), 'secret')))->once();

        $storage->before = function (string $method, string $argument) {
            if ($method === 'keys' && $argument === '00') {
                DB::table('archive_check_runs')->where('status', ArchiveCheckRun::RUNNING)->update(['status' => ArchiveCheckRun::FAILED, 'error' => 'interrupted']);
            }
        };
        $this->command()->expectsOutputToContain('selhala (interrupted)')->assertExitCode(1)->run();
    }

    public function test_the_quarantine_skips_files_it_cannot_move_or_read_and_directories_it_cannot_list(): void
    {
        Carbon::setTestNow('2026-11-25 10:00:00');
        $storage = new ScriptedDocumentStorage(new FilesystemDocumentStorage(Storage::disk('documents')));
        $this->app->instance(DocumentStorage::class, $storage);
        $disk = Storage::disk('documents');
        foreach (['ab/taken', 'cd/hidden', 'ef/unknown-age', 'zz/foreign'] as $orphan) {
            $disk->put($orphan, 'orphan');
            $this->ageFile($orphan, 2 * 3600);
        }
        $disk->put(DocumentStorage::QUARANTINE.'/2026-11-25/ab/taken', 'moved before');
        $storage->unlistable = ['cd', 'zz'];
        $storage->before = function (string $method, string $argument) {
            if ($method === 'lastModified' && $argument === 'ef/unknown-age') {
                throw new StorageUnavailableException;
            }
        };

        $this->command(['--quarantine' => true])->expectsOutputToContain(': 0, přeskočeno 1, osiřelých souborů zbývá 0.')->assertExitCode(0)->run();

        $this->assertSame('moved before', $disk->get(DocumentStorage::QUARANTINE.'/2026-11-25/ab/taken'), 'A move never overwrites.');
        foreach (['ab/taken', 'cd/hidden', 'ef/unknown-age', 'zz/foreign'] as $orphan) {
            $disk->assertExists($orphan);
        }
        Carbon::setTestNow();
    }

    public function test_the_quarantine_refuses_a_storage_whose_root_is_gone(): void
    {
        $root = storage_path('framework/testing/quarantine-'.getmypid().'-'.bin2hex(random_bytes(4)));
        $this->app->instance(DocumentStorage::class, new FilesystemDocumentStorage(Storage::build([...config('filesystems.disks.documents'), 'root' => $root])));
        File::deleteDirectory($root);

        $this->command(['--quarantine' => true])->expectsOutputToContain('Úložiště příloh je nedostupné, nic se nepřesunulo.')->assertExitCode(1)->run();
        $this->assertDirectoryDoesNotExist($root);
    }

    public function test_the_quarantine_moves_nothing_when_the_root_cannot_be_listed(): void
    {
        Carbon::setTestNow('2026-11-25 10:00:00');
        $storage = new ScriptedDocumentStorage(new FilesystemDocumentStorage(Storage::disk('documents')));
        $this->app->instance(DocumentStorage::class, $storage);
        $disk = Storage::disk('documents');
        $disk->put('ab/one', 'orphan');
        $this->ageFile('ab/one', 2 * 3600);
        $storage->unlistable = [''];

        $this->command(['--quarantine' => true])->expectsOutputToContain('Úložiště příloh je nedostupné, nic se nepřesunulo.')->assertExitCode(1)->run();

        $disk->assertExists('ab/one');
        $disk->assertMissing(DocumentStorage::QUARANTINE.'/2026-11-25/ab/one');
        $this->assertSame([], array_values(array_filter($storage->log, fn (string $entry) => str_starts_with($entry, 'move:'))), 'The root is listed before the first move, so "nothing was moved" is true.');
        Carbon::setTestNow();
    }

    public function test_the_quarantine_moves_nothing_when_the_storage_is_unavailable(): void
    {
        $this->app->instance(DocumentStorage::class, new FailingDocumentStorage);

        $this->command(['--quarantine' => true])->expectsOutputToContain('Úložiště příloh je nedostupné, nic se nepřesunulo.')->assertExitCode(1)->run();
        $this->assertSame(ArchiveQuarantine::DEFAULT_MAX, 1000);
    }
}
