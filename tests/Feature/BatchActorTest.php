<?php

namespace Tests\Feature;

use App\Documents\BatchActor;
use App\Documents\DocumentLinks;
use App\Documents\DocumentUpdater;
use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\Module;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

/**
 * Milestone 31, part A (T8, H6): the actor of a bulk change outside a live request. BatchActor::request() builds the
 * one synthetic request in whose name the services of the detail change documents: on three documents the audit names
 * the person (actor_id, no module client) with the IP address of the request that started the change, or none, the
 * history shows the person as for a change in the detail, the policies see the person, and the webhook of the change
 * has no module as its origin, so every module subscribed to document.updated gets it.
 */
class BatchActorTest extends TestCase
{
    use BuildsCounterparties, BuildsDocuments, RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['contexico.modules.enabled' => true]);
        $this->author = User::factory()->create(['name' => 'Jana Účetní']);
    }

    private function module(string $slug, bool $withClient): Module
    {
        $module = (new Module)->forceFill(['slug' => $slug, 'name' => ucfirst($slug), 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['documents:read'], 'granted_events' => ['document.updated'], 'webhook_url' => 'http://93.184.216.34/hook', 'webhook_secret' => 'whsec_test']);
        $module->save();
        if ($withClient) {
            (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => $slug, 'token_prefix' => 'ctx_'.$slug, 'token_hash' => hash('sha256', $slug), 'scopes' => ['documents:read']])->save();
        }

        return $module;
    }

    public function test_the_request_is_the_actors_from_the_given_address_without_a_module_client(): void
    {
        $request = BatchActor::request($this->author, '203.0.113.7');

        $this->assertSame($this->author, $request->user());
        $this->assertSame('203.0.113.7', $request->ip());
        $this->assertNull($request->attributes->get('api_client'));
        $this->assertNull(BatchActor::request($this->author, null)->ip(), 'An unknown address stays unknown.');
        $user = $request->user();
        $this->assertInstanceOf(User::class, $user);
        $this->assertTrue($user->can('update', $this->makeDocument($this->author)), 'The policies see the actor.');
        $this->assertFalse($user->can('update', $this->makeDocument(User::factory()->create())));
    }

    public function test_three_documents_changed_through_the_request_are_audited_as_the_person_and_their_webhooks_have_no_origin(): void
    {
        $plain = $this->module('odberatel', false);
        $withClient = $this->module('modul', true);
        $type = $this->makeType();
        $documents = [$this->makeDocument($this->author, $type), $this->makeDocument($this->author, $type), $this->makeDocument($this->author, $type)];
        $target = Department::factory()->create();
        $request = BatchActor::request($this->author, '203.0.113.7');

        foreach ($documents as $document) {
            app(DocumentUpdater::class)->update($request, $document, $document->name, $target->id, null, ['batch_id' => 21]);
        }

        $events = AuditEvent::query()->where('event', 'document.updated')->orderBy('id')->get();
        $this->assertCount(3, $events);
        foreach ($events as $index => $event) {
            $this->assertSame([$documents[$index]->id, $this->author->id, null, '203.0.113.7', 21], [(int) $event->subject_id, $event->actor_id === null ? null : (int) $event->actor_id, $event->client_id, $event->ip_address, $event->context['batch_id']]);
        }
        $webhooks = WebhookEvent::query()->orderBy('id')->get();
        $this->assertSame(array_fill(0, 3, null), $webhooks->pluck('origin_client_id')->all(), 'The webhook of the change has no module as its origin.');
        $this->assertSame(array_map(fn (Document $document) => ['document_id' => $document->id], $documents), $webhooks->map(fn (WebhookEvent $event) => $event->payload['data'])->all());
        $this->assertSame(3, WebhookDelivery::query()->where('module_id', $plain->id)->count());
        $this->assertSame(3, WebhookDelivery::query()->where('module_id', $withClient->id)->count(), 'No module is left out as the origin of the change.');
    }

    public function test_the_history_shows_the_person_as_for_a_change_in_the_detail(): void
    {
        $type = $this->makeType();
        $batch = $this->makeDocument($this->author, $type);
        $detail = $this->makeDocument($this->author, $type);
        $target = Department::factory()->create();
        app(DocumentUpdater::class)->update(BatchActor::request($this->author, null), $batch, $batch->name, $target->id, null, ['batch_id' => 22]);
        Sanctum::actingAs($this->author);
        $this->putJson("/api/documents/{$detail->id}", ['name' => $detail->name, 'department_id' => $target->id])->assertOk();

        $fromBatch = $this->getJson("/api/documents/{$batch->id}/history")->assertOk()->json('data.0');
        $fromDetail = $this->getJson("/api/documents/{$detail->id}/history")->assertOk()->json('data.0');

        $this->assertSame(['id' => $this->author->id, 'name' => 'Jana Účetní'], $fromBatch['actor']);
        $this->assertNull($fromBatch['client']);
        $this->assertSame([$fromDetail['actor'], $fromDetail['client']], [$fromBatch['actor'], $fromBatch['client']]);
        $this->assertStringContainsString('Jana Účetní', (string) $fromBatch['sentence']);
        $this->assertSame([null, '127.0.0.1'], AuditEvent::query()->where('event', 'document.updated')->orderBy('id')->pluck('ip_address')->all(), 'Without the address of the request the event has none.');
    }

    public function test_a_choice_of_the_business_partner_through_the_request_is_audited_as_the_person(): void
    {
        $this->module('odberatel', false);
        $this->ours();
        $type = $this->partyType('Faktura');
        $chosen = $this->counterpartyOn($this->partyDocument($type, $this->author), 'company 41862739');
        $document = $this->partyDocument($type, $this->author);

        app(DocumentLinks::class)->chooseCounterpartiesWithResult(BatchActor::request($this->author, '198.51.100.4'), $this->author, $document, [$chosen], ['batch_id' => 23]);

        $event = AuditEvent::query()->where('event', 'document.counterparty_set')->sole();
        $this->assertSame([$this->author->id, null, '198.51.100.4', 23], [(int) $event->actor_id, $event->client_id, $event->ip_address, $event->context['batch_id']]);
        $this->assertSame(0, WebhookEvent::query()->count(), 'A change of the business partner sends no webhook, as in the detail.');
    }
}
