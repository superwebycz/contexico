<?php

namespace Tests\Feature;

use App\Classification\InboxClassifier;
use App\Enums\AuditEventType;
use App\Enums\ModuleStatus;
use App\Jobs\ClassifyInboxItem;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\InboxItemExternalSuggestion;
use App\Models\Module;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsInbox;
use Tests\TestCase;

/**
 * Milestone 15, part A: the optional summary of a document — suggested by a module for an incoming item,
 * confirmed, changed or written by a person, audited with its value.
 */
class DocumentSummaryTest extends TestCase
{
    use BuildsDocuments, BuildsInbox, RefreshDatabase;

    private User $admin;

    private User $author;

    private DocumentType $type;

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['contexico.classification.enabled' => true]);
        $this->admin = User::factory()->admin()->create();
        $this->author = User::factory()->create();
        $this->type = $this->makeType();
        $this->department = Department::factory()->create();
    }

    /**
     * @param  list<string>  $scopes
     */
    private function client(string $slug, array $scopes = ['inbox:suggest', 'inbox:read']): ApiClient
    {
        $module = (new Module)->forceFill(['slug' => $slug, 'name' => 'Modul '.$slug, 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => $scopes, 'granted_events' => [], 'activated_at' => now()->subDays(strlen($slug))]);
        $module->save();
        $client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => $slug, 'token_prefix' => 'ctx_'.$slug, 'token_hash' => hash('sha256', 'ctx_'.$slug.'-token-0123456789abcdefghijklmnopqrstuvwxyz'), 'scopes' => $scopes]);
        $client->save();

        return $client;
    }

    private function as(string $slug): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer ctx_'.$slug.'-token-0123456789abcdefghijklmnopqrstuvwxyz');
    }

    private function suggest(InboxItem $item, string $slug, ?string $summary): void
    {
        $this->as($slug)->putJson("/api/ext/v1/inbox/$item->id/suggestion", ['document_type_id' => $this->type->id, 'department_id' => $this->department->id, ...($summary === null ? [] : ['summary' => $summary])])->assertOk();
        (new ClassifyInboxItem($item->id, false))->handle(app(InboxClassifier::class));
        $this->withHeader('Authorization', '');
    }

    public function test_the_summary_is_optional_cleaned_and_limited_to_600_characters(): void
    {
        Sanctum::actingAs($this->author);

        $plain = (int) $this->postJson('/api/documents', $this->documentPayload($this->type, $this->department))->assertCreated()->assertJsonPath('data.summary', null)->json('data.id');
        $this->assertNull(Document::query()->findOrFail($plain)->summary);

        $this->postJson('/api/documents', $this->documentPayload($this->type, $this->department, ['summary' => "  Dodávka granulí\n\tpro služební psy.  "]))->assertCreated()
            ->assertJsonPath('data.summary', 'Dodávka granulí pro služební psy.');
        $this->postJson('/api/documents', $this->documentPayload($this->type, $this->department, ['summary' => '   ']))->assertCreated()->assertJsonPath('data.summary', null);
        $this->postJson('/api/documents', $this->documentPayload($this->type, $this->department, ['summary' => str_repeat('a', 600)]))->assertCreated();
        $this->postJson('/api/documents', $this->documentPayload($this->type, $this->department, ['summary' => str_repeat('a', 601)]))->assertUnprocessable()->assertJsonValidationErrors('summary');
        $this->postJson('/api/documents', $this->documentPayload($this->type, $this->department, ['summary' => ['pole']]))->assertUnprocessable()->assertJsonValidationErrors('summary');

        $created = AuditEvent::query()->where('event', AuditEventType::DocumentCreated->value)->where('subject_id', '!=', $plain)->orderBy('id')->firstOrFail();
        $this->assertSame('Dodávka granulí pro služební psy.', $created->context['summary'] ?? null, 'Created with the value, like the metadata.');
        $this->assertArrayNotHasKey('summary', AuditEvent::query()->where('event', AuditEventType::DocumentCreated->value)->where('subject_id', $plain)->sole()->context);
    }

    public function test_only_the_author_and_the_administrator_change_it_and_the_history_shows_old_and_new_value(): void
    {
        $document = $this->makeDocument($this->author, $this->type);
        $body = fn (?string $summary) => ['name' => $document->name, 'department_id' => $document->department_id, 'metadata' => $document->metadata, 'summary' => $summary];

        Sanctum::actingAs($this->author);
        $this->putJson("/api/documents/$document->id", $body('První shrnutí dokladu.'))->assertOk()->assertJsonPath('data.summary', 'První shrnutí dokladu.');
        $this->putJson("/api/documents/$document->id", ['name' => $document->name, 'department_id' => $document->department_id])->assertOk()->assertJsonPath('data.summary', 'První shrnutí dokladu.');

        Sanctum::actingAs(User::factory()->create());
        $this->putJson("/api/documents/$document->id", $body('Cizí přepis.'))->assertForbidden();
        Sanctum::actingAs($this->admin);
        $this->putJson("/api/documents/$document->id", $body('Druhé shrnutí od správce.'))->assertOk();
        Sanctum::actingAs($this->author);
        $this->putJson("/api/documents/$document->id", $body(null))->assertOk()->assertJsonPath('data.summary', null);

        $updates = AuditEvent::query()->where('event', AuditEventType::DocumentUpdated->value)->where('subject_id', $document->id)->orderBy('id')->get();
        $this->assertCount(3, $updates, 'A request without a change records nothing.');
        $this->assertSame([
            [['field' => 'summary', 'from' => null, 'to' => 'První shrnutí dokladu.']],
            [['field' => 'summary', 'from' => 'První shrnutí dokladu.', 'to' => 'Druhé shrnutí od správce.']],
            [['field' => 'summary', 'from' => 'Druhé shrnutí od správce.', 'to' => null]],
        ], $updates->map(fn (AuditEvent $event) => $event->context['changes'])->all());

        Sanctum::actingAs($this->admin);
        $trail = (array) $this->getJson("/api/documents/$document->id/audit")->assertOk()->json('data');
        $rows = array_merge(...array_map(fn (array $row) => (array) ($row['changes'] ?? []), $trail));
        $this->assertContains(['field' => __('dms.documents.summary'), 'action' => 'changed', 'from' => 'První shrnutí dokladu.', 'to' => 'Druhé shrnutí od správce.'], $rows);
        $this->assertContains(['field' => __('dms.documents.summary'), 'action' => 'removed', 'from' => 'Druhé shrnutí od správce.', 'to' => ''], $rows);
    }

    public function test_the_pages_print_the_summary_only_as_text(): void
    {
        $document = $this->makeDocument($this->author, $this->type);
        $document->forceFill(['summary' => '<img src=x onerror=alert(1)> Shrnutí'])->save();

        Sanctum::actingAs($this->author);
        $this->getJson("/api/documents/$document->id")->assertOk()->assertJsonPath('data.summary', '<img src=x onerror=alert(1)> Shrnutí');
        $this->actingAs($this->author, 'web')->get("/documents/$document->id")->assertOk()
            ->assertSee('x-show="doc.summary"', false)->assertSee('x-text="doc.summary"', false)->assertDontSee('<img src=x', false)->assertDontSee('x-html', false);
        $this->actingAs($this->author, 'web')->get("/documents/$document->id/edit")->assertOk()->assertSee('x-model="form.summary"', false)->assertSee(__('dms.documents.summary_hint'));
    }

    public function test_a_module_suggests_the_summary_and_filing_saves_what_the_person_confirmed(): void
    {
        $this->client('ai');
        $item = $this->newItem('granule.pdf');
        $this->suggest($item, 'ai', "<b>Dodávka granulí</b>\u{202E} pro služební psy.\nSmlouva na rok 2026.");
        $this->assertSame('Dodávka granulí pro služební psy. Smlouva na rok 2026.', InboxItemExternalSuggestion::query()->sole()->summary, 'Plain text without tags and control characters.');
        $this->assertTrue(AuditEvent::query()->where('event', AuditEventType::InboxModuleSuggestionSet->value)->sole()->context['summary']);

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/inbox/$item->id")->assertOk()->assertJsonPath('data.suggestion.summary', ['text' => 'Dodávka granulí pro služební psy. Smlouva na rok 2026.', 'module_name' => 'Modul ai']);
        $this->actingAs($this->admin, 'web')->get("/inbox/$item->id")->assertOk()->assertSee('id="inbox-summary"', false)->assertSee('summarySuggestion', false);

        $id = (int) $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($this->type, $this->department, ['summary' => 'Dodávka granulí pro služební psy Policie ČR.']))->assertCreated()->json('data.document_id');
        $this->assertSame('Dodávka granulí pro služební psy Policie ČR.', Document::query()->findOrFail($id)->summary);
        $this->assertSame('changed', AuditEvent::query()->where('event', AuditEventType::InboxItemConverted->value)->sole()->context['summary']);
        $this->assertSame('Dodávka granulí pro služební psy Policie ČR.', AuditEvent::query()->where('event', AuditEventType::DocumentCreated->value)->where('subject_id', $id)->sole()->context['summary']);
        $this->assertSame(0, InboxItemExternalSuggestion::query()->count());

        foreach ([['Dodávka granulí pro služební psy. Smlouva na rok 2026.', 'accepted'], [null, 'removed']] as [$saved, $outcome]) {
            $next = $this->newItem("dalsi-$outcome.pdf");
            $this->suggest($next, 'ai', 'Dodávka granulí pro služební psy. Smlouva na rok 2026.');
            Sanctum::actingAs($this->admin);
            $this->postJson("/api/inbox/$next->id/convert", $this->documentPayload($this->type, $this->department, ['summary' => $saved]))->assertCreated();
            $this->assertSame($outcome, AuditEvent::query()->where('event', AuditEventType::InboxItemConverted->value)->latest('id')->firstOrFail()->context['summary']);
        }
    }

    public function test_rules_never_suggest_a_summary_and_a_module_without_one_changes_nothing(): void
    {
        $this->client('stary');
        $item = $this->newItem('bez-shrnuti.pdf');
        $this->suggest($item, 'stary', null);
        $this->assertNull(InboxItemExternalSuggestion::query()->sole()->summary);

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/inbox/$item->id")->assertOk()->assertJsonPath('data.suggestion.summary', null)->assertJsonPath('data.suggestion.module_name', 'Modul stary');
        $id = (int) $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($this->type, $this->department, ['summary' => 'Ručně doplněné shrnutí.']))->assertCreated()->json('data.document_id');
        $this->assertSame('Ručně doplněné shrnutí.', Document::query()->findOrFail($id)->summary);
        $this->assertSame('written', AuditEvent::query()->where('event', AuditEventType::InboxItemConverted->value)->sole()->context['summary']);

        $this->as('stary')->putJson("/api/ext/v1/inbox/{$this->newItem('dlouhy.pdf')->id}/suggestion", ['document_type_id' => $this->type->id, 'summary' => str_repeat('b', 601)])->assertUnprocessable();
    }

    public function test_the_external_api_reads_and_changes_the_summary(): void
    {
        $writer = $this->client('zapis', ['documents:read', 'documents:create', 'documents:update', 'inbox:read', 'inbox:suggest']);
        $this->client('jiny');
        $document = $this->makeDocument($this->author, $this->type);
        $document->forceFill(['summary' => 'Původní shrnutí.', 'created_via_client_id' => $writer->id])->save();

        $this->as('zapis')->getJson("/api/ext/v1/documents/$document->id")->assertOk()->assertJsonPath('data.summary', 'Původní shrnutí.');
        $this->as('zapis')->putJson("/api/ext/v1/documents/$document->id", ['name' => $document->name, 'department_id' => $document->department_id])->assertOk();
        $this->assertSame('Původní shrnutí.', $document->refresh()->summary, 'A client that sends no summary keeps it.');
        $this->as('zapis')->putJson("/api/ext/v1/documents/$document->id", ['name' => $document->name, 'department_id' => $document->department_id, 'summary' => 'Shrnutí od modulu.'])->assertOk();
        $this->assertSame('Shrnutí od modulu.', $document->refresh()->summary);
        $created = $this->as('zapis')->postJson('/api/ext/v1/documents', $this->documentPayload($this->type, $this->department, ['on_behalf_of_user_id' => $this->author->id, 'summary' => 'Založeno modulem se shrnutím.']))->assertCreated();
        $this->assertSame('Založeno modulem se shrnutím.', Document::query()->findOrFail((int) $created->json('data.id'))->summary);

        $item = $this->newItem('pro-modul.pdf');
        $this->as('zapis')->putJson("/api/ext/v1/inbox/$item->id/suggestion", ['document_type_id' => $this->type->id, 'summary' => 'Moje shrnutí.'])->assertOk();
        $this->as('jiny')->putJson("/api/ext/v1/inbox/$item->id/suggestion", ['document_type_id' => $this->type->id, 'summary' => 'Cizí shrnutí.'])->assertOk();
        $this->as('zapis')->getJson("/api/ext/v1/inbox/$item->id")->assertOk()->assertJsonPath('data.summary', 'Moje shrnutí.');
        $this->as('jiny')->getJson("/api/ext/v1/inbox/$item->id")->assertOk()->assertJsonPath('data.summary', 'Cizí shrnutí.');
    }
}
