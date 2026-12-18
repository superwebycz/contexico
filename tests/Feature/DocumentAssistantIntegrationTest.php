<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\ModuleStatus;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\Module;
use App\Models\User;
use App\Webhooks\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsDocumentAssistantCases;
use Tests\Concerns\DocumentAssistantCases;
use Tests\TestCase;

/**
 * Milestone 25: the document assistant of the core together with the real AI module (modules/ai-suggest served by
 * php -S, provider "fake"). The core composes the body of one document of the verification set, signs it and posts it
 * over HTTP; the module checks it and asks the fake provider, whose rules see only what reached the module; the core
 * verifies the citations against the original texts. The module's own .env (the environment of its process) switches
 * the assistant off, excludes a department or a type the core does not see and cuts the texts further; the deadline of
 * the core stops the model when too little time is left, also after waiting behind another request of the one serve
 * process. The core never refers to the module; only this test does.
 */
#[Group('extraction-binaries')]
class DocumentAssistantIntegrationTest extends TestCase
{
    use BuildsDocumentAssistantCases, RefreshDatabase;

    private const SECRET = 'whsec_document-assistant-integration';

    private string $work;

    /**
     * @var list<resource>
     */
    private array $processes = [];

    private DocumentAssistantCases $cases;

    private Module $module;

    protected function setUp(): void
    {
        parent::setUp();
        if (! is_file(base_path('modules/ai-suggest/vendor/autoload.php'))) {
            $this->fail('Install the module first: composer --working-dir=modules/ai-suggest install');
        }
        config(['contexico.modules.enabled' => true, 'contexico.modules.allow_private_network' => true]);
        $this->work = sys_get_temp_dir().'/contexico-document-assistant-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->work);
        $this->cases = $this->buildDocumentAssistantCases();

        $manifest = json_decode((string) file_get_contents(base_path('modules/ai-suggest/manifest.json')), true);
        $this->assertIsArray($manifest);
        $this->module = (new Module)->forceFill(['slug' => $manifest['id'], 'name' => $manifest['name'], 'status' => ModuleStatus::Active, 'manifest' => $manifest, 'granted_scopes' => $manifest['scopes'], 'granted_events' => $manifest['events'],
            'webhook_url' => 'http://127.0.0.1:1/webhook', 'webhook_secret' => self::SECRET, 'settings' => ['document_assistant' => true], 'activated_at' => now()]);
        $this->module->save();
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
     * The module served by php -S with the fake provider on a free port; the module record points at it. The values
     * given are the module's own .env: they win over the settings the core stores and sends.
     *
     * @param  array<string, string>  $env
     */
    private function startModule(array $env = []): int
    {
        $port = self::freePort();
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, base_path('modules/ai-suggest/public/index.php')], [1 => ['file', '/dev/null', 'w'], 2 => ['file', $this->work.'/module-'.$port.'.log', 'w']], $pipes, base_path(), [
            'PATH' => (string) getenv('PATH'), 'AI_PROVIDER' => 'fake', 'AI_ENV' => 'testing', 'AI_FAKE_FIXTURE' => $this->work.'/fake.json', 'AI_DATA_DIR' => $this->work.'/module',
            'CONTEXICO_URL' => 'http://127.0.0.1:1', 'CONTEXICO_TOKEN' => 'ctx_document-assistant-0123456789abcdefghijklmnopqrstuvwxyz', 'CONTEXICO_WEBHOOK_SECRET' => self::SECRET, ...$env,
        ]);
        $this->assertIsResource($process);
        $this->processes[] = $process;
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100_000);
        }
        $this->module->forceFill(['webhook_url' => 'http://127.0.0.1:'.$port.'/webhook'])->save();

        return $port;
    }

    /**
     * The rules of the fake provider; the module reads them on every request.
     *
     * @param  array<string, mixed>  $fixture
     */
    private function fakeRules(array $fixture): void
    {
        File::put($this->work.'/fake.json', (string) json_encode($fixture, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return TestResponse<Response>
     */
    private function summaryOf(User $user, Document $document): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/documents/'.$document->id.'/summary-proposal');
    }

    /**
     * @param  list<array<string, mixed>>  $history
     * @return TestResponse<Response>
     */
    private function ask(User $user, Document $document, string $question, array $history = []): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/documents/'.$document->id.'/questions', ['question' => $question, 'history' => $history]);
    }

    /**
     * @return array<string, mixed>
     */
    private function assistantOf(User $user, Document $document): array
    {
        Sanctum::actingAs($user);

        return (array) $this->getJson('/api/documents/'.$document->id)->assertOk()->json('data.assistant');
    }

    /**
     * The contexts of the document.assistant_used events, in order.
     *
     * @return list<array<string, mixed>>
     */
    private function audits(): array
    {
        return array_values(AuditEvent::query()->where('event', AuditEventType::DocumentAssistantUsed->value)->orderBy('id')->get()
            ->map(fn (AuditEvent $event) => (array) $event->context)->all());
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private static function assertCoreError(TestResponse $response, int $status, string $code): void
    {
        $response->assertStatus($status)->assertExactJson(['error' => ['code' => $code, 'message' => __('dms.documents.document_assistant.errors.'.$code, [], 'cs')]]);
    }

    public function test_a_summary_and_questions_go_through_the_real_module_and_only_verified_citations_come_back(): void
    {
        $c = $this->cases;
        $this->fakeRules([
            'document_summary' => ['rules' => [
                ['text_contains' => '51 900', 'output' => ['summary' => 'Text odstraněné přílohy došel modulu.']],
                ['text_contains' => 'FV-2027-0315', 'output' => ['summary' => '<b>Faktura</b> FV-2027-0315 za kancelářský papír, tonery a archivační krabice od Kancelářské potřeby Jasan s.r.o. Celkem k úhradě je 48 400 Kč se splatností 14. 4. 2027.']],
            ]],
            'document_question' => ['rules' => [
                ['question_contains' => 'úhradě', 'text_contains' => '48 400', 'output' => ['answer' => 'Celkem k úhradě je 48 400 Kč.', 'found' => true, 'citations' => [
                    ['file_id' => $c->invoiceFile->id, 'quote' => 'CELKEM K UHRADE:   48 400 Kc'],
                    ['file_id' => $c->deliveryNoteFile->id, 'quote' => DocumentAssistantCases::INVOICE_QUOTE],
                    ['file_id' => $c->removedFile->id, 'quote' => DocumentAssistantCases::REMOVED_QUOTE],
                    ['file_id' => 0, 'quote' => 'faktura fv-2027-0315 za kancelarske potreby'],
                    ['file_id' => $c->invoiceFile->id, 'quote' => 'Celkem k úhradě: 99 999 Kč'],
                ]]],
                ['question_contains' => 'výpovědní lhůta', 'text_contains' => DocumentAssistantCases::TERMINATION_SENTENCE, 'output' => ['answer' => 'Výpovědní lhůta je sedm měsíců.', 'found' => true, 'citations' => [
                    ['file_id' => $c->longContractFile->id, 'quote' => 'VÝPOVĚDNÍ LHŮTA činí sedm   měsíců'],
                ]]],
            ], 'default' => ['answer' => 'V dokladu to není.', 'found' => false, 'citations' => []]],
        ]);
        $this->startModule();

        $this->assertSame(['summary' => true, 'questions' => true, 'reason' => null], $this->assistantOf($c->author, $c->twoAttachments));
        $this->assertSame(['summary' => false, 'questions' => true, 'reason' => null], $this->assistantOf($c->viewer, $c->twoAttachments));

        $summary = 'Faktura FV-2027-0315 za kancelářský papír, tonery a archivační krabice od Kancelářské potřeby Jasan s.r.o. Celkem k úhradě je 48 400 Kč se splatností 14. 4. 2027.';
        $this->summaryOf($c->author, $c->twoAttachments)->assertOk()->assertExactJson(['data' => ['summary' => $summary, 'complete' => true, 'leaves' => 'fake']]);
        $this->putJson('/api/documents/'.$c->twoAttachments->id.'/summary', ['summary' => $summary])->assertOk()->assertJsonPath('data.summary', $summary);
        $this->summaryOf($c->viewer, $c->twoAttachments)->assertForbidden();

        $this->ask($c->viewer, $c->twoAttachments, 'Kolik je celkem k úhradě?')->assertOk()->assertExactJson(['data' => [
            'answer' => 'Celkem k úhradě je 48 400 Kč.', 'found' => true, 'complete' => true, 'leaves' => 'fake', 'citations' => [
                ['file_id' => $c->invoiceFile->id, 'file_name' => 'faktura-FV-2027-0315.pdf', 'quote' => DocumentAssistantCases::INVOICE_QUOTE],
                ['file_id' => null, 'file_name' => null, 'quote' => 'Faktura FV-2027-0315 za kancelářské potřeby'],
            ],
        ]]);

        $this->ask($c->viewer, $c->twoAttachments, 'Jaká je výpovědní lhůta?', [['question' => 'Kdo je dodavatel?', 'answer' => '']])->assertOk()
            ->assertExactJson(['data' => ['answer' => 'V dokladu to není.', 'found' => false, 'complete' => true, 'leaves' => 'fake', 'citations' => []]]);
        $this->ask($c->viewer, $c->twoAttachments, 'Jaká je výpovědní lhůta?', [['question' => "\u{0007}\u{2028}", 'answer' => 'Jasan s.r.o.']])->assertStatus(422)
            ->assertJsonValidationErrors(['history.0.question']);

        $this->ask($c->viewer, $c->longContract, 'Jaká je výpovědní lhůta?')->assertOk()->assertExactJson(['data' => [
            'answer' => 'Výpovědní lhůta je sedm měsíců.', 'found' => true, 'complete' => false, 'leaves' => 'fake', 'citations' => [
                ['file_id' => $c->longContractFile->id, 'file_name' => 'smlouva-o-dilo-SD-2027-118.pdf', 'quote' => rtrim(DocumentAssistantCases::TERMINATION_SENTENCE, '.')],
            ],
        ]]);

        $audits = $this->audits();
        $this->assertSame([['summary', 'ok', 'fake', true], ['question', 'ok', 'fake', true], ['question', 'ok', 'fake', true], ['question', 'ok', 'fake', false]],
            array_map(fn (array $context) => [$context['task'], $context['outcome'], $context['leaves'], $context['complete']], $audits), 'A refused history sends nothing and leaves no event.');
        $this->assertSame(['task', 'module', 'outcome', 'leaves', 'sent_chars', 'complete'], array_keys($audits[3]));
        $this->assertSame('ai-suggest', $audits[3]['module']);
        $this->assertLessThanOrEqual(DocumentAssistantCases::TEXT_LIMIT, $audits[3]['sent_chars']);
        $this->assertGreaterThan(DocumentAssistantCases::TEXT_LIMIT - 1000, $audits[3]['sent_chars']);
    }

    public function test_the_module_refuses_by_its_own_env_what_the_core_does_not_see_and_cuts_further(): void
    {
        $c = $this->cases;
        $this->fakeRules(['document_question' => ['default' => ['answer' => 'Odpověď modulu.', 'found' => true, 'citations' => []]]]);

        $this->startModule(['AI_DOCUMENT_ASSISTANT' => '0']);
        $this->assertSame(['summary' => false, 'questions' => true, 'reason' => null], $this->assistantOf($c->viewer, $c->twoAttachments), 'The core sees only the stored switch.');
        self::assertCoreError($this->ask($c->viewer, $c->twoAttachments, 'Kolik je k úhradě?'), 422, 'unsupported');

        $this->startModule(['AI_EXCLUDE_DEPARTMENTS' => 'právní ODDĚLENÍ', 'AI_EXCLUDE_TYPES' => ' INTERNI_smernice ', 'AI_MAX_INPUT_CHARS' => '300']);
        $this->assertSame(['summary' => true, 'questions' => true, 'reason' => null], $this->assistantOf($c->author, $c->excludedByDepartment), 'The core does not see the .env of the module.');
        self::assertCoreError($this->ask($c->viewer, $c->excludedByDepartment, 'Jak dlouho trvá mlčenlivost?'), 422, 'excluded');
        self::assertCoreError($this->ask($c->viewer, $c->excludedByType, 'Kdo schvaluje faktury?'), 422, 'excluded');
        $this->ask($c->viewer, $c->nearMiss, 'Kdy se koná skartace?')->assertOk()->assertJsonPath('data.complete', true);
        $this->ask($c->viewer, $c->twoAttachments, 'Kolik je k úhradě?')->assertOk()
            ->assertJsonPath('data.answer', 'Odpověď modulu.')->assertJsonPath('data.complete', false);
        $this->ask($c->viewer, $c->withoutText, 'Jaké je číslo nabídky?')->assertOk()->assertJsonPath('data.complete', false);
        self::assertCoreError($this->summaryOf($c->author, $c->withoutText), 422, 'no_text');

        $this->assertSame([['unsupported', null, true], ['excluded', null, true], ['excluded', null, true], ['ok', 'fake', true], ['ok', 'fake', false], ['ok', 'fake', false]],
            array_map(fn (array $context) => [$context['outcome'], $context['leaves'], $context['complete']], $this->audits()), 'The core sent everything it could read; only the module cut the texts, the Word attachment was never read.');
    }

    public function test_the_deadline_of_the_core_stops_the_model_also_after_waiting_for_the_one_serve_process(): void
    {
        $c = $this->cases;
        $this->fakeRules([
            'document_summary' => ['delay_ms' => 5000, 'default' => ['summary' => 'Souhrn po dlouhém přemýšlení modelu.']],
            'document_question' => ['default' => ['answer' => 'Skartační řízení se koná v lednu.', 'found' => true, 'citations' => []]],
        ]);
        $port = $this->startModule();

        config(['contexico.modules.document_assistant_timeout_seconds' => 5]);
        self::assertCoreError($this->ask($c->viewer, $c->nearMiss, 'Kdy se koná skartace?'), 502, 'deadline_passed');

        config(['contexico.modules.document_assistant_timeout_seconds' => 8]);
        $this->ask($c->viewer, $c->nearMiss, 'Kdy se koná skartace?')->assertOk()->assertJsonPath('data.answer', 'Skartační řízení se koná v lednu.');

        $held = $this->holdTheModule($port);
        $started = microtime(true);
        self::assertCoreError($this->ask($c->viewer, $c->nearMiss, 'Kdy se koná skartace?'), 502, 'deadline_passed');
        $this->assertGreaterThan(3.5, microtime(true) - $started, 'The question waited for the request before it.');
        stream_set_timeout($held, 10);
        $answer = explode("\r\n\r\n", (string) stream_get_contents($held), 2);
        fclose($held);
        $this->assertSame(['status' => 'ok', 'summary' => 'Souhrn po dlouhém přemýšlení modelu.', 'complete' => true, 'leaves' => 'fake'], json_decode($answer[1] ?? '', true));

        $this->assertSame(['deadline_passed', 'ok', 'deadline_passed'], array_column($this->audits(), 'outcome'));
    }

    /**
     * A summary request signed like the core signs it, sent straight to the module, that keeps its one serve process
     * busy while the fake provider waits; the open connection is returned to read the answer later.
     *
     * @return resource
     */
    private function holdTheModule(int $port)
    {
        $body = (string) json_encode(['task' => 'summary', 'locale' => 'cs', 'question' => '', 'history' => [],
            'document' => ['department' => 'Správa domů', 'type_code' => 'faktura', 'data' => 'Název: Pomalý souhrn'],
            'files' => [['id' => 1, 'name' => 'pomaly-souhrn.txt', 'text' => 'Text, který model shrnuje dlouho.']], 'complete' => true,
            'limits' => ['seconds' => 60, 'bytes' => 65536, 'deadline' => microtime(true) + 60], 'settings' => ['document_assistant' => true]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $socket = stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 5);
        $this->assertIsResource($socket, $error ?? 'The module does not accept connections.');
        fwrite($socket, "POST /document-assistant HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)
            ."\r\nX-Contexico-Signature: ".WebhookDispatcher::signature(self::SECRET, time(), $body)."\r\nConnection: close\r\n\r\n".$body);
        usleep(300_000);

        return $socket;
    }
}
