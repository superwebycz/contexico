<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Enums\AuditEventType;
use App\Enums\ModuleStatus;
use App\Extraction\InboxTextProcessor;
use App\Jobs\ExtractInboxItemText;
use App\Jobs\RefreshDocumentLinks;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\DocumentLink;
use App\Models\DocumentReference;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\InboxItemExternalSuggestion;
use App\Models\Module;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsClassification;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsInbox;
use Tests\Concerns\BuildsLinks;
use Tests\Fakes\FakeTextExtractor;
use Tests\TestCase;

/**
 * Milestone 18, part G: a module may suggest the numbers of other documents a new incoming item cites. The core
 * checks every reference itself and drops what fails one by one, tells modules the link targets of each type and how
 * many references the rules find (a count only), and filing the item copies the references of active modules for the
 * target types of the chosen type into the register, where the same matching as for the rules links them.
 */
class ModuleReferencesTest extends TestCase
{
    use BuildsClassification, BuildsDocuments, BuildsFileTexts, BuildsInbox, BuildsLinks, RefreshDatabase;

    private const TEXT = "Faktura – daňový doklad\nČíslo faktury: FV-2026-6001\nDodáváme podle Vaší objednávky OBJ-2026-6001 ze dne 3. 10. 2026.\n"
        ."Rámcová dohoda SML-2026-6001 platí.\nDodavatel IČO: 12345678\nCelkem 12 100,00 Kč\n";

    private User $admin;

    private DocumentType $invoice;

    private DocumentType $order;

    private DocumentType $contract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->linkType('Faktura', 'fa');
        $this->order = $this->linkType('Objednávka', 'obj');
        $this->contract = $this->linkType('Smlouva', 'sml');
        $this->configureLinking($this->invoice, [
            $this->order->id => ['labels' => ['Číslo objednávky']],
            $this->contract->id => ['labels' => ['smlouvy č.']],
        ], ['Číslo faktury']);
        $this->configureLinking($this->order, [$this->contract->id => ['labels' => ['smlouvy č.']]]);
        $this->configureLinking($this->contract);
        $this->fakeExtractor((new FakeTextExtractor)->returns(self::TEXT));
    }

    private function client(string $slug, string $activatedAt = '2026-10-01 10:00:00'): ApiClient
    {
        $module = (new Module)->forceFill(['slug' => $slug, 'name' => 'Modul '.$slug, 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['inbox:suggest', 'inbox:read', 'catalog:read'], 'granted_events' => [], 'activated_at' => $activatedAt]);
        $module->save();
        $client = (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => $slug, 'token_prefix' => 'ctx_'.$slug, 'token_hash' => hash('sha256', 'ctx_'.$slug.'-token-0123456789abcdefghijklmnopqrstuvwxyz'), 'scopes' => ['inbox:suggest', 'inbox:read', 'catalog:read']]);
        $client->save();

        return $client;
    }

    private function as(string $slug): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer ctx_'.$slug.'-token-0123456789abcdefghijklmnopqrstuvwxyz');
    }

    private function arrive(): InboxItem
    {
        $queue = Queue::fake();
        $item = $this->newItem('faktura.pdf');
        foreach ($queue->pushed(ExtractInboxItemText::class) as $job) {
            $job->handle($this->app->make(InboxTextProcessor::class));
        }

        return $item->refresh();
    }

    /**
     * @param  array<mixed>  $references  any shape: the API decides
     * @return array<string, mixed>
     */
    private function suggestion(array $references, ?int $typeId = null): array
    {
        return ['document_type_id' => $typeId ?? $this->invoice->id, 'fields' => [['key' => 'number', 'value' => 'FV-2026-6001', 'evidence' => 'Číslo faktury: FV-2026-6001']], 'references' => $references];
    }

    public function test_the_core_checks_every_reference_itself_and_drops_the_failing_ones_one_by_one(): void
    {
        $this->client('ai');
        $item = $this->arrive();

        $this->as('ai')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", $this->suggestion([
            ['type_code' => 'obj', 'number' => 'OBJ-2026-6001', 'evidence' => "podle Vaší\n objednávky   OBJ-2026-6001"],
            ['type_code' => 'sml', 'number' => 'sml 2026 6001', 'evidence' => 'Rámcová dohoda SML-2026-6001'],
            ['type_code' => 'sml', 'number' => 'SML-2026-6999', 'evidence' => 'Rámcová dohoda SML-2026-6001'],
            ['type_code' => 'obj', 'number' => 'OBJ-2026-60', 'evidence' => 'objednávky OBJ-2026-6001'],
            ['type_code' => 'obj', 'number' => 'OBJ-2026-7001', 'evidence' => 'objednávky OBJ-2026-7001'],
            ['type_code' => 'fa', 'number' => 'FV-2026-6001', 'evidence' => 'Číslo faktury: FV-2026-6001'],
            ['type_code' => 'obj', 'number' => '12345678', 'evidence' => 'IČO: 12345678'],
            ['type_code' => 'obj', 'number' => 'OBJ-2026-06001', 'evidence' => 'objednávky OBJ-2026-6001'],
            ['type_code' => 'obj', 'number' => 'OBJ-2026-600', 'evidence' => 'objednávky OBJ-2026-600'],
            ['type_code' => 'sml', 'number' => '2026-6001', 'evidence' => '2026-6001'],
        ]))->assertOk()->assertJsonPath('data.fields', ['number' => 'FV-2026-6001']);

        $stored = InboxItemExternalSuggestion::query()->sole();
        $this->assertSame([
            ['type_id' => $this->order->id, 'number' => 'OBJ-2026-6001', 'canonical' => 'OBJ-2026-6001', 'evidence' => 'podle Vaší objednávky OBJ-2026-6001'],
            ['type_id' => $this->contract->id, 'number' => 'SML-2026-6001', 'canonical' => 'SML-2026-6001', 'evidence' => 'Rámcová dohoda SML-2026-6001'],
        ], $stored->references, 'Kept: evidence in the text after collapsing whitespace, the number whole in it with the same canonical form, a target type of the suggested type; the number as the text writes it.');
        $this->assertSame(['number' => ['value' => 'FV-2026-6001', 'evidence' => 'Číslo faktury: FV-2026-6001', 'confidence' => null]], $stored->fields, 'The other parts of the suggestion stay.');
        $context = AuditEvent::query()->where('event', AuditEventType::InboxModuleSuggestionSet->value)->sole()->context;
        $this->assertSame([2, 8], [$context['references'] ?? null, $context['references_dropped'] ?? null], 'Counts only, no numbers; an evidence cutting a longer number finds no whole number in the text.');

        $this->as('ai')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", $this->suggestion([['type_code' => 'obj', 'number' => 'OBJ-2026-6001', 'evidence' => 'objednávky OBJ-2026-6001']], $this->contract->id))->assertOk();
        $this->assertNull(InboxItemExternalSuggestion::query()->sole()->references, 'A contract has no link targets: nothing kept.');
        $this->as('ai')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", ['references' => [['type_code' => 'obj', 'number' => 'OBJ-2026-6001', 'evidence' => 'objednávky OBJ-2026-6001']]])->assertOk();
        $this->assertNull(InboxItemExternalSuggestion::query()->sole()->references, 'Without a suggested type there are no targets.');
    }

    public function test_a_number_is_read_within_its_line_as_the_rules_read_it(): void
    {
        $this->fakeExtractor((new FakeTextExtractor)->returns("Faktura\nČíslo faktury: FV-2026-6001\nObjednávka PO\n4183 dodána.\nObjednávka PO 4184 dodána.\n"));
        $this->client('ai');
        $item = $this->arrive();

        $this->as('ai')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", $this->suggestion([
            ['type_code' => 'obj', 'number' => 'PO 4183', 'evidence' => 'Objednávka PO 4183'],
            ['type_code' => 'obj', 'number' => 'PO 4184', 'evidence' => 'Objednávka PO 4184'],
        ]))->assertOk();

        $this->assertSame(['PO 4184'], array_column(InboxItemExternalSuggestion::query()->sole()->references ?? [], 'number'), 'A line break between the prefix and the digits ends the number, as for the rules.');
    }

    public function test_only_a_wrong_shape_of_references_is_refused(): void
    {
        $this->client('ai');
        $item = $this->arrive();
        $valid = ['type_code' => 'obj', 'number' => 'OBJ-2026-6001', 'evidence' => 'objednávky OBJ-2026-6001'];

        foreach ([
            'not a list' => ['first' => $valid],
            'no evidence' => [['type_code' => 'obj', 'number' => 'OBJ-2026-6001']],
            'an unknown key' => [[...$valid, 'document_id' => 1]],
            'too many' => array_fill(0, 11, $valid),
            'a long number' => [[...$valid, 'number' => str_repeat('A1', 31)]],
        ] as $case => $references) {
            $this->as('ai')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", $this->suggestion($references))->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
            $this->assertSame(0, InboxItemExternalSuggestion::query()->count(), $case);
        }
    }

    public function test_modules_learn_the_link_targets_of_types_and_how_many_references_the_rules_find(): void
    {
        $this->client('ai');
        $this->classificationRule('Faktury', [['filename', 'contains_any', 'faktura']], ['document_type_id' => $this->invoice->id]);
        $item = $this->arrive();

        $types = $this->as('ai')->getJson('/api/ext/v1/catalog/document-types')->assertOk()->collect('data')->keyBy('code');
        $this->assertSame(['obj', 'sml'], $types['fa']['linking']);
        $this->assertSame(['sml'], $types['obj']['linking']);
        $this->assertSame([], $types['sml']['linking']);

        $this->assertSame(0, $this->as('ai')->getJson("/api/ext/v1/inbox/{$item->id}")->assertOk()->json('data.rule_suggestion.references'), 'No label of the type matches this text.');
        $this->configureLinking($this->invoice, [$this->order->id => ['labels' => ['Vaší objednávky']], $this->contract->id => ['labels' => ['Rámcová dohoda']]], ['Číslo faktury']);
        $this->assertSame(2, $this->as('ai')->getJson("/api/ext/v1/inbox/{$item->id}")->assertOk()->json('data.rule_suggestion.references'));
        $this->assertStringNotContainsString('OBJ-2026-6001', (string) $this->as('ai')->getJson("/api/ext/v1/inbox/{$item->id}")->getContent(), 'Never a number.');
    }

    public function test_filing_copies_the_references_for_the_targets_of_the_chosen_type_and_the_matching_links_them_as_the_module(): void
    {
        $links = $this->app->make(DocumentLinks::class);
        $order = $this->linkDocument($this->admin, $this->order, 'Objednávka', ['number' => 'OBJ-2026-6001']);
        $contract = $this->linkDocument($this->admin, $this->contract, 'Smlouva', ['number' => 'SML-2026-6001']);
        $links->refresh($order);
        $links->refresh($contract);
        $client = $this->client('ai');
        $this->client('later', '2026-10-02 10:00:00');
        $item = $this->arrive();
        $references = [
            ['type_code' => 'obj', 'number' => 'OBJ-2026-6001', 'evidence' => 'objednávky OBJ-2026-6001'],
            ['type_code' => 'sml', 'number' => 'SML-2026-6001', 'evidence' => 'Rámcová dohoda SML-2026-6001'],
        ];
        $this->as('ai')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", $this->suggestion($references))->assertOk();
        $this->as('later')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", $this->suggestion($references))->assertOk();

        $queue = Queue::fake();
        Sanctum::actingAs($this->admin);
        $documentId = (int) $this->postJson("/api/inbox/{$item->id}/convert", $this->documentPayload($this->invoice, Department::factory()->create(), ['name' => 'Faktura FV-2026-6001', 'metadata' => ['number' => 'FV-2026-6001']]))->assertCreated()->json('data.document_id');

        $this->assertSame([[$this->order->id, 'OBJ-2026-6001', $client->id], [$this->contract->id, 'SML-2026-6001', $client->id]],
            DocumentReference::query()->where('document_id', $documentId)->where('source', DocumentReference::FROM_MODULE)->orderBy('id')->get()->map(fn (DocumentReference $row) => [$row->type_id, $row->canonical, $row->client_id])->all(),
            'The same number from the second module is not copied twice; the first module by activation gives it.');
        $this->assertSame(0, InboxItemExternalSuggestion::query()->count());
        $context = AuditEvent::query()->where('event', AuditEventType::InboxItemConverted->value)->sole()->context;
        $this->assertSame([2, 2], [$context['module_references'] ?? null, $context['module_references_dropped'] ?? null]);

        $queue->pushed(RefreshDocumentLinks::class)->filter(fn (RefreshDocumentLinks $job) => $job->documentId === $documentId)->first()?->handle($links);
        $made = DocumentLink::query()->orderBy('id')->get();
        $this->assertCount(2, $made);
        $this->assertSame([['module', $client->id], ['module', $client->id]], $made->map(fn (DocumentLink $link) => [$link->origin, $link->client_id])->all());
        $history = $this->getJson("/api/documents/{$documentId}/history")->assertOk()->collect('data')->where('event', 'document.linked')->values();
        $this->assertCount(2, $history);
        $this->assertSame([['Modul ai', null], ['Modul ai', null]], $history->map(fn (array $row) => [$row['client']['module'] ?? null, $row['actor']])->all(), 'The history names the module as the actor, not a person.');
    }

    public function test_filing_as_another_type_keeps_only_its_targets_and_an_own_number_from_a_module_never_links(): void
    {
        $links = $this->app->make(DocumentLinks::class);
        $contract = $this->linkDocument($this->admin, $this->contract, 'Smlouva', ['number' => 'SML-2026-6001']);
        $selfLike = $this->linkDocument($this->admin, $this->order, 'Objednávka se stejným číslem', ['number' => 'FV-2026-6001']);
        $links->refresh($contract);
        $links->refresh($selfLike);
        $this->client('ai');
        $item = $this->arrive();
        $this->as('ai')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", $this->suggestion([
            ['type_code' => 'obj', 'number' => 'OBJ-2026-6001', 'evidence' => 'objednávky OBJ-2026-6001'],
            ['type_code' => 'sml', 'number' => 'SML-2026-6001', 'evidence' => 'Rámcová dohoda SML-2026-6001'],
        ]))->assertOk();

        $queue = Queue::fake();
        Sanctum::actingAs($this->admin);
        $documentId = (int) $this->postJson("/api/inbox/{$item->id}/convert", $this->documentPayload($this->order, Department::factory()->create(), ['name' => 'Objednávka z Příchozích', 'metadata' => ['number' => 'OBJ-2026-6002']]))->assertCreated()->json('data.document_id');
        $this->assertSame([$this->contract->id], DocumentReference::query()->where('document_id', $documentId)->where('source', DocumentReference::FROM_MODULE)->pluck('type_id')->all(), 'An order links only contracts.');
        $context = AuditEvent::query()->where('event', AuditEventType::InboxItemConverted->value)->sole()->context;
        $this->assertSame([1, 1], [$context['module_references'] ?? null, $context['module_references_dropped'] ?? null]);
        $queue->pushed(RefreshDocumentLinks::class)->filter(fn (RefreshDocumentLinks $job) => $job->documentId === $documentId)->first()?->handle($links);
        $this->assertSame([[$contract->id, $documentId]], $this->activeLinks());

        $invoice = $this->linkDocument($this->admin, $this->invoice, 'Faktura', ['number' => 'FV-2026-6001']);
        $links->refresh($invoice);
        DocumentReference::query()->create(['document_id' => $invoice->id, 'kind' => DocumentReference::REFERENCE, 'type_id' => $this->order->id, 'number' => 'FV-2026-6001', 'canonical' => 'FV-2026-6001', 'source' => DocumentReference::FROM_MODULE]);
        $links->refresh($invoice);
        $this->assertSame([[$contract->id, $documentId]], $this->activeLinks(), 'The module gave the document its own number as a reference: never a link, as for the rules.');
        $this->assertSame([true], DocumentReference::query()->where('document_id', $invoice->id)->where('source', DocumentReference::FROM_MODULE)->pluck('suppressed')->all(), 'Set aside, not deleted.');
        $this->getJson("/api/documents/{$invoice->id}/related")->assertOk()->assertJsonPath('data.references', []);
        $this->assertNotContains($invoice->id, $this->getJson('/api/documents?linked=unresolved')->assertOk()->collect('data')->pluck('id')->all(), 'Nor a reference anywhere: the detail and the filters read the same register.');

        $invoice->forceFill(['metadata' => ['number' => 'FV-2026-6009']])->save();
        $links->refresh($invoice);
        $this->assertSame([false], DocumentReference::query()->where('document_id', $invoice->id)->where('source', DocumentReference::FROM_MODULE)->pluck('suppressed')->all(), 'Once the own number changed, the number of the module counts again.');
        $this->assertContains([$selfLike->id, $invoice->id], $this->activeLinks());

        $this->configureLinking($this->invoice, [$this->contract->id => ['labels' => ['smlouvy č.']]], ['Číslo faktury']);
        $links->forgetSettings();
        $links->refresh($invoice);
        $this->assertSame([true], DocumentReference::query()->where('document_id', $invoice->id)->where('source', DocumentReference::FROM_MODULE)->pluck('suppressed')->all(), 'Orders are no longer a link target of invoices.');
        $this->assertNotContains([$selfLike->id, $invoice->id], $this->activeLinks());
    }

    public function test_the_inbox_preview_shows_the_references_of_modules_and_a_number_they_cite_is_never_an_own_number_from_the_name(): void
    {
        $links = $this->app->make(DocumentLinks::class);
        $order = $this->linkDocument($this->admin, $this->order, 'Objednávka', ['number' => 'OBJ-2026-6001']);
        $links->refresh($order);
        $this->client('ai');
        $item = $this->arrive();
        $this->as('ai')->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", $this->suggestion([['type_code' => 'obj', 'number' => 'OBJ-2026-6001', 'evidence' => 'objednávky OBJ-2026-6001']]))->assertOk();

        Sanctum::actingAs($this->admin);
        $related = $this->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->invoice->id}")->assertOk()->json('data.related');
        $this->assertSame([['OBJ-2026-6001', 'module', 'link', [$order->id]]], array_map(fn (array $row) => [$row['number'], $row['source'], $row['state'], array_column($row['candidates'], 'id')], $related),
            'The rules find nothing here (no label of the type), the module found the order.');
        $this->assertSame([], $this->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->contract->id}")->assertOk()->json('data.related'), 'A contract links to nothing: the reference of the module is not shown.');

        $this->configureLinking($this->invoice, [$this->order->id => ['labels' => ['Číslo objednávky']]], ['Číslo faktury'], fromName: true);
        $named = $this->linkDocument($this->admin, $this->invoice, 'Faktura k OBJ-2026-6001');
        DocumentReference::query()->create(['document_id' => $named->id, 'kind' => DocumentReference::REFERENCE, 'type_id' => $this->order->id, 'number' => 'OBJ-2026-6001', 'canonical' => 'OBJ-2026-6001', 'source' => DocumentReference::FROM_MODULE]);
        $links->refresh($named);
        $this->assertSame([], DocumentReference::query()->where('document_id', $named->id)->where('kind', DocumentReference::OWN)->pluck('canonical')->all(), 'The number in the name is the one the module cites, not the own number.');
        $this->assertContains([$order->id, $named->id], $this->activeLinks());
    }
}
