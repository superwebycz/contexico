<?php

namespace Tests\Feature;

use App\Classification\InboxClassifier;
use App\Enums\DeliveryStatus;
use App\Enums\ModuleStatus;
use App\Extraction\InboxTextProcessor;
use App\Extraction\ToolAvailability;
use App\Jobs\ClassifyInboxItem;
use App\Models\ApiClient;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\InboxItemExternalSuggestion;
use App\Models\Module;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Modules\ModuleActivation;
use App\Webhooks\WebhookDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsClassification;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsInbox;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * The core together with the real AI module (modules/ai-suggest, provider "fake"): Contexico delivers the
 * signed event over HTTP to the module's receiver, the module's worker reads the item over the external API
 * of a real Contexico server and puts its suggestion, and the incoming item shows "Suggested by module".
 * Data are committed (the Contexico server is another process). The core never refers to the module; only
 * this test does.
 */
#[Group('extraction-binaries')]
class AiModuleIntegrationTest extends TestCase
{
    use BuildsClassification, BuildsDocuments, BuildsInbox, CommitsFulltextData;

    private const TOKEN = 'ctx_ai-integration-0123456789abcdefghijklmnopqrstuvwxyz';

    private const SECRET = 'whsec_ai-integration';

    private string $work;

    /**
     * @var list<resource>
     */
    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! (new ToolAvailability)->tools()['pdftotext']) {
            getenv('CONTEXICO_REQUIRE_BINARIES') === '1' ? $this->fail('Missing pdftotext') : $this->markTestSkipped('Missing pdftotext');
        }
        if (! is_file(base_path('modules/ai-suggest/vendor/autoload.php'))) {
            $this->fail('Install the module first: composer --working-dir=modules/ai-suggest install');
        }
        Queue::fake();
        config(['contexico.modules.enabled' => true, 'contexico.modules.allow_private_network' => true, 'contexico.classification.enabled' => true]);
        $this->work = sys_get_temp_dir().'/contexico-ai-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->work);
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        File::deleteDirectory($this->work);
        parent::tearDown();
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = $socket === false ? 0 : (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        $socket === false || fclose($socket);

        return $port;
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>|null  $env
     */
    private function server(array $command, int $port, ?array $env, string $log, ?string $cwd = null): void
    {
        $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', $this->work.'/'.$log, 'w']], $pipes, $cwd ?? base_path(), $env);
        $this->assertIsResource($process);
        $this->processes[] = $process;
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100_000);
        }
    }

    /**
     * @return array<string, string>
     */
    private function moduleEnv(string $contexicoUrl, string $fixture): array
    {
        return ['PATH' => (string) getenv('PATH'), 'AI_PROVIDER' => 'fake', 'AI_ENV' => 'testing', 'AI_FAKE_FIXTURE' => $fixture, 'AI_DATA_DIR' => $this->work.'/module',
            'CONTEXICO_URL' => $contexicoUrl, 'CONTEXICO_TOKEN' => self::TOKEN, 'CONTEXICO_WEBHOOK_SECRET' => self::SECRET];
    }

    /**
     * @return array{0: Module, 1: string, 2: string}
     */
    private function startModule(DocumentType $type): array
    {
        $manifest = json_decode((string) file_get_contents(base_path('modules/ai-suggest/manifest.json')), true);
        $this->assertIsArray($manifest);

        $receiverPort = self::freePort();
        $module = (new Module)->forceFill(['slug' => $manifest['id'], 'name' => $manifest['name'], 'status' => ModuleStatus::Active, 'manifest' => $manifest, 'granted_scopes' => $manifest['scopes'], 'granted_events' => $manifest['events'],
            'webhook_url' => 'http://127.0.0.1:'.$receiverPort.'/webhook', 'webhook_secret' => self::SECRET, 'activated_at' => now()]);
        $module->save();
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => $manifest['id'], 'token_prefix' => substr(self::TOKEN, 0, 12), 'token_hash' => hash('sha256', self::TOKEN), 'scopes' => $manifest['scopes']])->save();

        $fixture = $this->work.'/fake.json';
        File::put($fixture, (string) json_encode(['default' => ['document_type_code' => $type->code, 'department' => 'finanční ODDĚLENÍ', 'overall_confidence' => 'high', 'reason' => 'Hlavička faktury.', 'fields' => [
            ['key' => 'invoice_number', 'value' => 'FV-2026-0042', 'evidence' => 'Číslo faktury: FV-2026-0042', 'confidence' => 'high'],
            ['key' => 'due_date', 'value' => '2026-10-15', 'evidence' => 'Datum splatnosti: 15. 10. 2026', 'confidence' => 'medium'],
            ['key' => 'approver', 'value' => 'Kdokoli', 'evidence' => 'Číslo faktury', 'confidence' => 'high'],
            ['key' => 'amount_total', 'value' => '999 999 Kč', 'evidence' => 'Celkem k úhradě: 999 999 Kč', 'confidence' => 'high'],
        ]]]));

        $corePort = self::freePort();
        $coreUrl = 'http://127.0.0.1:'.$corePort;
        $this->server([PHP_BINARY, '-S', '127.0.0.1:'.$receiverPort, base_path('modules/ai-suggest/public/index.php')], $receiverPort, $this->moduleEnv($coreUrl, $fixture), 'module.log');
        $this->server([PHP_BINARY, '-S', '127.0.0.1:'.$corePort, '-t', public_path(), base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], $corePort,
            [...getenv(), 'APP_URL' => $coreUrl, 'MODULES_ENABLED' => 'true', 'CLASSIFICATION_ENABLED' => 'true', 'QUEUE_CONNECTION' => 'null', 'LOG_CHANNEL' => 'stderr'], 'core.log', public_path());

        return [$module, $coreUrl, $fixture];
    }

    /**
     * @param  list<string>  $arguments
     */
    private function aiSuggest(string $coreUrl, string $fixture, array $arguments): string
    {
        $process = proc_open([PHP_BINARY, base_path('modules/ai-suggest/bin/ai-suggest'), ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path('modules/ai-suggest'), $this->moduleEnv($coreUrl, $fixture));
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), $output);

        return $output;
    }

    public function test_the_module_receives_the_event_and_its_suggestion_appears_in_the_inbox_and_the_core_works_without_it(): void
    {
        $type = $this->makeType();
        $department = Department::factory()->create(['name' => 'Finanční oddělení']);
        [$module, $coreUrl, $fixture] = $this->startModule($type);

        $item = $this->newItem('ai-faktura.pdf', 'klasifikace-faktura.pdf');
        $this->assertTrue(app(InboxTextProcessor::class)->process($item->id));

        $this->assertSame(1, app(WebhookDispatcher::class)->dispatchDue());
        $delivery = WebhookDelivery::query()->sole();
        $this->assertSame([DeliveryStatus::Delivered, 202], [$delivery->status, $delivery->last_status_code], 'The module verified the signature and queued the job.');

        $output = $this->aiSuggest($coreUrl, $fixture, ['worker', '--once']);
        $this->assertStringContainsString(' suggested', $output, (string) @file_get_contents($this->work.'/core.log'));
        $this->assertStringContainsString(' suggested', $output);

        $stored = InboxItemExternalSuggestion::query()->sole();
        $this->assertSame([$type->id, $department->id, 'high', 'Hlavička faktury.', false], [$stored->document_type_id, $stored->department_id, $stored->confidence, $stored->reason, $stored->truncated]);
        $this->assertSame(['invoice_number', 'due_date'], array_keys((array) $stored->fields), 'Only values quoted from the text reach the core; a user and an invented amount are dropped.');

        (new ClassifyInboxItem($item->id, false))->handle(app(InboxClassifier::class));
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');
        $this->getJson("/api/inbox/{$item->id}")->assertOk()
            ->assertJsonPath('data.suggestion.module_name', $module->name)
            ->assertJsonPath('data.suggestion.document_type.id', $type->id)
            ->assertJsonPath('data.suggestion.department.id', $department->id)
            ->assertJsonPath('data.status', 'new');
        $this->getJson("/api/inbox/{$item->id}/field-suggestions?document_type_id={$type->id}")->assertOk()
            ->assertJsonPath('data.fields.invoice_number.evidence', 'Číslo faktury: FV-2026-0042');

        app(ModuleActivation::class)->deactivate(Request::create('/'), $module->refresh());
        $second = $this->newItem('bez-modulu.pdf', 'klasifikace-faktura.pdf');
        $this->assertTrue(app(InboxTextProcessor::class)->process($second->id));
        $this->assertSame(0, app(WebhookDispatcher::class)->dispatchDue(), 'A deactivated module gets no events.');
        (new ClassifyInboxItem($second->id, false))->handle(app(InboxClassifier::class));
        $this->getJson("/api/inbox/{$second->id}")->assertOk()->assertJsonPath('data.suggestion.module_name', null)->assertJsonPath('data.text_status', 'done');
        (new ClassifyInboxItem($item->id, false))->handle(app(InboxClassifier::class));
        $this->getJson("/api/inbox/{$item->id}")->assertOk()->assertJsonPath('data.suggestion.module_name', null);
    }

    public function test_with_a_stored_excluded_department_an_item_the_rules_do_not_place_is_skipped_unread_and_a_placed_item_still_gets_a_suggestion(): void
    {
        $type = $this->makeType();
        $department = Department::factory()->create(['name' => 'Finanční oddělení']);
        Department::factory()->create(['name' => 'Personální oddělení']);
        $this->classificationRule('Faktury', [['filename', 'contains_any', 'povolena']], ['document_type_id' => $type->id, 'department_id' => $department->id]);
        [$module, $coreUrl, $fixture] = $this->startModule($type);
        $module->forceFill(['settings' => ['exclude_departments' => 'Personální oddělení']])->save();

        $unplaced = $this->newItem('neznama-smlouva.pdf', 'klasifikace-smlouva-dve-strany.pdf');
        $this->assertTrue(app(InboxTextProcessor::class)->process($unplaced->id));
        $this->assertSame(1, app(WebhookDispatcher::class)->dispatchDue());

        $output = $this->aiSuggest($coreUrl, $fixture, ['worker', '--once']);
        $this->assertMatchesRegularExpression('/ unclassified$/m', $output, (string) @file_get_contents($this->work.'/core.log'));
        $this->assertStringNotContainsString(' suggested', $output);
        $status = $this->aiSuggest($coreUrl, $fixture, ['status']);
        $this->assertStringContainsString('done 0, skipped 1, failed 0', $status);
        $this->assertStringContainsString('Model calls: last hour 0 /', $status);
        $this->assertSame(0, InboxItemExternalSuggestion::query()->count());

        $placed = $this->newItem('povolena-faktura.pdf', 'klasifikace-faktura.pdf');
        $other = $this->newItem('neznama-faktura.pdf', 'klasifikace-faktura-dvasloupce.pdf');
        foreach ([$placed, $other] as $item) {
            $this->assertTrue(app(InboxTextProcessor::class)->process($item->id));
        }
        $this->assertSame(2, app(WebhookDispatcher::class)->dispatchDue());

        $output = $this->aiSuggest($coreUrl, $fixture, ['worker', '--once']);
        $this->assertMatchesRegularExpression('/ suggested$/m', $output, (string) @file_get_contents($this->work.'/core.log'));
        $this->assertMatchesRegularExpression('/ unclassified$/m', $output);
        $status = $this->aiSuggest($coreUrl, $fixture, ['status']);
        $this->assertStringContainsString('done 1, skipped 2, failed 0', $status);
        $this->assertStringContainsString('Model calls: last hour 1 /', $status, 'Only the placed item reached the model.');

        $stored = InboxItemExternalSuggestion::query()->sole();
        $this->assertSame([$placed->id, $type->id, $department->id], [$stored->inbox_item_id, $stored->document_type_id, $stored->department_id]);
        $jobs = [];
        foreach ((array) file($this->work.'/module/ai-suggest.log', FILE_IGNORE_NEW_LINES) as $line) {
            $entry = json_decode((string) $line, true);
            if (is_array($entry) && is_int($entry['item_id'] ?? null) && is_string($entry['result'] ?? null)) {
                $jobs[$entry['item_id']] = [$entry['result'], array_key_exists('text_chars', $entry)];
            }
        }
        ksort($jobs);
        $this->assertSame([$unplaced->id => ['unclassified', false], $placed->id => ['suggested', true], $other->id => ['unclassified', false]], $jobs, 'Only the text of the placed item was read.');
    }
}
