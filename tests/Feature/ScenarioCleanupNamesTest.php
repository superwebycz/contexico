<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Models\DocumentIdentifier;
use App\Models\RememberedName;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 19, part B3: scripts/scenario-cleanup.php removes the remembered names with the run code of a scenario
 * file that passed (RUN + the two digits of the file in the name, created during the run), with the identifiers they
 * gave; the names of a failed file, of an earlier run and of people stay. The script runs as it does after the user
 * tests, here only on the test database (committed data) and with the inbox, modules and storage paths of the dev
 * instance switched off.
 */
class ScenarioCleanupNamesTest extends TestCase
{
    use BuildsLinks, CommitsFulltextData;

    public function test_the_cleanup_removes_the_remembered_names_of_passed_scenario_files_and_the_identifiers_they_gave(): void
    {
        $since = Carbon::now()->subMinute();
        $token = (string) random_int(10_000_000_000, 99_999_999_999);
        $admin = User::factory()->admin()->create();
        app(AppSettings::class)->set(Request::create('/'), $admin, AppSettings::OUR_COMPANY, [['ico' => '87654321', 'dic' => null]]);
        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        $this->configureLinking($invoice, [$order->id => ['labels' => ['Číslo objednávky']]]);
        $links = app(DocumentLinks::class);
        $names = ['passed' => "Dodavatel {$token}30 s.r.o.", 'failed' => "Dodavatel {$token}31 s.r.o.", 'person' => 'Dodavatel Trvalý s.r.o.', 'earlier' => "Odběratel {$token}30 a.s."];
        foreach (array_values($names) as $i => $name) {
            $this->assertNotNull($links->createName(Request::create('/'), $admin, $name, '1234567'.$i, null));
        }
        RememberedName::query()->where('name', $names['earlier'])->update(['created_at' => $since->copy()->subDay()]);
        $document = $this->linkDocument($admin, $invoice, 'Faktura bez kódu běhu');
        $this->indexedFile($document, "Faktura\nOdběratel: Měřicí odběratel a.s., IČO: 87654321\n".implode("\n", $names)."\n");
        $links->refresh($document);
        $this->assertSame(4, DB::table('document_identifiers')->where('document_id', $document->id)->where('source', DocumentIdentifier::FROM_REMEMBERED)->count());

        $directory = sys_get_temp_dir().'/contexico-cleanup-'.bin2hex(random_bytes(6));
        mkdir($directory);
        try {
            file_put_contents("$directory/runs.txt", $token."\n");
            file_put_contents("$directory/report.json", (string) json_encode(['suites' => [['file' => '31-names.spec.ts', 'specs' => [['file' => '31-names.spec.ts', 'tests' => [['results' => [['status' => 'failed']]]]]]]]]));
            $process = new Process(['php', base_path('scripts/scenario-cleanup.php'), $since->toIso8601String(), "$directory/runs.txt", "$directory/report.json"], base_path(), [
                'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mariadb', 'DB_DATABASE' => 'contexico_test', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'array',
                'INBOX_PATH' => '', 'MODULES_PATH' => '', 'DOCUMENTS_STORAGE_ROOT' => "$directory/documents", 'THUMBNAILS_STORAGE_ROOT' => "$directory/thumbnails",
            ]);
            $process->mustRun();
        } finally {
            array_map('unlink', glob("$directory/*.*") ?: []);
            @rmdir($directory);
        }

        $this->assertStringContainsString('keeping data of failed scenario file 31-*.spec.ts', $process->getOutput());
        $this->assertStringContainsString('remembered names 1', $process->getOutput());
        $this->assertEqualsCanonicalizing([$names['failed'], $names['person'], $names['earlier']], RememberedName::query()->pluck('name')->all(), 'Only the name of the passed file created during the run goes.');
        $this->assertSame(3, DB::table('document_identifiers')->where('document_id', $document->id)->where('source', DocumentIdentifier::FROM_REMEMBERED)->count(), 'Its identifier goes with it.');
        $this->assertSame(1, DB::table('documents')->where('id', $document->id)->count(), 'A document without the run code stays.');
    }
}
