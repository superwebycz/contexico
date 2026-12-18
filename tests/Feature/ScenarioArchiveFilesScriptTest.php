<?php

namespace Tests\Feature;

use App\Enums\InboxItemStatus;
use App\Models\Document;
use App\Models\InboxItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 29, part E (T15): the helper of the visible scenarios of file 40, tests/scenarios/support/archive-files.php,
 * hides and restores stored files and sets up the states the archive check reports only for data of this run of file
 * 40 (the run code RUN40 in the name, created after the start of the run); anything else is refused and left as it
 * is. The script runs as the scenarios run it, here only on the test database (committed data) with temporary storage
 * roots and a temporary folder of hidden files (SCENARIO_ARCHIVE_HIDDEN).
 */
class ScenarioArchiveFilesScriptTest extends TestCase
{
    use CommitsFulltextData;

    private string $directory;

    private string $run;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/contexico-archive-files-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->run = Carbon::now('UTC')->subMinutes(10)->format('mdHis');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    /**
     * Runs the helper like the scenarios do and returns its process.
     */
    private function script(string ...$arguments): Process
    {
        $process = new Process(['php', base_path('tests/scenarios/support/archive-files.php'), ...$arguments], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mariadb', 'DB_DATABASE' => 'contexico_test', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'array',
            'INBOX_PATH' => '', 'MODULES_PATH' => '', 'THUMBNAILS_ENABLED' => 'true',
            'DOCUMENTS_STORAGE_ROOT' => "{$this->directory}/documents", 'THUMBNAILS_STORAGE_ROOT' => "{$this->directory}/thumbnails", 'SCENARIO_ARCHIVE_HIDDEN' => "{$this->directory}/hidden",
            'SCENARIO_RUN_TOKENS' => "{$this->directory}/scenario-runs.txt",
        ]);
        $process->run();

        return $process;
    }

    /**
     * The JSON answer of the helper.
     *
     * @return array<string, mixed>
     */
    private function answer(Process $process): array
    {
        $answer = json_decode(trim($process->getOutput()), true);
        $this->assertIsArray($answer, $process->getOutput().$process->getErrorOutput());

        return $answer;
    }

    private function key(string $prefix): string
    {
        return $prefix.'/'.fake()->uuid();
    }

    private function stored(string $key, string $content = 'stored file'): string
    {
        $path = "{$this->directory}/documents/$key";
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, $content);

        return $path;
    }

    private function hidden(string $key): string
    {
        return "{$this->directory}/hidden/$key";
    }

    /**
     * An attachment of a new document with the given name and time, its stored file and a done text.
     */
    private function attachment(string $documentName, ?Carbon $created = null, ?string $key = null, string $mime = 'application/pdf'): int
    {
        $created ??= Carbon::now();
        $document = Document::factory()->create(['name' => $documentName, 'created_at' => $created, 'updated_at' => $created]);
        $key ??= $this->key('ab');
        if (! is_file("{$this->directory}/documents/$key")) {
            $this->stored($key);
        }
        $id = (int) DB::table('document_files')->insertGetId([
            'document_id' => $document->id, 'original_name' => 'smlouva.pdf', 'storage_key' => $key, 'sha256' => hash('sha256', 'stored file'), 'size' => 11, 'mime_type' => $mime,
            'uploaded_by' => $document->created_by, 'created_at' => $created, 'updated_at' => $created,
        ]);
        DB::table('document_file_texts')->insert(['document_file_id' => $id, 'status' => 'done', 'attempts' => 1, 'content' => 'text', 'created_at' => $created, 'updated_at' => $created]);

        return $id;
    }

    /**
     * A new incoming item with the given name and its stored file.
     */
    private function item(string $name, ?string $key = null, ?Carbon $created = null): int
    {
        $created ??= Carbon::now();
        $key ??= $this->key('cd');
        if (! is_file("{$this->directory}/documents/$key")) {
            $this->stored($key);
        }

        return (int) DB::table('inbox_items')->insertGetId([
            'status' => InboxItemStatus::New->value, 'original_name' => $name, 'source_name' => $name, 'source_fingerprint' => hash('sha256', $name), 'archive_kind' => InboxItem::ARCHIVE_PROCESSED,
            'archive_path' => '2026/11/'.$name, 'mime_type' => 'text/plain', 'storage_key' => $key, 'size_bytes' => 11, 'sha256' => hash('sha256', 'stored file'), 'attempts' => 0,
            'imported_at' => $created, 'created_at' => $created, 'updated_at' => $created,
        ]);
    }

    private function storageKeyOf(int $file): string
    {
        return (string) DB::table('document_files')->where('id', $file)->value('storage_key');
    }

    public function test_the_helper_refuses_data_that_is_not_of_this_run_of_file_40_and_changes_nothing(): void
    {
        $refused = [
            'a document of a person' => ['file', $this->attachment('Smlouva s dodavatelem')],
            'a document of another scenario file' => ['file', $this->attachment("Doklad {$this->run}411")],
            'a document of another run' => ['file', $this->attachment('Doklad '.Carbon::now('UTC')->subDay()->format('mdHis').'401')],
            'a document created before the run' => ['file', $this->attachment("Doklad {$this->run}402", Carbon::now()->subHour())],
            'an incoming item of a person' => ['item', $this->item('faktura.txt')],
            'an incoming item of another scenario file' => ['item', $this->item("chybi_{$this->run}415.txt")],
        ];
        $shared = $this->key('ef');
        $refused['a run attachment that shares its file with an item of a person'] = ['file', $this->attachment("Doklad {$this->run}403", null, $shared), ['hide', 'restore']];
        $this->item('sken.txt', $shared);
        DB::table('document_files')->update(['thumbnail' => DB::raw("concat('files/', id, '.png')")]);
        foreach (DB::table('document_files')->pluck('id') as $file) {
            File::ensureDirectoryExists("{$this->directory}/thumbnails/files");
            file_put_contents("{$this->directory}/thumbnails/files/$file.png", 'png');
        }

        foreach ($refused as $case => $subject) {
            [$kind, $id] = $subject;
            $key = $kind === 'file' ? $this->storageKeyOf($id) : (string) DB::table('inbox_items')->where('id', $id)->value('storage_key');
            foreach ($subject[2] ?? ['hide', 'restore', 'drop-thumbnail', 'stuck'] as $command) {
                $process = $this->script($command, $this->run, $kind, (string) $id);
                $this->assertSame(1, $process->getExitCode(), "$case: $command");
                $this->assertSame(['ok' => false, 'command' => $command], array_slice($this->answer($process), 0, 2), "$case: $command");
            }
            $this->assertFileExists("{$this->directory}/documents/$key", "$case: the stored file stays in place");
        }
        $this->assertDirectoryDoesNotExist("{$this->directory}/hidden", 'Nothing was hidden.');
        $this->assertCount(DB::table('document_files')->count(), glob("{$this->directory}/thumbnails/files/*.png") ?: [], 'No thumbnail was deleted.');
        $this->assertSame(['done'], DB::table('document_file_texts')->distinct()->pluck('status')->all(), 'No text was changed.');
        $this->assertStringContainsString('does not belong to a document of this run of file 40', $this->script('hide', $this->run, 'file', (string) $refused['a document of a person'][1])->getOutput());
        $this->assertStringContainsString('the stored file is shared with incoming item #', $this->script('hide', $this->run, 'file', (string) $refused['a run attachment that shares its file with an item of a person'][1])->getOutput());

        foreach ([['hide', '1325000000', 'file', '1'], ['hide', $this->run, 'document', '1'], ['hide', $this->run, 'file', 'x'], ['delete', $this->run, 'file', '1'], ['thumbnails', 'RUN']] as $wrong) {
            $process = $this->script(...$wrong);
            $this->assertSame(2, $process->getExitCode(), implode(' ', $wrong));
            $this->assertFalse($this->answer($process)['ok']);
        }
        $this->assertSame(1, $this->script('hide', $this->run, 'file', '999999')->getExitCode(), 'An attachment that does not exist.');
    }

    public function test_hide_and_restore_move_the_stored_file_of_a_run_attachment_and_item_out_of_the_storage_and_back(): void
    {
        $file = $this->attachment("Doklad {$this->run}401");
        $key = $this->storageKeyOf($file);
        file_put_contents("{$this->directory}/documents/$key", 'original content');

        $hide = $this->script('hide', $this->run, 'file', (string) $file);
        $this->assertSame(0, $hide->getExitCode(), $hide->getOutput().$hide->getErrorOutput());
        $this->assertSame(['ok' => true, 'command' => 'hide', 'subject' => "file #$file", 'hidden' => true], $this->answer($hide));
        $this->assertFileDoesNotExist("{$this->directory}/documents/$key");
        $this->assertSame('original content', file_get_contents($this->hidden($key)));
        $this->assertTrue($this->answer($this->script('hide', $this->run, 'file', (string) $file))['already'], 'Hiding twice changes nothing.');

        $restore = $this->script('restore', $this->run, 'file', (string) $file);
        $this->assertSame(0, $restore->getExitCode(), $restore->getOutput());
        $this->assertSame(['ok' => true, 'command' => 'restore', 'subject' => "file #$file", 'restored' => true], $this->answer($restore));
        $this->assertSame('original content', file_get_contents("{$this->directory}/documents/$key"));
        $this->assertSame([], glob("{$this->directory}/hidden/*") ?: [], 'The empty folders of hidden files are removed.');
        $this->assertTrue($this->answer($this->script('restore', $this->run, 'file', (string) $file))['already']);

        $this->assertSame(0, $this->script('hide', $this->run, 'file', (string) $file)->getExitCode());
        $this->stored($key, 'another file');
        $overwrite = $this->script('restore', $this->run, 'file', (string) $file);
        $this->assertSame(1, $overwrite->getExitCode());
        $this->assertStringContainsString('is in place; its hidden copy is kept', $overwrite->getOutput());
        $this->assertSame('another file', file_get_contents("{$this->directory}/documents/$key"), 'A file in its place is never overwritten.');
        $this->assertSame('original content', file_get_contents($this->hidden($key)));
        unlink("{$this->directory}/documents/$key");

        $item = $this->item("chybi_{$this->run}402.txt");
        $itemKey = (string) DB::table('inbox_items')->where('id', $item)->value('storage_key');
        $this->assertSame(0, $this->script('hide', $this->run, 'item', (string) $item)->getExitCode());
        $this->assertFileDoesNotExist("{$this->directory}/documents/$itemKey");
        File::ensureDirectoryExists("{$this->directory}/hidden/aa");
        file_put_contents("{$this->directory}/hidden/aa/".fake()->uuid(), 'not a stored file of anybody');

        $all = $this->script('restore-all');
        $this->assertSame(0, $all->getExitCode(), $all->getOutput().$all->getErrorOutput());
        $this->assertSame(['ok' => true, 'command' => 'restore-all', 'restored' => 2, 'left' => 1], $this->answer($all));
        $this->assertSame('original content', file_get_contents("{$this->directory}/documents/$key"));
        $this->assertFileExists("{$this->directory}/documents/$itemKey");
        $this->assertCount(1, glob("{$this->directory}/hidden/aa/*") ?: [], 'A hidden file nobody refers to stays.');
    }

    public function test_drop_thumbnail_stuck_and_the_scope_of_missing_thumbnails_set_up_and_read_the_states_of_the_archive_check(): void
    {
        $file = $this->attachment("Doklad {$this->run}401");
        $other = $this->attachment('Faktura člověka');
        $this->attachment('Text člověka', null, null, 'text/plain');
        DB::table('document_files')->whereIn('id', [$file, $other])->update(['thumbnail' => DB::raw("concat('files/', id, '.png')")]);
        File::ensureDirectoryExists("{$this->directory}/thumbnails/files");
        file_put_contents("{$this->directory}/thumbnails/files/$file.png", 'png');
        file_put_contents("{$this->directory}/thumbnails/files/$other.png", 'png');

        $this->assertSame(['ok' => true, 'command' => 'thumbnails', 'enabled' => true, 'total' => 0, 'run' => 0, 'other' => 0, 'people' => 0], $this->answer($this->script('thumbnails', $this->run)));
        $drop = $this->script('drop-thumbnail', $this->run, 'file', (string) $file);
        $this->assertSame(0, $drop->getExitCode(), $drop->getOutput().$drop->getErrorOutput());
        $this->assertSame(['ok' => true, 'command' => 'drop-thumbnail', 'subject' => "file #$file", 'dropped' => true], $this->answer($drop));
        $this->assertFileDoesNotExist("{$this->directory}/thumbnails/files/$file.png");
        $this->assertFileExists("{$this->directory}/thumbnails/files/$other.png");
        $this->assertSame("files/$file.png", DB::table('document_files')->where('id', $file)->value('thumbnail'), 'The column stays.');
        $this->assertTrue($this->answer($this->script('drop-thumbnail', $this->run, 'file', (string) $file))['already']);
        $this->assertSame(['ok' => true, 'command' => 'thumbnails', 'enabled' => true, 'total' => 1, 'run' => 1, 'other' => 0, 'people' => 0], $this->answer($this->script('thumbnails', $this->run)));
        DB::table('document_files')->where('id', $other)->update(['thumbnail' => null]);
        $this->item('sken.png');
        DB::table('inbox_items')->update(['mime_type' => 'image/png']);
        $this->assertSame(['ok' => true, 'command' => 'thumbnails', 'enabled' => true, 'total' => 3, 'run' => 1, 'other' => 2, 'people' => 2], $this->answer($this->script('thumbnails', $this->run)), 'A text file needs no thumbnail.');
        $earlier = Carbon::now('UTC')->subMinutes(20)->format('mdHis');
        $this->attachment("Poškozené PDF {$earlier}091");
        $this->item("sken_{$earlier}412.png");
        $this->attachment("Starší faktura {$earlier}093", Carbon::now()->subHours(2));
        DB::table('inbox_items')->update(['mime_type' => 'image/png']);
        $this->assertSame(['ok' => true, 'command' => 'thumbnails', 'enabled' => true, 'total' => 6, 'run' => 1, 'other' => 5, 'people' => 5], $this->answer($this->script('thumbnails', $this->run)), 'A name of a token not listed is data of people.');
        file_put_contents("{$this->directory}/scenario-runs.txt", "{$this->run}\n{$earlier}\n");
        $this->assertSame(['ok' => true, 'command' => 'thumbnails', 'enabled' => true, 'total' => 6, 'run' => 1, 'other' => 5, 'people' => 3], $this->answer($this->script('thumbnails', $this->run)), 'Data of other files of listed runs is not data of people, unless it is older than the run.');

        $stuck = $this->script('stuck', $this->run, 'file', (string) $file);
        $this->assertSame(0, $stuck->getExitCode(), $stuck->getOutput().$stuck->getErrorOutput());
        $row = DB::table('document_file_texts')->where('document_file_id', $file)->first();
        $this->assertNotNull($row);
        $this->assertSame('processing', $row->status);
        $this->assertNull($row->finished_at);
        $this->assertEqualsWithDelta(7200, Carbon::parse((string) $row->updated_at)->diffInSeconds(Carbon::now(), true), 60);
        $this->assertEqualsWithDelta(7200, Carbon::parse((string) $row->started_at)->diffInSeconds(Carbon::now(), true), 60);
        $this->assertSame(['done'], DB::table('document_file_texts')->where('document_file_id', '!=', $file)->distinct()->pluck('status')->all(), 'Only the text of the run attachment changes.');

        $item = $this->item("chybi_{$this->run}403.txt");
        $none = $this->script('stuck', $this->run, 'item', (string) $item);
        $this->assertSame(1, $none->getExitCode());
        $this->assertStringContainsString("item #$item has no record of its text", $none->getOutput());
        $this->assertStringContainsString("item #$item has no thumbnail", $this->script('drop-thumbnail', $this->run, 'item', (string) $item)->getOutput());
    }
}
