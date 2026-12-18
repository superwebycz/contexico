<?php

namespace Tests\Feature;

use App\Models\Module;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Concerns\BuildsReportModules;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 20, cleanup of the scenarios: scripts/scenario-cleanup.php removes the copy of a module that a scenario
 * file which passed started (the run code in its id): its row and its folder in the scenario modules path, with the
 * manifest and the module's own store (SQLite with -wal and -shm, the locks). The copy of a failed file and a module
 * without the run code stay, and no folder is removed outside a path named scenario-modules. The script runs as it does
 * after the user tests, here only on the test database (committed data).
 */
class ScenarioCleanupModulesTest extends TestCase
{
    use BuildsReportModules, CommitsFulltextData;

    private const STORE = ['manifest.json', 'data/reports.sqlite', 'data/reports.sqlite-wal', 'data/reports.sqlite-shm', 'data/worker.lock', 'data/job.lock'];

    public function test_the_cleanup_removes_the_module_copy_and_its_store_of_a_passed_scenario_file(): void
    {
        $since = Carbon::now()->subMinute();
        $token = (string) random_int(10_000_000_000, 99_999_999_999);
        $directory = sys_get_temp_dir().'/contexico-cleanup-'.bin2hex(random_bytes(6));
        mkdir($directory);
        try {
            file_put_contents("$directory/runs.txt", $token."\n");
            file_put_contents("$directory/report.json", (string) json_encode(['suites' => [['file' => '31-reports.spec.ts', 'specs' => [['file' => '31-reports.spec.ts', 'tests' => [['results' => [['status' => 'failed']]]]]]]]]));

            $elsewhere = $this->reportsModule("reporty30-{$token}301", 'Reporty kopie mimo');
            $this->moduleFolder("$directory/modules", $elsewhere->slug);
            $this->cleanup($since, $directory, "$directory/modules");
            $this->assertFileExists("$directory/modules/{$elsewhere->slug}/data/reports.sqlite", 'Outside a path named scenario-modules no folder goes.');

            $passed = $this->reportsModule("reporty30-{$token}302", 'Reporty kopie 30');
            $failed = $this->reportsModule("reporty31-{$token}311", 'Reporty kopie 31');
            $own = $this->reportsModule('reports', 'Reporty správce');
            foreach ([$passed, $failed, $own] as $module) {
                $this->moduleFolder("$directory/scenario-modules", $module->slug);
            }
            $output = $this->cleanup($since, $directory, "$directory/scenario-modules");

            $this->assertStringContainsString('keeping data of failed scenario file 31-*.spec.ts', $output);
            $this->assertStringContainsString('modules 1', $output);
            $this->assertDirectoryDoesNotExist("$directory/scenario-modules/{$passed->slug}", 'The copy of the passed file goes with its store.');
            foreach ([$failed, $own] as $module) {
                foreach (self::STORE as $file) {
                    $this->assertFileExists("$directory/scenario-modules/{$module->slug}/$file");
                }
            }
            $this->assertEqualsCanonicalizing([$failed->slug, $own->slug], Module::query()->pluck('slug')->all());
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function moduleFolder(string $path, string $slug): void
    {
        mkdir("$path/$slug/data", 0700, true);
        foreach (self::STORE as $file) {
            file_put_contents("$path/$slug/$file", 'x');
        }
    }

    private function cleanup(Carbon $since, string $directory, string $modulesPath): string
    {
        $process = new Process(['php', base_path('scripts/scenario-cleanup.php'), $since->toIso8601String(), "$directory/runs.txt", "$directory/report.json"], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mariadb', 'DB_DATABASE' => 'contexico_test', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'array',
            'INBOX_PATH' => '', 'MODULES_PATH' => $modulesPath, 'DOCUMENTS_STORAGE_ROOT' => "$directory/documents", 'THUMBNAILS_STORAGE_ROOT' => "$directory/thumbnails",
        ]);
        $process->mustRun();

        return $process->getOutput();
    }
}
