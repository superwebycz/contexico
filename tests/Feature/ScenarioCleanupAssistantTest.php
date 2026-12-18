<?php

namespace Tests\Feature;

use App\Enums\ModuleStatus;
use App\Models\AuditEvent;
use App\Models\Module;
use App\Modules\SettingsSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 23, part E (U17): the scenario 34 turns the switch of the filter assistant off at the modules of the user
 * and writes their values to storage/scenario-modules/.run34-filter-assistant.json first. When the run broke before its
 * afterAll, scripts/scenario-cleanup.php gives every module its value back through the service of Administrace (with
 * its audit) and removes the file; without the file nothing changes. The script runs as after the user tests, here only
 * on the test database (committed data).
 */
class ScenarioCleanupAssistantTest extends TestCase
{
    use CommitsFulltextData;

    /**
     * @param  array<string, bool>  $document  the switch of AI u dokladu too (milestone 25), when given
     */
    private function module(string $slug, bool $on, array $document = []): Module
    {
        $fields = SettingsSchema::parse([
            ['key' => 'provider', 'label' => 'Poskytovatel', 'type' => 'text', 'required' => true],
            ['key' => 'filter_assistant', 'label' => 'Asistent filtrů', 'type' => 'boolean', 'default' => false],
            ['key' => 'document_assistant', 'label' => 'AI u dokladu', 'type' => 'boolean', 'default' => false],
        ])['fields'] ?? [];
        $module = (new Module)->forceFill([
            'slug' => $slug, 'name' => "AI $slug", 'status' => ModuleStatus::Active, 'activated_at' => '2026-11-01 10:00:00',
            'manifest' => ['scopes' => [], 'events' => [], 'webhook_url' => 'http://127.0.0.1:9301/webhook', 'settings' => $fields, 'setting_groups' => [], 'capabilities' => [['key' => 'filter_assistant', 'setting' => 'filter_assistant'], ['key' => 'document_assistant', 'setting' => 'document_assistant']]],
            'granted_scopes' => [], 'granted_events' => [], 'webhook_url' => 'http://127.0.0.1:9301/webhook', 'webhook_secret' => 'whsec_ai', 'settings' => ['filter_assistant' => $on, ...$document],
        ]);
        $module->save();

        return $module;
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

    public function test_the_cleanup_gives_the_switches_of_the_assistant_back_and_removes_the_file(): void
    {
        $since = Carbon::now()->subMinute();
        $directory = sys_get_temp_dir().'/contexico-cleanup-'.bin2hex(random_bytes(6));
        mkdir("$directory/scenario-modules", 0700, true);
        try {
            file_put_contents("$directory/runs.txt", '');
            file_put_contents("$directory/report.json", (string) json_encode(['suites' => []]));
            $own = $this->module('ai-suggest', false);
            $other = $this->module('ai-druhy', false);
            $untouched = $this->module('ai-treti', true);

            $output = $this->cleanup($since, $directory, "$directory/scenario-modules");
            $this->assertStringNotContainsString('Filter assistant switches restored', $output, 'Without the file nothing changes.');
            $this->assertSame([false, false, true], [$own->refresh()->settings['filter_assistant'] ?? null, $other->refresh()->settings['filter_assistant'] ?? null, $untouched->refresh()->settings['filter_assistant'] ?? null]);

            $switches = "$directory/scenario-modules/.run34-filter-assistant.json";
            file_put_contents($switches, (string) json_encode([
                ['slug' => 'ai-suggest', 'setting' => 'filter_assistant', 'value' => true],
                ['slug' => 'ai-druhy', 'setting' => 'filter_assistant', 'value' => true],
                ['slug' => 'ai-zmizel', 'setting' => 'filter_assistant', 'value' => true],
                ['slug' => 'ai-treti', 'setting' => 'provider', 'value' => 'jiny'],
            ]));
            $audits = AuditEvent::query()->count();
            $output = $this->cleanup($since, $directory, "$directory/scenario-modules");

            $this->assertStringContainsString('Filter assistant switches restored: 2', $output);
            $this->assertFileDoesNotExist($switches);
            $this->assertTrue($own->refresh()->settings['filter_assistant'] ?? null, 'The value before the run is back, although the required provider is empty.');
            $this->assertTrue($other->refresh()->settings['filter_assistant'] ?? null);
            $this->assertSame([true, null], [$untouched->refresh()->settings['filter_assistant'] ?? null, $untouched->settings['provider'] ?? null], 'Only the switch of the assistant is restored, nothing else.');
            $this->assertSame($audits + 2, AuditEvent::query()->count(), 'The same service as Administrace: each change has its audit.');

            mkdir("$directory/elsewhere");
            file_put_contents("$directory/elsewhere/.run34-filter-assistant.json", '[{"slug": "ai-suggest", "setting": "filter_assistant", "value": false}]');
            $this->cleanup($since, $directory, "$directory/elsewhere");
            $this->assertFileExists("$directory/elsewhere/.run34-filter-assistant.json", 'Outside a path named scenario-modules nothing is read.');
            $this->assertTrue($own->refresh()->settings['filter_assistant'] ?? null);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /**
     * Milestone 25: the scenario 36 keeps the switches of AI u dokladu in .run36-document-assistant.json. Left over
     * together with the file of the scenario 34, the cleanup restores each file's own switch only (an entry of the other
     * switch in a file is ignored) and removes both files.
     */
    public function test_the_cleanup_gives_the_switches_of_both_assistants_back_from_their_own_files(): void
    {
        $since = Carbon::now()->subMinute();
        $directory = sys_get_temp_dir().'/contexico-cleanup-'.bin2hex(random_bytes(6));
        mkdir("$directory/scenario-modules", 0700, true);
        try {
            file_put_contents("$directory/runs.txt", '');
            file_put_contents("$directory/report.json", (string) json_encode(['suites' => []]));
            $own = $this->module('ai-suggest', false, ['document_assistant' => false]);
            $other = $this->module('ai-druhy', false, ['document_assistant' => false]);
            $untouched = $this->module('ai-treti', false, ['document_assistant' => false]);

            $filters = "$directory/scenario-modules/.run34-filter-assistant.json";
            $documents = "$directory/scenario-modules/.run36-document-assistant.json";
            file_put_contents($filters, (string) json_encode([
                ['slug' => 'ai-suggest', 'setting' => 'filter_assistant', 'value' => true],
                ['slug' => 'ai-treti', 'setting' => 'document_assistant', 'value' => true],
            ]));
            file_put_contents($documents, (string) json_encode([
                ['slug' => 'ai-suggest', 'setting' => 'document_assistant', 'value' => true],
                ['slug' => 'ai-druhy', 'setting' => 'document_assistant', 'value' => true],
                ['slug' => 'ai-zmizel', 'setting' => 'document_assistant', 'value' => true],
                ['slug' => 'ai-treti', 'setting' => 'filter_assistant', 'value' => true],
            ]));
            $audits = AuditEvent::query()->count();
            $output = $this->cleanup($since, $directory, "$directory/scenario-modules");

            $this->assertStringContainsString('Filter assistant switches restored: 1', $output);
            $this->assertStringContainsString('Document assistant switches restored: 2', $output);
            $this->assertFileDoesNotExist($filters);
            $this->assertFileDoesNotExist($documents);
            $this->assertSame([true, true], [$own->refresh()->settings['filter_assistant'] ?? null, $own->settings['document_assistant'] ?? null]);
            $this->assertSame([false, true], [$other->refresh()->settings['filter_assistant'] ?? null, $other->settings['document_assistant'] ?? null]);
            $this->assertSame([false, false], [$untouched->refresh()->settings['filter_assistant'] ?? null, $untouched->settings['document_assistant'] ?? null], 'A file restores only its own switch.');
            $this->assertSame($audits + 3, AuditEvent::query()->count(), 'The same service as Administrace: each change has its audit.');

            $this->cleanup($since, $directory, "$directory/scenario-modules");
            $this->assertSame([true, true], [$own->refresh()->settings['filter_assistant'] ?? null, $own->settings['document_assistant'] ?? null], 'Without the files nothing changes.');

            mkdir("$directory/elsewhere");
            file_put_contents("$directory/elsewhere/.run36-document-assistant.json", '[{"slug": "ai-suggest", "setting": "document_assistant", "value": false}]');
            $this->cleanup($since, $directory, "$directory/elsewhere");
            $this->assertFileExists("$directory/elsewhere/.run36-document-assistant.json", 'Outside a path named scenario-modules nothing is read.');
            $this->assertTrue($own->refresh()->settings['document_assistant'] ?? null);
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
