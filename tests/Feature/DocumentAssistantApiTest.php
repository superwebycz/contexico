<?php

namespace Tests\Feature;

use App\Documents\DocumentAssistantText;
use App\Enums\AuditEventType;
use App\Enums\ExtractionStatus;
use App\Enums\ModuleStatus;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Module;
use App\Models\Role;
use App\Models\User;
use App\Webhooks\ModuleClient;
use App\Webhooks\WebhookDispatcher;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsDocumentAssistantCases;
use Tests\Concerns\BuildsDocumentAssistantModule;
use Tests\Concerns\FakesDocumentAssistant;
use Tests\TestCase;

/**
 * Milestone 25, part A3: POST /api/documents/{document}/summary-proposal and POST /api/documents/{document}/questions
 * with the module answering through Http::fake. The module gets exactly one document the user sees — its data block,
 * the texts of its active attachments, its department and type code, the limits with the deadline and the settings —
 * and nothing when the core refuses first (429, 404, 403, 422 in this order). Every error of the module is explained by
 * a text of the core only; nothing of the question or the answer is stored or logged.
 */
class DocumentAssistantApiTest extends TestCase
{
    use BuildsDocumentAssistantCases, BuildsDocumentAssistantModule, FakesDocumentAssistant, RefreshDatabase;

    private const CANARY = 'KANAREK-zprava-modulu-7731';

    protected User $author;

    protected User $admin;

    private User $reader;

    private User $outsider;

    protected Document $document;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        config(['contexico.modules.enabled' => true, 'contexico.modules.allow_private_network' => true]);
        $this->author = User::factory()->create(['name' => 'Autorka']);
        $this->admin = User::factory()->admin()->create(['name' => 'Správce']);
        $readers = Role::query()->create(['name' => 'Čtenáři všeho', 'name_key' => Role::key('Čtenáři všeho'), 'all_types' => true, 'sees_all_documents' => true]);
        $this->reader = User::factory()->create(['name' => 'Čtenář', 'role_id' => $readers->id]);
        $nobody = Role::query()->create(['name' => 'Žádné typy', 'name_key' => Role::key('Žádné typy'), 'all_types' => false, 'sees_all_documents' => false]);
        $this->outsider = User::factory()->create(['name' => 'Cizí', 'role_id' => $nobody->id]);
        $this->document = $this->documentWithText('Faktura FV-1 za papír', 'Celkem k úhradě: 48 400 Kč', 'faktura.pdf');
        $this->fakeDocumentAssistant();
    }

    /**
     * A draft of the author with one attachment whose text is finished.
     */
    private function documentWithText(string $name, string $text, string $file, ?Department $department = null, ?DocumentType $type = null): Document
    {
        $document = $this->makeDocument($this->author, $type);
        $document->forceFill(['name' => $name, ...($department === null ? [] : ['department_id' => $department->id])])->save();
        $this->indexedFile($document, $text, $file);

        return $document;
    }

    /**
     * @return array{error: array{code: string, message: mixed}}
     */
    private function errorJson(string $code, string $locale = 'cs'): array
    {
        return ['error' => ['code' => $code, 'message' => __('dms.documents.document_assistant.errors.'.$code, [], $locale)]];
    }

    public function test_a_summary_proposal_answers_exactly_sends_the_document_and_saves_nothing(): void
    {
        $this->documentAssistantModule(settings: ['max_input_chars' => 12000]);
        $this->document->forceFill(['summary' => 'Uložené shrnutí'])->save();
        $this->freezeTime();
        $counts = $this->rowCounts();

        $this->proposeSummary($this->author, $this->document)->assertOk()
            ->assertExactJson(['data' => ['summary' => 'Faktura za kancelářské potřeby k úhradě do 14. 4.', 'complete' => true, 'leaves' => 'fake']]);

        $this->assertCount(1, $this->assistantSent);
        $sent = $this->assistantSent[0];
        $this->assertSame('http://127.0.0.1:9311/document-assistant', $sent['url']);
        $this->assertSame(60, $sent['timeout'], 'The core waits 60 s for the document assistant.');
        $this->assertSame(1, preg_match('/^t=(\d+),v1=[0-9a-f]{64}$/', $sent['signature'], $match));
        $this->assertSame(WebhookDispatcher::signature('whsec_ai-u-dokladu', (int) ($match[1] ?? 0), $sent['body']), $sent['signature']);
        $body = $this->lastAssistantRequest();
        $this->assertSame(['task', 'locale', 'question', 'history', 'document', 'files', 'complete', 'limits', 'settings'], array_keys($body));
        $this->assertSame(['summary', 'cs', '', []], [$body['task'], $body['locale'], $body['question'], $body['history']]);
        $this->assertSame([(string) $this->document->department->name, (string) $this->document->type->code], [$body['document']['department'], $body['document']['type_code']]);
        $this->assertStringContainsString('Název: Faktura FV-1 za papír', $body['document']['data']);
        $this->assertStringNotContainsString('Uložené shrnutí', $body['document']['data'], 'A summary task does not get the saved summary.');
        $this->assertSame([['id' => $this->document->activeFiles()->sole()->id, 'name' => 'faktura.pdf', 'text' => 'Celkem k úhradě: 48 400 Kč']], $body['files']);
        $this->assertTrue($body['complete']);
        $this->assertSame(['seconds' => 60, 'bytes' => 65536, 'deadline' => round(Carbon::now()->getTimestampMs() / 1000 + 60, 3)], $body['limits']);
        $this->assertSame(['anthropic_api_key' => 'sk-ulozeny-klic', 'document_assistant' => true, 'exclude_departments' => null, 'exclude_types' => null, 'max_input_chars' => 12000], $body['settings']);
        $this->assertStringContainsString('"text":"Celkem k úhradě: 48 400 Kč"', $sent['body'], 'Unicode and slashes are not escaped.');

        $this->assertSame('Uložené shrnutí', $this->document->fresh()?->summary, 'A proposal saves nothing.');
        $this->assertSame([...$counts, 'audit_events' => $counts['audit_events'] + 1], $this->rowCounts(), 'No new row but the audit.');
    }

    public function test_a_question_answers_exactly_and_the_question_and_history_go_cleaned_as_untrusted_data(): void
    {
        $this->documentAssistantModule();
        $this->document->forceFill(['summary' => 'Uložené shrnutí'])->save();
        $this->assistantReply = ['status' => 'ok', 'answer' => 'K úhradě je 48 400 Kč.', 'found' => true, 'citations' => [['file_id' => $this->document->activeFiles()->sole()->id, 'quote' => 'Celkem k úhradě: 48 400 Kč']], 'complete' => true, 'leaves' => 'cloud'];
        $log = Log::spy();

        $this->askAbout($this->reader, $this->document, ['question' => "Kolik\u{2028}je\t k\u{0007} úhradě?", 'history' => [
            ['question' => "Kdo je\n dodavatel?", 'answer' => "Jasan\u{2029}s.r.o.\u{0000}"],
            ['question' => 'A splatnost?', 'answer' => '14. 4.'],
        ]])->assertOk()->assertExactJson(['data' => [
            'answer' => 'K úhradě je 48 400 Kč.',
            'found' => true,
            'complete' => true,
            'leaves' => 'cloud',
            'citations' => [['file_id' => $this->document->activeFiles()->sole()->id, 'file_name' => 'faktura.pdf', 'quote' => 'Celkem k úhradě: 48 400 Kč']],
        ]]);

        $body = $this->lastAssistantRequest();
        $this->assertSame(['question', 'Kolik je k úhradě?'], ['question', $body['question']]);
        $this->assertSame([['question' => 'Kdo je dodavatel?', 'answer' => 'Jasan s.r.o.'], ['question' => 'A splatnost?', 'answer' => '14. 4.']], $body['history']);
        $this->assertStringContainsString('Shrnutí: Uložené shrnutí', $body['document']['data'], 'A question gets the saved summary.');
        $this->assertNothingLogged($log);
        $this->assertNowhereInTheDatabase('Kolik');
        $this->assertNowhereInTheDatabase('dodavatel');
        $this->assertNowhereInTheDatabase('K úhradě je');
    }

    public function test_the_module_gets_only_this_document_and_its_active_attachments(): void
    {
        $this->documentAssistantModule();
        $legal = Department::factory()->create(['name' => 'Účtárna']);
        $this->documentWithText('Jiný doklad', 'TAJNY-TEXT-JINEHO-DOKLADU', 'jiny.pdf', $legal);
        $removed = $this->indexedFile($this->document, 'TEXT-ODEBRANE-PRILOHY', 'odebrana.pdf');
        $removed->forceFill(['removed_at' => now()])->save();
        $second = $this->indexedFile($this->document, 'Dodací list: zboží převzato.', 'dodaci-list.pdf');
        $pending = $this->indexedFile($this->document, null, 'ceka.pdf', ExtractionStatus::Pending);

        foreach ([[$this->author, 'summary'], [$this->reader, 'question']] as [$user, $task]) {
            ($task === 'summary' ? $this->proposeSummary($user, $this->document) : $this->askAbout($user, $this->document))->assertOk();
            $body = $this->lastAssistantRequest();
            $this->assertSame([$this->document->activeFiles()->orderBy('id')->first()?->id, $second->id], array_column($body['files'], 'id'), $task);
            $this->assertNotContains($pending->id, array_column($body['files'], 'id'));
            $this->assertSame((string) $this->document->department->name, $body['document']['department']);
            $raw = (string) json_encode($body, JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('TAJNY-TEXT-JINEHO-DOKLADU', $raw);
            $this->assertStringNotContainsString('Jiný doklad', $raw);
            $this->assertStringNotContainsString('Účtárna', $raw);
            $this->assertStringNotContainsString('TEXT-ODEBRANE-PRILOHY', $raw, 'A removed attachment never goes.');
        }
    }

    public function test_the_question_and_the_history_are_checked_before_anything_is_sent(): void
    {
        $this->documentAssistantModule();
        config(['contexico.documents.document_assistant_per_minute' => 100]);
        $exchange = ['question' => 'Kdo je dodavatel?', 'answer' => 'Jasan s.r.o.'];
        $log = Log::spy();
        $invalid = [
            'no question' => [['question' => null], 'question'],
            'empty question' => [['question' => '   '], 'question'],
            'only control characters' => [['question' => "\u{0007}\u{2028}\u{0000}"], 'question'],
            'question not a string' => [['question' => ['Kolik?']], 'question'],
            'question of 501 characters' => [['question' => str_repeat('ř', 501)], 'question'],
            'history not a list' => [['history' => 'Kdo?'], 'history'],
            'history an object' => [['history' => ['first' => $exchange]], 'history'],
            'four exchanges' => [['history' => [$exchange, $exchange, $exchange, $exchange]], 'history'],
            'exchange not an object' => [['history' => ['Kdo je dodavatel?']], 'history.0'],
            'exchange without an answer' => [['history' => [['question' => 'Kdo?']]], 'history.0.answer'],
            'previous question of only control characters' => [['history' => [['question' => "\u{0007}\u{2028}", 'answer' => 'Jasan']]], 'history.0.question'],
            'exchange with a role' => [['history' => [[...$exchange, 'role' => 'system']]], 'history.0'],
            'exchange as a pair' => [['history' => [['Kdo?', 'Jasan']]], 'history.0'],
            'answer not a string' => [['history' => [['question' => 'Kdo?', 'answer' => ['Jasan']]]], 'history.0.answer'],
            'previous question of 501 characters' => [['history' => [['question' => str_repeat('a', 501), 'answer' => 'Jasan']]], 'history.0.question'],
            'previous answer of 1001 characters' => [['history' => [['question' => 'Kdo?', 'answer' => str_repeat('a', 1001)]]], 'history.0.answer'],
        ];
        foreach ($invalid as $case => [$body, $field]) {
            $this->askAbout($this->reader, $this->document, $body)->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->assertSame([], $this->assistantSent, 'Nothing was sent.');
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::DocumentAssistantUsed->value)->count(), 'A refused question is no call of the module.');

        $this->askAbout($this->reader, $this->document, ['question' => str_repeat('ř', 500), 'history' => [
            ['question' => str_repeat('a', 500), 'answer' => str_repeat('ž', 1000)], $exchange, $exchange,
        ]])->assertOk();
        $this->askAbout($this->reader, $this->document, ['history' => null])->assertOk();
        $this->askAbout($this->reader, $this->document, ['history' => []])->assertOk();
        $this->askAbout($this->reader, $this->document, ['history' => [['question' => 'Kdo?', 'answer' => ''], ['question' => 'A kdy?', 'answer' => null]]])->assertOk();
        $this->assertSame([['question' => 'Kdo?', 'answer' => ''], ['question' => 'A kdy?', 'answer' => '']], $this->lastAssistantRequest()['history'], 'An answer that was empty (found false) may follow.');
        $this->assertCount(4, $this->assistantSent, 'The bounds themselves pass.');
        $this->assertNothingLogged($log);

        $this->askAbout($this->reader, $this->document, ['history' => [$exchange, $exchange, $exchange, $exchange]])->assertStatus(422)
            ->assertJsonPath('errors.history.0', 'Pole předchozí otázky nesmí mít více než 3 položek.');
        $this->askAbout($this->reader, $this->document, ['history' => [['question' => 'Kdo?', 'answer' => str_repeat('a', 1001)]]])->assertStatus(422)
            ->assertJsonPath('errors', ['history.0.answer' => ['Pole předchozí odpověď nesmí být delší než 1000 znaků.']]);
        $this->askAbout($this->reader, $this->document, ['question' => ''])->assertStatus(422)->assertJsonPath('errors', ['question' => ['Pole otázka je povinné.']]);
        $this->reader->forceFill(['locale' => 'en'])->save();
        $this->askAbout($this->reader, $this->document, ['history' => [$exchange, $exchange, $exchange, $exchange]])->assertStatus(422)
            ->assertJsonPath('errors.history.0', 'The previous questions field must not have more than 3 items.');
        $this->askAbout($this->reader, $this->document, ['history' => [['question' => 'Kdo?', 'answer' => str_repeat('a', 1001)]]])->assertStatus(422)
            ->assertJsonPath('errors', ['history.0.answer' => ['The previous answer field must not be greater than 1000 characters.']]);
        $this->askAbout($this->reader, $this->document, ['question' => "\u{0007}"])->assertStatus(422)->assertJsonPath('errors', ['question' => ['The question field is required.']]);
        $this->askAbout($this->reader, $this->document, ['history' => [$exchange, ['question' => "\u{200B}\u{0007}", 'answer' => '']]])->assertStatus(422)
            ->assertJsonPath('errors', ['history.1.question' => ['The previous question field is required.']]);
        $this->assertCount(4, $this->assistantSent);
    }

    public function test_the_endpoints_need_a_signed_in_user_and_take_only_post(): void
    {
        $this->documentAssistantModule();
        $id = $this->document->id;

        $this->postJson("/api/documents/$id/summary-proposal")->assertUnauthorized();
        $this->postJson("/api/documents/$id/questions", ['question' => 'Kolik?'])->assertUnauthorized();
        $this->putJson("/api/documents/$id/summary", ['summary' => 'Nové'])->assertUnauthorized();
        $this->withToken('neplatny-token')->postJson("/api/documents/$id/questions", ['question' => 'Kolik?'])->assertUnauthorized();
        $this->flushHeaders();

        Sanctum::actingAs($this->author);
        $this->getJson("/api/documents/$id/summary-proposal")->assertStatus(405);
        $this->getJson("/api/documents/$id/questions?question=Kolik")->assertStatus(405);
        $this->postJson("/api/documents/$id/summary", ['summary' => 'Nové'])->assertStatus(405);
        $this->postJson('/api/documents/abc/questions', ['question' => 'Kolik?'])->assertNotFound();
        $this->post("/api/documents/$id/questions", ['question' => 'Kolik je k úhradě?'])->assertOk();
        $this->assertCount(1, $this->assistantSent, 'A form-encoded body works too.');
    }

    public function test_the_answers_come_in_the_order_429_404_403_422_502(): void
    {
        $module = $this->documentAssistantModule();
        $hidden = $this->makeDocument($this->admin, $this->makeType());
        config(['contexico.documents.document_assistant_per_minute' => 10]);

        for ($i = 0; $i < 10; $i++) {
            $this->proposeSummary($this->outsider, $hidden)->assertNotFound();
        }
        $this->proposeSummary($this->outsider, $hidden)->assertStatus(429);
        $this->askAbout($this->outsider, $this->document, ['question' => ''])->assertStatus(429);
        $this->assertSame([], $this->assistantSent);

        $this->askAbout($this->outsider, $this->document, ['question' => ''])->assertStatus(429);
        $this->travel(61)->seconds();
        $this->askAbout($this->outsider, $this->document, ['question' => ''])->assertNotFound();
        $this->proposeSummary($this->outsider, $this->document)->assertNotFound();
        $this->putJson('/api/documents/'.$this->document->id.'/summary', [])->assertNotFound();
        $this->proposeSummary($this->reader, $this->document)->assertForbidden();
        Sanctum::actingAs($this->reader);
        $this->putJson('/api/documents/'.$this->document->id.'/summary', ['summary' => ['403 před 422']])->assertForbidden();
        $this->askAbout($this->reader, $this->document, ['question' => ''])->assertStatus(422)->assertJsonValidationErrors('question');
        $this->assertSame([], $this->assistantSent, 'Nothing is sent before 502.');
        Http::assertNothingSent();

        $module->forceFill(['settings' => ['document_assistant' => false]])->save();
        $this->askAbout($this->reader, $this->document)->assertStatus(422)->assertExactJson($this->errorJson('unsupported'));
        $module->forceFill(['settings' => ['document_assistant' => true]])->save();
        $this->assistantReply = ['status' => 'error', 'error' => 'provider_error', 'message' => self::CANARY];
        $this->askAbout($this->reader, $this->document)->assertStatus(502)->assertExactJson($this->errorJson('provider_error'));
        $this->assertCount(1, $this->assistantSent);
    }

    public function test_the_core_limits_requests_per_minute_of_each_user_on_both_endpoints_together(): void
    {
        $this->documentAssistantModule();
        for ($i = 0; $i < 5; $i++) {
            $this->askAbout($this->author, $this->document)->assertOk();
            $this->proposeSummary($this->author, $this->document)->assertOk();
        }
        $this->askAbout($this->author, $this->document)->assertStatus(429);
        $this->proposeSummary($this->author, $this->document)->assertStatus(429);
        Sanctum::actingAs($this->author);
        $this->putJson('/api/documents/'.$this->document->id.'/summary', ['summary' => 'Ruční shrnutí'])->assertOk();
        $this->askAbout($this->reader, $this->document)->assertOk();
        $this->assertCount(11, $this->assistantSent, 'The eleventh request of the author did not reach the module.');
        $this->travel(61)->seconds();
        $this->askAbout($this->author, $this->document)->assertOk();

        $request = Request::create('/api/documents/'.$this->document->id.'/questions', 'POST');
        $request->setUserResolver(fn () => $this->author);
        $limiter = RateLimiter::limiter('document-assistant');
        $this->assertNotNull($limiter);
        $limit = $limiter($request);
        $this->assertInstanceOf(Limit::class, $limit, 'One limit, not a list: the hourly and daily limits are the module\'s.');
        $this->assertSame([10, 60, (string) $this->author->id], [$limit->maxAttempts, $limit->decaySeconds, (string) $limit->key]);
        $this->assertSame(10, config('contexico.documents.document_assistant_per_minute'));
        $this->assertSame(60, config('contexico.modules.document_assistant_timeout_seconds'));
        $this->assertStringContainsString("\nDOCUMENT_ASSISTANT_PER_MINUTE=10\n", (string) file_get_contents(base_path('.env.example')));
    }

    public function test_every_error_of_the_module_and_of_the_client_has_its_status_and_text_of_the_core(): void
    {
        $this->documentAssistantModule();
        config(['contexico.documents.document_assistant_per_minute' => 100]);
        $error = fn (string $code) => ['status' => 'error', 'error' => $code, 'message' => self::CANARY];
        $cases = [
            'disabled' => [$error('disabled'), 200, 422, 'unsupported'],
            'excluded by the .env of the module' => [$error('excluded'), 200, 422, 'excluded'],
            'invalid_question' => [$error('invalid_question'), 200, 422, 'invalid_question'],
            'deadline_passed' => [$error('deadline_passed'), 200, 502, 'deadline_passed'],
            'limit_reached' => [$error('limit_reached'), 200, 502, 'limit_reached'],
            'not_configured' => [$error('not_configured'), 200, 502, 'not_configured'],
            'timeout of the model' => [$error('timeout'), 200, 502, 'timeout'],
            'provider_error' => [$error('provider_error'), 200, 502, 'provider_error'],
            'unknown code' => [$error('quota_'.self::CANARY), 200, 502, 'module_error'],
            'code not a string' => [['status' => 'error', 'error' => ['x'], 'message' => self::CANARY], 200, 502, 'module_error'],
            'unknown status' => [['status' => 'thinking', 'message' => self::CANARY], 200, 502, 'invalid_answer'],
            'no status' => [['answer' => self::CANARY], 200, 502, 'invalid_answer'],
            'not JSON' => ['<html>'.self::CANARY.'</html>', 200, 502, 'invalid_answer'],
            'HTTP 500' => [['message' => self::CANARY], 500, 502, 'module_error'],
            'signature refused' => [['message' => self::CANARY], 401, 502, 'module_error'],
            'core limit of 60 s' => ['timeout', 200, 502, 'timeout'],
            'unreachable' => ['unreachable', 200, 502, 'module_error'],
        ];
        $log = Log::spy();
        $counts = $this->rowCounts();
        foreach ($cases as $case => [$reply, $status, $http, $code]) {
            $this->assistantReply = $reply;
            $this->assistantStatus = $status;
            foreach ([$this->askAbout($this->author, $this->document), $this->proposeSummary($this->author, $this->document)] as $response) {
                $response->assertStatus($http)->assertExactJson($this->errorJson($code));
                $this->assertStringNotContainsString('KANAREK', (string) $response->getContent(), "$case: the message of the module never reaches the user.");
            }
        }
        $this->assertCount(2 * count($cases), $this->assistantSent);
        $this->assertSame(2 * count($cases), AuditEvent::query()->where('event', AuditEventType::DocumentAssistantUsed->value)->count(), 'Every call is audited.');
        $this->assertSame([...$counts, 'audit_events' => $counts['audit_events'] + 2 * count($cases)], $this->rowCounts(), 'No new row but the audit.');
        $this->assertNothingLogged($log);
        $this->assertNowhereInTheDatabase('KANAREK');

        $this->author->forceFill(['locale' => 'en'])->save();
        $this->assistantReply = $error('limit_reached');
        $this->assistantStatus = 200;
        $this->askAbout($this->author, $this->document)->assertStatus(502)->assertExactJson(['error' => ['code' => 'limit_reached', 'message' => 'The limit of the AI module is used up. Try again later.']]);
        $this->author->forceFill(['locale' => 'cs'])->save();
        $this->askAbout($this->author, $this->document)->assertStatus(502)->assertExactJson(['error' => ['code' => 'limit_reached', 'message' => 'Limit AI modulu je vyčerpaný. Zkuste to později.']]);
    }

    public function test_the_assistant_answers_unsupported_whenever_it_is_off_and_sends_nothing(): void
    {
        $unsupported = $this->errorJson('unsupported');
        $this->askAbout($this->author, $this->document)->assertStatus(422)->assertExactJson($unsupported);
        $module = $this->documentAssistantModule(on: false);
        $this->proposeSummary($this->author, $this->document)->assertStatus(422)->assertExactJson($unsupported);
        $module->forceFill(['settings' => ['document_assistant' => true], 'status' => ModuleStatus::Inactive])->save();
        $this->askAbout($this->author, $this->document)->assertStatus(422)->assertExactJson($unsupported);
        $module->forceFill(['status' => ModuleStatus::Active])->save();
        config(['contexico.modules.enabled' => false]);
        $this->proposeSummary($this->author, $this->document)->assertStatus(422)->assertExactJson($unsupported);
        $this->assertSame([], $this->assistantSent);
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::DocumentAssistantUsed->value)->count());
    }

    public function test_an_excluded_department_or_type_sends_nothing_and_a_near_miss_is_sent(): void
    {
        $this->documentAssistantModule(settings: ['exclude_departments' => "  PRÁVNÍ \t  oddělení , Jiné", 'exclude_types' => ' INTERNI_SMERNICE ,  cenik ']);
        $legal = Department::factory()->create(['name' => 'Právní oddělení']);
        $nearLegal = Department::factory()->create(['name' => 'Právní oddělení Brno']);
        $directive = $this->makeType();
        $directive->forceFill(['code' => 'interni_smernice'])->save();
        $nearDirective = $this->makeType();
        $nearDirective->forceFill(['code' => 'interni_smernice_archiv'])->save();

        foreach ([[$legal, null], [null, $directive]] as [$department, $type]) {
            $excluded = $this->documentWithText('Vyloučený doklad', 'Tajný text', 'tajne.pdf', $department, $type);
            $this->proposeSummary($this->author, $excluded)->assertStatus(422)->assertExactJson($this->errorJson('excluded'));
            $this->askAbout($this->reader, $excluded)->assertStatus(422)->assertExactJson($this->errorJson('excluded'));
        }
        $this->assertSame([], $this->assistantSent);
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::DocumentAssistantUsed->value)->count());

        $near = $this->documentWithText('Blízký doklad', 'Text blízkého dokladu', 'blizky.pdf', $nearLegal, $nearDirective);
        $this->proposeSummary($this->author, $near)->assertOk();
        $this->askAbout($this->reader, $near)->assertOk();
        $this->assertCount(2, $this->assistantSent);
    }

    public function test_a_summary_needs_a_finished_text_and_a_question_goes_with_the_data_alone(): void
    {
        $this->documentAssistantModule();
        $without = $this->makeDocument($this->author);
        $this->indexedFile($without, null, 'sken.pdf', ExtractionStatus::Skipped);
        $pending = $this->makeDocument($this->author);
        $this->indexedFile($pending, null, 'ceka.pdf', ExtractionStatus::Pending);
        $empty = $this->makeDocument($this->author);
        $this->indexedFile($empty, '', 'prazdna.pdf');

        $this->proposeSummary($this->author, $without)->assertStatus(422)->assertExactJson(['error' => ['code' => 'no_text', 'message' => 'Přílohy nemají čitelný text.']]);
        $this->proposeSummary($this->author, $pending)->assertStatus(422)->assertExactJson(['error' => ['code' => 'text_pending', 'message' => 'Text příloh ještě není připravený.']]);
        $this->proposeSummary($this->author, $empty)->assertStatus(422)->assertExactJson($this->errorJson('no_text'));
        $this->assertSame([], $this->assistantSent);

        $this->askAbout($this->reader, $without)->assertOk();
        $body = $this->lastAssistantRequest();
        $this->assertSame([], $body['files']);
        $this->assertStringContainsString('Číslo faktury: FV-1', $body['document']['data']);
    }

    public function test_a_key_goes_to_a_module_outside_the_network_only_over_https(): void
    {
        $this->documentAssistantModule(origin: 'http://93.184.216.34:9311');

        $this->askAbout($this->author, $this->document)->assertStatus(422)->assertExactJson($this->errorJson('insecure_remote'));
        $this->assertSame([], $this->assistantSent);
    }

    public function test_the_text_of_a_document_goes_to_a_module_outside_the_network_only_over_https_even_without_a_key(): void
    {
        config(['contexico.documents.document_assistant_per_minute' => 100]);
        $this->documentAssistantModule(settings: ['anthropic_api_key' => null], origin: 'http://93.184.216.34:9311');

        $this->proposeSummary($this->author, $this->document)->assertStatus(422)->assertExactJson($this->errorJson('insecure_remote'));
        $this->askAbout($this->reader, $this->document)->assertStatus(422)->assertExactJson($this->errorJson('insecure_remote'));
        $this->reader->forceFill(['locale' => 'en'])->save();
        $this->askAbout($this->reader, $this->document)->assertStatus(422)->assertExactJson($this->errorJson('insecure_remote', 'en'));
        $this->assertSame([], $this->assistantSent);
        Http::assertNothingSent();
        $audit = AuditEvent::query()->where('event', AuditEventType::DocumentAssistantUsed->value)->orderBy('id')->get()->map(fn (AuditEvent $event) => [$event->context['task'], $event->context['outcome'], $event->context['leaves']])->all();
        $this->assertSame([['summary', 'insecure_remote', null], ['question', 'insecure_remote', null], ['question', 'insecure_remote', null]], $audit);

        foreach (['https://93.184.216.34:9311', 'http://127.0.0.1:9311', 'http://10.0.0.5:9311', 'http://192.168.1.20:9311'] as $origin) {
            Module::query()->delete();
            $this->documentAssistantModule(settings: ['anthropic_api_key' => null], origin: $origin);
            $this->proposeSummary($this->author, $this->document)->assertOk();
            $this->askAbout($this->reader, $this->document)->assertOk();
            $this->assertSame([$origin.'/document-assistant', $origin.'/document-assistant'], array_column(array_slice($this->assistantSent, -2), 'url'), $origin);
        }
        $this->assertCount(8, $this->assistantSent, 'https anywhere, http within the network.');
    }

    public function test_the_body_of_a_multibyte_document_at_the_highest_limit_stays_within_the_cap_of_the_route(): void
    {
        $this->documentAssistantModule(settings: ['max_input_chars' => 100000]);
        $long = $this->makeDocument($this->author);
        $line = "🐎🐎🐎🐎🐎🐎 東京 kůň\n";
        $this->indexedFile($long, str_repeat($line, 5000), 'dlouha-1.pdf');
        $this->indexedFile($long, str_repeat($line, 5000), 'dlouha-2.pdf');

        foreach ([[$this->author, 'summary'], [$this->reader, 'question']] as [$user, $task]) {
            ($task === 'summary' ? $this->proposeSummary($user, $long) : $this->askAbout($user, $long, ['question' => str_repeat('🐎', 500), 'history' => array_fill(0, 3, ['question' => str_repeat('東', 500), 'answer' => str_repeat('🐎', 1000)])]))
                ->assertOk()->assertJsonPath('data.complete', false);
            $sent = array_slice($this->assistantSent, -1)[0]['body'];
            $this->assertLessThanOrEqual(ModuleClient::MAX_DOCUMENT_ASSISTANT_BYTES, strlen($sent), $task);
            $this->assertGreaterThan(200000, strlen($sent), "$task: the cap of the route decided, not the character limit.");
            $this->assertFalse($this->lastAssistantRequest()['complete']);
        }
        $this->assertSame(262144, ModuleClient::MAX_DOCUMENT_ASSISTANT_BYTES);
        $this->assertSame(ModuleClient::MAX_DOCUMENT_ASSISTANT_BYTES, DocumentAssistantText::MAX_BODY_BYTES);
    }

    public function test_an_invalid_limit_of_the_module_means_the_default_of_12000_characters(): void
    {
        $long = $this->makeDocument($this->author);
        $this->indexedFile($long, str_repeat('Odstavec smlouvy o dílo s ujednáním. ', 3000), 'smlouva.pdf');

        foreach ([0, -5, 'abc', null, 1.5, 2_000_000] as $setting) {
            Module::query()->delete();
            $this->documentAssistantModule(settings: ['max_input_chars' => $setting]);
            $this->proposeSummary($this->author, $long)->assertOk()->assertJsonPath('data.complete', false);
            $sent = AuditEvent::query()->where('event', AuditEventType::DocumentAssistantUsed->value)->latest('id')->firstOrFail()->context['sent_chars'];
            $body = $this->lastAssistantRequest();
            $chars = mb_strlen($body['document']['data']) + array_sum(array_map(fn (array $file) => mb_strlen($file['text']), $body['files']));
            $this->assertSame($chars, $sent, var_export($setting, true));
            $this->assertLessThanOrEqual($setting === 2_000_000 ? DocumentAssistantText::MAX_LIMIT : DocumentAssistantText::DEFAULT_LIMIT, $chars, var_export($setting, true));
            $this->assertGreaterThan($setting === 2_000_000 ? DocumentAssistantText::DEFAULT_LIMIT : DocumentAssistantText::MIN_LIMIT, $chars, var_export($setting, true));
        }
    }

    #[Group('extraction-binaries')]
    public function test_a_viewer_and_an_approver_may_ask_but_neither_summarize_nor_save_and_an_outsider_gets_404(): void
    {
        $cases = $this->buildDocumentAssistantCases();
        $this->documentAssistantModule();
        config(['contexico.documents.document_assistant_per_minute' => 100]);

        foreach ([[$cases->viewer, $cases->twoAttachments], [$cases->viewer, $cases->approved], [$cases->approver, $cases->inApproval], [$cases->approver, $cases->approved]] as [$user, $document]) {
            $this->proposeSummary($user, $document)->assertForbidden();
            $this->putJson('/api/documents/'.$document->id.'/summary', ['summary' => 'Cizí shrnutí'])->assertForbidden();
            $this->askAbout($user, $document)->assertOk();
        }
        $this->assertCount(4, $this->assistantSent);

        foreach ([$cases->twoAttachments, $cases->inApproval, $cases->approved, $cases->hidden] as $document) {
            $this->proposeSummary($cases->outsider, $document)->assertNotFound();
            $this->askAbout($cases->outsider, $document)->assertNotFound();
            Sanctum::actingAs($cases->outsider);
            $this->putJson('/api/documents/'.$document->id.'/summary', ['summary' => 'Cizí shrnutí'])->assertNotFound();
        }
        $this->askAbout($cases->viewer, $cases->hidden)->assertNotFound();
        $this->assertCount(4, $this->assistantSent, 'An invisible document sends nothing.');

        foreach ([$cases->author, $cases->admin] as $user) {
            foreach ([$cases->twoAttachments, $cases->inApproval, $cases->approved] as $document) {
                $this->proposeSummary($user, $document)->assertOk();
            }
        }
        $this->assertNull($cases->approved->fresh()?->summary);

        $this->askAbout($cases->viewer, $cases->twoAttachments)->assertOk();
        $body = $this->lastAssistantRequest();
        $this->assertSame([$cases->invoiceFile->id, $cases->deliveryNoteFile->id], array_column($body['files'], 'id'));
        $this->assertStringNotContainsString('51 900', (string) json_encode($body, JSON_UNESCAPED_UNICODE), 'The text of the removed attachment never goes.');
        $this->assertSame(['Správa domů', 'faktura'], [$body['document']['department'], $body['document']['type_code']]);
    }
}
