<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\DocumentStatus;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsDocumentAssistantModule;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

/**
 * Milestone 25, decision 1A and refinement 1: PUT /api/documents/{document}/summary saves or clears the summary alone —
 * the administrator or the author, in every state of the document (an exception of P-17 like a business partner or a
 * link) — through DocumentUpdater under the row lock, with document.updated from/to in the history; the name, the
 * department, the metadata, the type version and the status stay. It asks no module.
 */
class DocumentSummarySaveTest extends TestCase
{
    use BuildsDocumentAssistantModule, BuildsDocuments, RefreshDatabase;

    private User $author;

    private User $admin;

    private User $reader;

    private Document $document;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        Http::preventStrayRequests();
        $this->author = User::factory()->create(['name' => 'Autorka']);
        $this->admin = User::factory()->admin()->create(['name' => 'Správce']);
        $readers = Role::query()->create(['name' => 'Čtenáři všeho', 'name_key' => Role::key('Čtenáři všeho'), 'all_types' => true, 'sees_all_documents' => true]);
        $this->reader = User::factory()->create(['name' => 'Čtenář', 'role_id' => $readers->id]);
        $this->document = $this->makeDocument($this->author);
    }

    /**
     * @return array{0: string, 1: int, 2: int, 3: string, 4: array<string, mixed>, 5: int}
     */
    private function untouched(Document $document): array
    {
        $document->refresh();

        return [$document->name, $document->department_id, $document->type_version, $document->status, $document->metadata, $document->created_by];
    }

    /**
     * @return TestResponse<Response>
     */
    private function save(User $user, mixed $summary): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->putJson('/api/documents/'.$this->document->id.'/summary', ['summary' => $summary]);
    }

    public function test_the_author_and_the_administrator_save_it_in_every_state_and_nothing_else_changes(): void
    {
        $previous = null;
        foreach (DocumentStatus::cases() as $index => $status) {
            $this->document->forceFill(['status' => $status->value])->save();
            $before = $this->untouched($this->document);
            $user = $index % 2 === 0 ? $this->author : $this->admin;
            $summary = "Shrnutí ve stavu {$status->value}.";

            $this->save($user, "  $summary \u{0007}")->assertOk()->assertJsonPath('data.summary', $summary)->assertJsonPath('data.status', $status->value)
                ->assertJsonPath('data.id', $this->document->id)->assertJsonMissingPath('data.assistant');

            $this->assertSame($before, $this->untouched($this->document), $status->value);
            $this->assertSame($summary, $this->document->summary);
            $event = AuditEvent::query()->where('event', AuditEventType::DocumentUpdated->value)->latest('id')->firstOrFail();
            $this->assertSame([$user->id, $this->document->id], [$event->actor_id, $event->subject_id]);
            $this->assertSame(['changed' => ['summary'], 'changes' => [['field' => 'summary', 'from' => $previous, 'to' => $summary]]], $event->context);
            $previous = $summary;
        }

        $this->save($this->author, $previous)->assertOk();
        $this->assertSame(count(DocumentStatus::cases()), AuditEvent::query()->where('event', AuditEventType::DocumentUpdated->value)->count(), 'The same summary again records nothing.');

        Sanctum::actingAs($this->reader);
        $history = (array) $this->getJson('/api/documents/'.$this->document->id.'/history')->assertOk()->json('data');
        $this->assertSame('document.updated', $history[0]['event'], 'Whoever sees the document sees the change in its history.');
        Sanctum::actingAs($this->admin);
        $rows = array_merge(...array_map(fn (array $row) => (array) ($row['changes'] ?? []), (array) $this->getJson('/api/documents/'.$this->document->id.'/audit')->assertOk()->json('data')));
        $this->assertContains(['field' => __('dms.documents.summary'), 'action' => 'added', 'from' => '', 'to' => 'Shrnutí ve stavu draft.'], $rows);
    }

    public function test_an_empty_or_null_summary_clears_it_and_the_body_is_checked(): void
    {
        $this->document->forceFill(['summary' => 'Původní shrnutí'])->save();

        foreach (['', null, "  \u{0007} "] as $empty) {
            $this->document->forceFill(['summary' => 'Původní shrnutí'])->save();
            $this->save($this->author, $empty)->assertOk()->assertJsonPath('data.summary', null);
            $this->assertNull($this->document->fresh()?->summary);
        }

        Sanctum::actingAs($this->author);
        $this->putJson('/api/documents/'.$this->document->id.'/summary', [])->assertStatus(422)->assertJsonPath('errors', ['summary' => ['Pole shrnutí musí být přítomno.']]);
        $this->save($this->author, ['Shrnutí'])->assertStatus(422)->assertJsonPath('errors', ['summary' => ['Pole shrnutí musí být text.']]);
        $this->save($this->author, str_repeat('ž', 601))->assertStatus(422)->assertJsonPath('errors', ['summary' => ['Pole shrnutí nesmí být delší než 600 znaků.']]);
        $this->save($this->author, str_repeat('ž', 600))->assertOk()->assertJsonPath('data.summary', str_repeat('ž', 600));
        $this->author->forceFill(['locale' => 'en'])->save();
        $this->save($this->author, str_repeat('ž', 601))->assertStatus(422)->assertJsonPath('errors', ['summary' => ['The summary field must not be greater than 600 characters.']]);
        $this->save($this->author, '<b>Tučně</b>')->assertOk()->assertJsonPath('data.summary', '<b>Tučně</b>');
    }

    public function test_only_the_author_and_the_administrator_and_only_of_a_visible_document(): void
    {
        $approved = $this->document;
        $approved->forceFill(['status' => DocumentStatus::Approved->value])->save();

        $this->save($this->reader, 'Cizí shrnutí')->assertForbidden();
        $this->save($this->reader, ['403 před 422'])->assertForbidden();
        $outsider = User::factory()->create(['role_id' => Role::query()->create(['name' => 'Bez typů', 'name_key' => Role::key('Bez typů'), 'all_types' => false, 'sees_all_documents' => false])->id]);
        $this->save($outsider, 'Cizí shrnutí')->assertNotFound();
        Sanctum::actingAs($this->author);
        $this->putJson('/api/documents/999999/summary', ['summary' => 'x'])->assertNotFound();
        $this->assertNull($approved->fresh()?->summary);
        $this->assertSame(0, AuditEvent::query()->count());

        $this->app['auth']->forgetGuards();
        $this->putJson('/api/documents/'.$approved->id.'/summary', ['summary' => 'x'])->assertUnauthorized();
    }

    public function test_the_detail_after_saving_carries_the_assistant_while_a_module_offers_it(): void
    {
        config(['contexico.modules.enabled' => true]);
        $this->documentAssistantModule();

        $this->save($this->author, 'Shrnutí')->assertOk()->assertJsonPath('data.assistant', ['summary' => true, 'questions' => true, 'reason' => 'no_text']);
    }
}
