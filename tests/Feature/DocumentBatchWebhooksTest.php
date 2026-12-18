<?php

namespace Tests\Feature;

use App\Documents\DocumentBatchProcessor;
use App\Documents\DocumentBatchRules;
use App\Enums\DeliveryStatus;
use App\Enums\ModuleStatus;
use App\Jobs\ApplyDocumentBatch;
use App\Models\ApiClient;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentType;
use App\Models\Module;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Webhooks\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsDocumentBatches;
use Tests\TestCase;

/**
 * Milestone 31, part C (T16, H10, acceptance 9): what a bulk change sends to the modules. A change of the department
 * or of a field sends one document.updated per changed document to a module subscribed to it, exactly as the detail
 * does, and the dispatcher delivers them WebhookDispatcher::BATCH (50) a run; a change of the business partners and
 * the restore of the automatic ones send none. No batch_id goes out, neither in a webhook nor in the external API.
 */
class DocumentBatchWebhooksTest extends TestCase
{
    use BuildsCounterparties, BuildsDocumentBatches, RefreshDatabase;

    private const TOKEN = 'ctx_hromadna-zmena-modul-0123456789abcdefghijklmnop';

    private User $author;

    private Department $finance;

    private Department $sales;

    private DocumentType $invoice;

    /**
     * The faked queue of the test.
     */
    private QueueFake $queue;

    /**
     * Modules on, one module subscribed to document.updated with a client that reads documents, the author, two
     * departments and Faktura M31 with business partners and a note; the queue is faked.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->queue = Queue::fake();
        config(['contexico.modules.enabled' => true]);
        $module = (new Module)->forceFill(['slug' => 'odberatel', 'name' => 'Odběratel', 'version' => '1.0.0', 'status' => ModuleStatus::Active, 'manifest' => ['scopes' => ['documents:read']], 'granted_scopes' => ['documents:read'],
            'granted_events' => ['document.updated', 'document.created'], 'webhook_url' => 'http://93.184.216.34/hook', 'webhook_secret' => 'whsec_test']);
        $module->save();
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'Odběratel', 'token_prefix' => substr(self::TOKEN, 0, 12), 'token_hash' => hash('sha256', self::TOKEN), 'scopes' => ['documents:read']])->save();
        $this->author = User::factory()->create();
        $this->finance = Department::factory()->create();
        $this->sales = Department::factory()->create();
        $this->invoice = $this->partyType('Faktura M31');
        $this->invoice->defineFields([['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null]]);
    }

    /**
     * Drafts of Faktura M31 of the author in Účtárna, stored before any module listens to them.
     *
     * @return list<Document>
     */
    private function drafts(int $count): array
    {
        $documents = array_map(fn (int $i) => Document::factory()->ownedBy($this->author)->create([
            'document_type_id' => $this->invoice->id, 'type_version' => $this->invoice->version, 'department_id' => $this->finance->id, 'name' => 'Faktura '.$i, 'metadata' => [],
        ]), range(1, $count));
        WebhookDelivery::query()->delete();
        WebhookEvent::query()->delete();

        return $documents;
    }

    /**
     * Starts the change of the documents by the author and runs every part the queue holds, as the worker would.
     *
     * @param  list<Document>  $documents
     * @param  array<string, mixed>  $value
     */
    private function change(array $documents, string $action, array $value): DocumentBatch
    {
        $this->startBatch($this->author, ['mode' => 'ids', 'ids' => array_map(fn (Document $document) => $document->id, $documents)], $action, $value)->assertSuccessful();
        $ran = 0;
        while (($job = $this->queue->pushed(ApplyDocumentBatch::class)->values()->get($ran)) instanceof ApplyDocumentBatch) {
            $ran++;
            $job->handle(app(DocumentBatchProcessor::class), app(DocumentBatchRules::class));
        }
        $batch = DocumentBatch::query()->latest('id')->firstOrFail();
        $this->assertSame(DocumentBatch::DONE, $batch->status);

        return $batch;
    }

    public function test_h10_a_change_of_sixty_departments_sends_sixty_events_delivered_fifty_a_run(): void
    {
        $documents = $this->drafts(60);

        $batch = $this->change($documents, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);

        $this->assertSame(60, $batch->counts['changed'] ?? null);
        $this->assertSame(2, $this->queue->pushed(ApplyDocumentBatch::class)->count(), 'Sixty documents above a small change: two parts of fifty.');
        $events = WebhookEvent::query()->orderBy('id')->get();
        $this->assertSame(array_fill(0, 60, 'document.updated'), $events->pluck('type')->all());
        $this->assertSame(array_map(fn (Document $document) => ['document_id' => $document->id], $documents), $events->map(fn (WebhookEvent $event) => $event->payload['data'])->all(), 'One event per changed document with only its id.');
        $this->assertSame(60, WebhookDelivery::query()->where('status', DeliveryStatus::Pending->value)->count());
        foreach ($events as $event) {
            $this->assertStringNotContainsString('batch', (string) json_encode($event->payload), 'No batch_id goes to a module.');
        }

        Http::fake(['*' => Http::response('', 204)]);
        $dispatcher = app(WebhookDispatcher::class);
        $this->assertSame([WebhookDispatcher::BATCH, 10, 0], [$dispatcher->dispatchDue(), $dispatcher->dispatchDue(), $dispatcher->dispatchDue()], 'The dispatcher sends fifty a run.');
        $this->assertSame(60, WebhookDelivery::query()->where('status', DeliveryStatus::Delivered->value)->count());
        Http::assertSentCount(60);
    }

    public function test_a_change_of_a_field_sends_one_event_per_changed_document_and_a_change_of_partners_none(): void
    {
        $this->ours();
        $documents = $this->drafts(3);
        $partner = $this->counterpartyOn($this->drafts(1)[0], 'company 41862739');
        WebhookDelivery::query()->delete();
        WebhookEvent::query()->delete();

        $this->change($documents, DocumentBatch::FIELD, ['document_type_id' => $this->invoice->id, 'key' => 'note', 'value' => 'hromadně']);

        $this->assertSame([3, array_map(fn (Document $document) => $document->id, $documents)], [WebhookEvent::query()->where('type', 'document.updated')->count(), WebhookEvent::query()->orderBy('id')->get()->map(fn (WebhookEvent $event) => $event->payload['data']['document_id'] ?? null)->all()]);

        $set = $this->change($documents, DocumentBatch::COUNTERPARTY_SET, ['counterparty_id' => $partner]);
        $restored = $this->change($documents, DocumentBatch::COUNTERPARTY_RESTORE, []);

        $this->assertSame([3, 3], [$set->counts['changed'] ?? null, $restored->counts['changed'] ?? null], 'Both partner actions changed every document.');
        $this->assertSame(3, WebhookEvent::query()->count(), 'A change of the business partners sends no webhook, as in the detail.');
    }

    public function test_the_external_api_tells_nothing_of_a_bulk_change(): void
    {
        $documents = $this->drafts(2);
        $this->change($documents, DocumentBatch::DEPARTMENT, ['department_id' => $this->sales->id]);
        $this->app['auth']->forgetGuards();

        $one = $this->withHeader('Authorization', 'Bearer '.self::TOKEN)->getJson('/api/ext/v1/documents/'.$documents[0]->id)->assertOk()->assertJsonPath('data.id', $documents[0]->id);
        $list = $this->withHeader('Authorization', 'Bearer '.self::TOKEN)->getJson('/api/ext/v1/documents')->assertOk();

        foreach ([$one, $list] as $answer) {
            $this->assertStringNotContainsString('batch', (string) $answer->getContent());
        }
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/ext/')) {
                $this->assertStringNotContainsString('batch', $route->uri(), 'The external API has no bulk changes (Mimo rozsah).');
            }
        }
    }
}
