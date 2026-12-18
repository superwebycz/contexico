<?php

namespace Tests\Feature;

use App\Documents\DocumentFilterLibrary;
use App\Models\DocumentFilter;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 26, part C (T8): scripts/scenario-cleanup.php removes the personal filters with the run code of a scenario
 * file that passed (RUN + the two digits of the file in the name, created during the run), also a renamed one and one
 * on the account of the administrator of the run; the filters of a failed file, older than the run and of people stay.
 * The filters count towards SCENARIO_CLEANUP_MAX and are in the output. The script runs as it does after the user
 * tests, here only on the test database (committed data) and with the inbox, modules and storage paths of the dev
 * instance switched off.
 */
class ScenarioCleanupFiltersTest extends TestCase
{
    use CommitsFulltextData;

    public function test_the_cleanup_removes_the_filters_of_passed_scenario_files(): void
    {
        $since = Carbon::now()->subMinute();
        $token = (string) random_int(10_000_000_000, 99_999_999_999);
        $admin = User::factory()->admin()->create();
        $accountant = User::factory()->create(['name' => "Účetní {$token}371", 'email' => "scenario.{$token}371.ucetni@example.test"]);
        $library = app(DocumentFilterLibrary::class);
        $save = fn (User $user, string $name) => $library->create($user, $name, ['status' => 'draft'], null)->id;
        $gone = [
            $save($accountant, "Faktury ve schvalování {$token}372"),
            $library->rename($accountant, DocumentFilter::query()->findOrFail($save($accountant, "Moje faktury {$token}373")), "Přejmenované {$token}374")->id,
            $save($admin, "Koncepty správce {$token}375"),
        ];
        $kept = [
            $save($admin, "Koncepty {$token}31"),
            $save($admin, 'Moje faktury'),
            $save($accountant, "Starší {$token}376"),
        ];
        DocumentFilter::query()->whereKey(end($kept))->update(['created_at' => $since->copy()->subDay()]);
        $this->assertSame(6, DocumentFilter::query()->count());

        $directory = sys_get_temp_dir().'/contexico-cleanup-'.bin2hex(random_bytes(6));
        mkdir($directory);
        try {
            file_put_contents("$directory/runs.txt", $token."\n");
            file_put_contents("$directory/report.json", (string) json_encode(['suites' => [['file' => '31-names.spec.ts', 'specs' => [['file' => '31-names.spec.ts', 'tests' => [['results' => [['status' => 'failed']]]]]]]]]));

            $refused = $this->cleanup($since, $directory, 2);
            $this->assertSame(1, $refused->getExitCode(), $refused->getOutput());
            $this->assertStringContainsString('counterparties 0, document filters 3', $refused->getOutput());
            $this->assertStringContainsString('nothing removed: refusing to remove 3 records (more than 2)', $refused->getOutput(), 'The filters count towards the limit.');
            $this->assertSame(6, DocumentFilter::query()->count(), 'A refused cleanup removes nothing.');

            $removed = $this->cleanup($since, $directory, 3);
            $output = $removed->getOutput();
            $this->assertSame(0, $removed->getExitCode(), $output.$removed->getErrorOutput());
        } finally {
            File::deleteDirectory($directory);
        }

        $this->assertStringContainsString('keeping data of failed scenario file 31-*.spec.ts', $output);
        $this->assertStringContainsString('Scenario data removed: documents 0, document types 0, departments 0, incoming items 0, rules 0, roles 0, document groups 0, remembered names 0, counterparties 0, document filters 3,', $output);
        $this->assertEqualsCanonicalizing($kept, DocumentFilter::query()->pluck('id')->all(), 'Only the filters of the passed file created during the run go, also the renamed one and the one of the administrator.');
        $this->assertSame([$admin->id, $admin->id, $accountant->id], DocumentFilter::query()->orderBy('id')->pluck('user_id')->all());
        $this->assertFalse($accountant->refresh()->active, 'The scenario user is only deactivated.');
    }

    private function cleanup(Carbon $since, string $directory, int $maximum): Process
    {
        $process = new Process(['php', base_path('scripts/scenario-cleanup.php'), $since->toIso8601String(), "$directory/runs.txt", "$directory/report.json"], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mariadb', 'DB_DATABASE' => 'contexico_test', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'array',
            'INBOX_PATH' => '', 'MODULES_PATH' => '', 'DOCUMENTS_STORAGE_ROOT' => "$directory/documents", 'THUMBNAILS_STORAGE_ROOT' => "$directory/thumbnails", 'SCENARIO_CLEANUP_MAX' => (string) $maximum,
        ]);
        $process->run();

        return $process;
    }
}
