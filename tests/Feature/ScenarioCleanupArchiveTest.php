<?php

namespace Tests\Feature;

use App\Enums\InboxItemStatus;
use App\Models\ArchiveCheckRun;
use App\Models\Document;
use App\Models\InboxItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 29, part B (T15, decision 6): scripts/scenario-cleanup.php removes the findings of archive checks of the
 * attachments and incoming items it removes (otherwise their foreign keys stop it), never the runs and never other
 * findings; and of the archives of incoming files only the originals of the items it removes, in _zpracovano and
 * _odmitnuto: the originals of people's items and of the items of a scenario file that failed stay, and so do the
 * archive directories. The script runs as after the user tests, here only on the test database (committed data).
 */
class ScenarioCleanupArchiveTest extends TestCase
{
    use CommitsFulltextData;

    private string $directory;

    private function item(string $name, string $status, ?string $kind, ?string $path, ?string $key = null): int
    {
        return (int) DB::table('inbox_items')->insertGetId([
            'status' => $status, 'original_name' => $name, 'source_name' => $name, 'source_fingerprint' => hash('sha256', $name), 'archive_kind' => $kind, 'archive_path' => $path,
            'storage_key' => $key, 'size_bytes' => $key === null ? null : 4, 'sha256' => $key === null ? null : hash('sha256', 'data'), 'attempts' => 0,
            'imported_at' => $key === null ? null : Carbon::now(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
    }

    private function original(string $archive, string $path): string
    {
        $file = "{$this->directory}/scenario-inbox/$archive/$path";
        File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, 'original');

        return $file;
    }

    private function stored(string $key): string
    {
        $file = "{$this->directory}/documents/$key";
        File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, 'data');

        return $file;
    }

    private function finding(int $run, ?int $file, ?int $item): int
    {
        return (int) DB::table('archive_check_findings')->insertGetId(['run_id' => $run, 'kind' => 'file_missing', 'severity' => 'error', 'document_file_id' => $file, 'inbox_item_id' => $item, 'created_at' => Carbon::now()]);
    }

    private function cleanup(Carbon $since, string $failedFile): string
    {
        file_put_contents("{$this->directory}/report.json", (string) json_encode(['suites' => [
            ['file' => '40-archive-check.spec.ts', 'specs' => [['file' => '40-archive-check.spec.ts', 'tests' => [['results' => [['status' => 'passed']]]]]]],
            ['file' => "$failedFile-other.spec.ts", 'specs' => [['file' => "$failedFile-other.spec.ts", 'tests' => [['results' => [['status' => 'failed']]]]]]],
        ]]));
        $process = new Process(['php', base_path('scripts/scenario-cleanup.php'), $since->toIso8601String(), "{$this->directory}/runs.txt", "{$this->directory}/report.json"], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mariadb', 'DB_DATABASE' => 'contexico_test', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'array',
            'INBOX_PATH' => "{$this->directory}/scenario-inbox", 'INBOX_PROCESSED_PATH' => '', 'INBOX_REJECTED_PATH' => '', 'MODULES_PATH' => '',
            'DOCUMENTS_STORAGE_ROOT' => "{$this->directory}/documents", 'THUMBNAILS_STORAGE_ROOT' => "{$this->directory}/thumbnails",
        ]);
        $process->mustRun();

        return $process->getOutput();
    }

    public function test_the_cleanup_removes_the_findings_and_only_the_originals_of_the_scenario_items_it_removes(): void
    {
        $since = Carbon::now()->subMinute();
        $token = (string) random_int(10_000_000_000, 99_999_999_999);
        $this->directory = sys_get_temp_dir().'/contexico-cleanup-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents("{$this->directory}/runs.txt", $token."\n");

        try {
            $processed = InboxItem::ARCHIVE_PROCESSED;
            $runItem = $this->item("faktura-{$token}40.pdf", InboxItemStatus::New->value, $processed, '2026/11/run40.pdf', 'aa/run40-item');
            $runOriginal = $this->original('_zpracovano', '2026/11/run40.pdf');
            $runStored = $this->stored('aa/run40-item');
            $rejected = $this->item("hodnoty-{$token}40.csv", InboxItemStatus::Failed->value, InboxItem::ARCHIVE_REJECTED, '2026/11/run40.csv');
            $rejectedOriginal = $this->original('_odmitnuto', '2026/11/run40.csv');
            $this->item("rozpracovano-{$token}40.pdf", InboxItemStatus::Importing->value, $processed, '2026/11/never-moved.pdf');
            $failedItem = $this->item("faktura-{$token}41.pdf", InboxItemStatus::New->value, $processed, '2026/11/run41.pdf', 'bb/run41-item');
            $failedOriginal = $this->original('_zpracovano', '2026/11/run41.pdf');
            $human = $this->item('faktura_01_2026.pdf', InboxItemStatus::New->value, $processed, '2026/11/human.pdf', 'cc/human-item');
            $humanOriginal = $this->original('_zpracovano', '2026/11/human.pdf');
            $humanRejected = $this->original('_odmitnuto', '2026/10/human.csv');

            $document = Document::factory()->create(['name' => "Doklad {$token}40"]);
            $attachment = (int) DB::table('document_files')->insertGetId(['document_id' => $document->id, 'original_name' => 'a.pdf', 'storage_key' => 'dd/run40-file', 'sha256' => hash('sha256', 'data'),
                'size' => 4, 'mime_type' => 'application/pdf', 'uploaded_by' => $document->created_by, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            $this->stored('dd/run40-file');
            $kept = Document::factory()->create(['name' => 'Doklad člověka']);
            $keptAttachment = (int) DB::table('document_files')->insertGetId(['document_id' => $kept->id, 'original_name' => 'b.pdf', 'storage_key' => 'ee/human-file', 'sha256' => hash('sha256', 'data'),
                'size' => 4, 'mime_type' => 'application/pdf', 'uploaded_by' => $kept->created_by, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

            $run = new ArchiveCheckRun;
            $run->forceFill(['kind' => 'full', 'source' => 'terminal', 'status' => ArchiveCheckRun::DONE, 'phase' => 'done', 'counts' => [], 'started_at' => Carbon::now(), 'finished_at' => Carbon::now()])->save();
            $this->finding($run->id, $attachment, null);
            $this->finding($run->id, null, $runItem);
            $keptFindings = [$this->finding($run->id, $keptAttachment, null), $this->finding($run->id, null, $failedItem), $this->finding($run->id, null, $human), $this->finding($run->id, null, null)];

            $output = $this->cleanup($since, '41');

            $this->assertStringContainsString('keeping data of failed scenario file 41-*.spec.ts', $output);
            $this->assertStringContainsString('documents 1,', $output);
            $this->assertStringContainsString('incoming items 3,', $output);
            $this->assertStringContainsString('originals 2', $output);
            $this->assertEqualsCanonicalizing($keptFindings, DB::table('archive_check_findings')->pluck('id')->map(fn ($id) => (int) $id)->all(), 'Only the findings of the removed rows go.');
            $this->assertSame(1, ArchiveCheckRun::query()->count(), 'Runs have no run code and stay.');
            $this->assertEqualsCanonicalizing([$failedItem, $human], DB::table('inbox_items')->pluck('id')->map(fn ($id) => (int) $id)->all());
            $this->assertFalse(DB::table('inbox_items')->where('id', $rejected)->exists());
            $this->assertFileDoesNotExist($runOriginal);
            $this->assertFileDoesNotExist($rejectedOriginal);
            $this->assertFileDoesNotExist($runStored);
            $this->assertFileExists($failedOriginal, 'The original of an item of the failed file stays for the investigation.');
            $this->assertFileExists($humanOriginal, 'The original of an item a person imported stays.');
            $this->assertFileExists($humanRejected);
            $this->assertDirectoryDoesNotExist("{$this->directory}/scenario-inbox/_odmitnuto/2026/11", 'An emptied month goes.');
            $this->assertDirectoryExists("{$this->directory}/scenario-inbox/_odmitnuto/2026/10");
            $this->assertDirectoryExists("{$this->directory}/scenario-inbox/_zpracovano/2026/11");
        } finally {
            File::deleteDirectory($this->directory);
        }
    }
}
