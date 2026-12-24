<?php

namespace Tests\Architecture;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Milestone 10, part A: the release cleanliness check finds planted findings, and nothing that .gitignore
 * keeps out (backups, scenario outputs, local env files) is under version control.
 */
class ReleaseReadinessTest extends TestCase
{
    public function test_the_release_check_reports_a_planted_canary(): void
    {
        $process = new Process(['bash', base_path('scripts/release-check.sh'), '--self-test']);
        $process->setTimeout(120)->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('self-test: PASS', $process->getOutput());
    }

    public function test_the_release_check_never_writes_to_the_repository_whose_hook_runs_it(): void
    {
        $repository = sys_get_temp_dir().'/contexico-hook-'.uniqid();
        $process = new Process(['bash', base_path('scripts/release-check.sh'), '--self-test'], null, ['GIT_DIR' => $repository, 'GIT_INDEX_FILE' => $repository.'-index']);
        $process->setTimeout(120)->run();

        $this->assertStringContainsString('self-test: PASS', $process->getOutput(), $process->getErrorOutput());
        $this->assertFileDoesNotExist($repository);
        $this->assertFileDoesNotExist($repository.'-index');
    }

    public function test_docker_downloads_the_images_of_the_released_version(): void
    {
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));
        $workflow = (string) file_get_contents(base_path('.github/workflows/docker.yml'));
        $version = (string) config('contexico.version');

        preg_match_all('#^\s*image: (ghcr\.io/\S+)$#m', $compose, $images);
        $this->assertSame(["ghcr.io/superwebycz/contexico:$version", "ghcr.io/superwebycz/contexico-web:$version"], $images[1], 'The version in config/contexico.php and docker-compose.yml changes together (docs/releasing.md).');
        $this->assertStringContainsString('IMAGES: ghcr.io/superwebycz/contexico ghcr.io/superwebycz/contexico-web', $workflow);
        $this->assertDoesNotMatchRegularExpression('/pull_request/', $workflow, 'Foreign code never runs with the right to publish images.');
        preg_match_all('/uses: (\S+)/', $workflow, $actions);
        foreach ($actions[1] as $action) {
            $this->assertMatchesRegularExpression('/@[0-9a-f]{40}$/', $action, 'Actions are pinned to a commit.');
        }
        foreach (['LICENSE', 'THIRD-PARTY-LICENSES.md'] as $file) {
            $this->assertStringContainsString("!$file", (string) file_get_contents(base_path('.dockerignore')), 'The published images carry the licences.');
        }
    }

    public function test_ignored_local_files_are_not_versioned(): void
    {
        $process = new Process(['git', 'ls-files'], base_path());
        $process->run();
        $this->assertTrue($process->isSuccessful());
        $tracked = array_filter(explode("\n", $process->getOutput()));

        $forbidden = '#(^|/)(\.env(\.(?!example$).+)?|jakspustit\.txt|.+\.(pem|key|sql|log)|.+\.tar\.gz)$|^storage/(backups|e2e|scenario-[^/]+)/|^storage/release-check-report\.txt$|^(vendor|node_modules)/#';
        $this->assertSame([], array_values(preg_grep($forbidden, $tracked) ?: []));

        $ignore = (string) file_get_contents(base_path('.gitignore'));
        foreach (['.env', '/storage/scenario-inbox/', '/storage/scenario-modules/', '/storage/backups/', '/storage/e2e/', '/jakspustit.txt', '/storage/release-check-report.txt'] as $entry) {
            $this->assertStringContainsString($entry, $ignore);
        }
    }

    public function test_the_project_is_agpl_licensed_and_fixtures_state_their_origin(): void
    {
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);
        $license = (string) file_get_contents(base_path('LICENSE'));

        $this->assertSame('AGPL-3.0-or-later', $composer['license'] ?? null, 'Chosen by the user on 2026-10-17.');
        $this->assertStringStartsWith('GNU AFFERO GENERAL PUBLIC LICENSE', trim($license));
        $this->assertStringContainsString('Version 3, 19 November 2007', $license);
        $this->assertSame('0d96a4ff68ad6d4b6f1f30f713b18d5184912ba8dd389f86aa7710db079abcb0', hash('sha256', $license), 'The unmodified official text.');
        $this->assertStringContainsString('AGPL-3.0-or-later', (string) file_get_contents(base_path('README.md')));
        $this->assertFileExists(base_path('tests/Fixtures/README.md'));
        $this->assertFileExists(base_path('examples/README.md'));
    }

    public function test_the_core_never_refers_to_the_ai_module(): void
    {
        $found = [];
        foreach (['app', 'bootstrap', 'config', 'database', 'routes', 'resources', 'lang'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($directory), \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && preg_match('/ai-suggest|AiSuggest/', (string) file_get_contents($file->getPathname())) === 1) {
                    $found[] = str_replace(base_path().'/', '', $file->getPathname());
                }
            }
        }

        $this->assertSame([], $found, 'The AI module is a separate application; the core knows nothing about it (milestone 11).');
        $composer = (string) file_get_contents(base_path('composer.json'));
        $this->assertStringNotContainsString('AiSuggest', $composer);
    }
}
