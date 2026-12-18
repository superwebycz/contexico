<?php

namespace Tests\Feature;

use App\Audit\AuditFeed;
use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\Module;
use App\Models\Role;
use App\Models\User;
use App\Webhooks\ModuleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Concerns\BuildsDocumentAssistantModule;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\FakesDocumentAssistant;
use Tests\TestCase;

/**
 * Milestone 25, part A5: every call of the module of the document assistant leaves one document.assistant_used event
 * (refinement 10) — on success, on an error of the module, on a timeout and when the call throws — with exactly the
 * task, the module, the outcome, where the text went, the characters sent and whether everything was; never the
 * question, the history, the answer or a text of the document. The event is for administrators: it is in their audit
 * of the document, in /api/audit and in their activity, never in the common history of the document.
 */
class DocumentAssistantAuditTest extends TestCase
{
    use BuildsDocumentAssistantModule, BuildsDocuments, BuildsFileTexts, FakesDocumentAssistant, RefreshDatabase;

    private const KEYS = ['task', 'module', 'outcome', 'leaves', 'sent_chars', 'complete'];

    private User $author;

    private User $admin;

    private User $reader;

    private Document $document;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        config(['contexico.modules.enabled' => true, 'contexico.modules.allow_private_network' => true]);
        $this->author = User::factory()->create(['name' => 'Autorka']);
        $this->admin = User::factory()->admin()->create(['name' => 'Správce']);
        $readers = Role::query()->create(['name' => 'Čtenáři všeho', 'name_key' => Role::key('Čtenáři všeho'), 'all_types' => true, 'sees_all_documents' => true]);
        $this->reader = User::factory()->create(['name' => 'Čtenář', 'role_id' => $readers->id]);
        $this->document = $this->makeDocument($this->author, metadata: ['invoice_number' => 'TAJNE-CISLO-FV-77']);
        $this->document->forceFill(['name' => 'Faktura TAJNY-NAZEV', 'summary' => 'TAJNE-SHRNUTI'])->save();
        $this->indexedFile($this->document, 'TAJNY-TEXT-PRILOHY Celkem k úhradě: 48 400 Kč', 'faktura.pdf');
        $this->documentAssistantModule();
        $this->fakeDocumentAssistant();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function contexts(): array
    {
        return array_values(AuditEvent::query()->where('event', AuditEventType::DocumentAssistantUsed->value)->orderBy('id')->get()
            ->map(fn (AuditEvent $event) => $event->context)->all());
    }

    private function assertNoTextInTheAudit(): void
    {
        $audit = (string) json_encode(AuditEvent::query()->where('event', AuditEventType::DocumentAssistantUsed->value)->get()->toArray(), JSON_UNESCAPED_UNICODE);
        foreach (['TAJN', 'KANAREK', 'úhradě', 'Kolik', 'dodavatel', 'Jasan', 'faktura.pdf'] as $text) {
            $this->assertStringNotContainsString($text, $audit, "The audit never keeps $text.");
        }
    }

    public function test_a_question_and_a_summary_leave_exactly_the_keys_and_no_text(): void
    {
        $this->assistantReply = fn (array $body) => $body['task'] === 'summary'
            ? ['status' => 'ok', 'summary' => 'KANAREK souhrn TAJNY-TEXT-PRILOHY', 'complete' => true, 'leaves' => 'cloud']
            : ['status' => 'ok', 'answer' => 'KANAREK odpověď TAJNY-TEXT-PRILOHY', 'found' => true, 'citations' => [['file_id' => $body['files'][0]['id'], 'quote' => 'TAJNY-TEXT-PRILOHY']], 'complete' => false, 'leaves' => 'local'];

        $this->askAbout($this->reader, $this->document, ['question' => 'Kolik je KANAREK k úhradě?', 'history' => [['question' => 'Kdo je dodavatel?', 'answer' => 'Jasan s.r.o.']]])->assertOk();
        $question = $this->lastAssistantRequest();
        $this->proposeSummary($this->author, $this->document)->assertOk();
        $summary = $this->lastAssistantRequest();

        $sent = fn (array $body) => mb_strlen($body['document']['data']) + array_sum(array_map(fn (array $file) => mb_strlen($file['text']), $body['files']));
        $this->assertSame([
            ['task' => 'question', 'module' => 'ai-asistent', 'outcome' => 'ok', 'leaves' => 'local', 'sent_chars' => $sent($question), 'complete' => false],
            ['task' => 'summary', 'module' => 'ai-asistent', 'outcome' => 'ok', 'leaves' => 'cloud', 'sent_chars' => $sent($summary), 'complete' => true],
        ], $this->contexts());
        foreach ($this->contexts() as $context) {
            $this->assertSame(self::KEYS, array_keys($context));
        }
        $events = AuditEvent::query()->where('event', AuditEventType::DocumentAssistantUsed->value)->orderBy('id')->get();
        $this->assertSame([[$this->reader->id, 'document', $this->document->id], [$this->author->id, 'document', $this->document->id]], $events->map(fn (AuditEvent $event) => [$event->actor_id, $event->subject_type, $event->subject_id])->all());
        $this->assertNoTextInTheAudit();
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::DocumentUpdated->value)->count(), 'A proposal changes nothing.');
        $this->assertSame(0, DB::table('webhook_events')->count(), 'The event is not published to modules.');
    }

    public function test_an_error_of_the_module_a_timeout_and_a_failure_of_the_client_are_audited_too(): void
    {
        config(['contexico.documents.document_assistant_per_minute' => 100]);
        $cases = [
            [['status' => 'error', 'error' => 'provider_error', 'message' => 'KANAREK'], 'provider_error', null],
            [['status' => 'error', 'error' => 'excluded', 'message' => 'KANAREK'], 'excluded', null],
            [['status' => 'error', 'error' => 'KANAREK'], 'module_error', null],
            ['timeout', 'timeout', null],
            ['unreachable', 'module_error', null],
            [['status' => 'ok', 'answer' => 'KANAREK', 'found' => 'ano', 'complete' => true, 'leaves' => 'fake'], 'invalid_answer', 'fake'],
        ];
        foreach ($cases as [$reply, $outcome, $leaves]) {
            $this->assistantReply = $reply;
            $this->askAbout($this->reader, $this->document, ['question' => 'Kolik je KANAREK k úhradě?'])->assertStatus($outcome === 'excluded' ? 422 : 502);
            $context = array_slice($this->contexts(), -1)[0];
            $this->assertSame(self::KEYS, array_keys($context));
            $this->assertSame(['question', 'ai-asistent', $outcome, $leaves, true], [$context['task'], $context['module'], $context['outcome'], $context['leaves'], $context['complete']]);
            $this->assertIsInt($context['sent_chars']);
            $this->assertGreaterThan(0, $context['sent_chars']);
        }
        $this->assertCount(count($cases), $this->contexts());
        $this->assertNoTextInTheAudit();
    }

    public function test_an_error_after_the_text_reached_the_provider_keeps_where_it_went_in_the_audit_only(): void
    {
        config(['contexico.documents.document_assistant_per_minute' => 100]);
        $cases = [
            [['status' => 'error', 'error' => 'provider_error', 'message' => 'KANAREK', 'leaves' => 'cloud'], 'provider_error', 'cloud'],
            [['status' => 'error', 'error' => 'timeout', 'message' => 'KANAREK', 'leaves' => 'remote'], 'timeout', 'remote'],
            [['status' => 'error', 'error' => 'KANAREK', 'message' => 'KANAREK', 'leaves' => 'local'], 'module_error', 'local'],
            [['status' => 'error', 'error' => 'provider_error', 'message' => 'KANAREK', 'leaves' => 'fake'], 'provider_error', 'fake'],
            [['status' => 'error', 'error' => 'provider_error', 'message' => 'KANAREK', 'leaves' => 'KANAREK'], 'provider_error', null],
            [['status' => 'error', 'error' => 'provider_error', 'leaves' => 'Cloud'], 'provider_error', null],
            [['status' => 'error', 'error' => 'timeout', 'leaves' => ['cloud']], 'timeout', null],
            [['status' => 'error', 'error' => 'timeout', 'leaves' => true], 'timeout', null],
            [['status' => 'error', 'error' => 'not_configured', 'leaves' => null], 'not_configured', null],
            [['status' => 'ok', 'answer' => 'Odpověď', 'found' => true, 'complete' => true, 'leaves' => 'everywhere'], 'invalid_answer', null],
        ];
        foreach ($cases as $i => [$reply, $outcome, $leaves]) {
            $this->assistantReply = $reply;
            $this->askAbout($this->reader, $this->document)->assertStatus(502)
                ->assertExactJson(['error' => ['code' => $outcome, 'message' => __('dms.documents.document_assistant.errors.'.$outcome)]]);
            $context = array_slice($this->contexts(), -1)[0];
            $this->assertSame(self::KEYS, array_keys($context));
            $this->assertSame([$outcome, $leaves], [$context['outcome'], $context['leaves']], "case $i");
        }
        $this->assistantReply = ['status' => 'error', 'error' => 'provider_error', 'leaves' => 'local'];
        $this->proposeSummary($this->author, $this->document)->assertStatus(502)->assertExactJson(['error' => ['code' => 'provider_error', 'message' => __('dms.documents.document_assistant.errors.provider_error')]]);
        $this->assertCount(count($cases) + 1, $this->contexts());
        $last = $this->contexts()[count($cases)];
        $this->assertSame(['summary', 'provider_error', 'local'], [$last['task'], $last['outcome'], $last['leaves']]);
        $this->assertNoTextInTheAudit();
    }

    public function test_a_call_that_throws_is_audited_in_finally(): void
    {
        $this->partialMock(ModuleClient::class, fn (MockInterface $client) => $client->shouldReceive('documentAssistant')->once()->andThrow(new RuntimeException('KANAREK selhání')));

        $this->askAbout($this->reader, $this->document)->assertStatus(500);

        $this->assertSame([['task' => 'question', 'module' => 'ai-asistent', 'outcome' => 'module_error', 'leaves' => null, 'sent_chars' => $this->contexts()[0]['sent_chars'], 'complete' => true]], $this->contexts());
    }

    public function test_nothing_is_audited_when_the_core_sends_nothing(): void
    {
        $this->proposeSummary($this->reader, $this->document)->assertForbidden();
        $this->askAbout($this->reader, $this->document, ['question' => ''])->assertStatus(422);
        Module::query()->firstOrFail()->forceFill(['settings' => ['document_assistant' => false]])->save();
        $this->askAbout($this->reader, $this->document)->assertStatus(422)->assertJsonPath('error.code', 'unsupported');

        $this->assertSame([], $this->assistantSent);
        $this->assertSame([], $this->contexts());
    }

    public function test_the_event_is_only_in_the_administrators_views_never_in_the_common_history(): void
    {
        $this->askAbout($this->author, $this->document)->assertOk();
        $this->proposeSummary($this->author, $this->document)->assertOk();
        Sanctum::actingAs($this->author);
        $this->putJson('/api/documents/'.$this->document->id.'/summary', ['summary' => 'Nové shrnutí'])->assertOk();

        $this->assertTrue(AuditFeed::isAdminOnly('document.assistant_used'));
        $this->assertContains('document.assistant_used', AuditFeed::ADMIN_ONLY_EVENTS);
        foreach ([$this->author, $this->reader, $this->admin] as $user) {
            Sanctum::actingAs($user);
            $history = array_column((array) $this->getJson('/api/documents/'.$this->document->id.'/history')->assertOk()->json('data'), 'event');
            $this->assertContains('document.updated', $history, $user->name);
            $this->assertNotContains('document.assistant_used', $history, $user->name.': the common history never has it.');
        }
        foreach ([$this->author, $this->reader] as $user) {
            Sanctum::actingAs($user);
            $this->assertNotContains('document.assistant_used', array_column((array) $this->getJson('/api/activity')->assertOk()->json('data'), 'event'), $user->name.': not even the own one.');
            $this->getJson('/api/documents/'.$this->document->id.'/audit')->assertForbidden();
        }

        Sanctum::actingAs($this->admin);
        $trail = (array) $this->getJson('/api/documents/'.$this->document->id.'/audit')->assertOk()->json('data');
        $rows = array_values(array_filter($trail, fn (array $row) => $row['event'] === 'document.assistant_used'));
        $this->assertCount(2, $rows);
        $this->assertSame('Autorka – AI u dokladu: odeslání dokladu „Faktura TAJNY-NAZEV“ modulu ai-asistent', $rows[0]['sentence']);
        $this->assertSame(['task', 'module', 'outcome', 'leaves', 'sent_chars', 'complete'], array_column($rows[0]['context'], 'key'));
        $this->assertSame(['summary', 'question'], array_map(fn (array $row) => $row['context'][0]['value'], $rows));
        $this->assertCount(2, (array) $this->getJson('/api/audit?document_id='.$this->document->id.'&event=document.assistant_used')->assertOk()->json('data'));
        $this->assertContains('document.assistant_used', array_column((array) $this->getJson('/api/activity')->assertOk()->json('data'), 'event'));

        $this->admin->forceFill(['locale' => 'en'])->save();
        $this->assertSame('Autorka – AI in the document detail: sent document “Faktura TAJNY-NAZEV” to module ai-asistent', $this->getJson('/api/documents/'.$this->document->id.'/audit')->json('data.1.sentence'));
    }
}
