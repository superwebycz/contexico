<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Enums\DocumentStatus;
use App\Models\AuditEvent;
use App\Models\CounterpartyIdentifier;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\DocumentReference;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkflowLevel;
use App\Settings\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsLinks;
use Tests\TestCase;

/**
 * Milestone 18, part B: links between documents through the API — added and removed by people, kept for review,
 * in every state, audited on both sides, and never showing a document the user may not open (detail, list,
 * counts, filters, history, activity).
 */
class RelatedDocumentsApiTest extends TestCase
{
    use BuildsFileTexts, BuildsLinks, RefreshDatabase;

    private User $admin;

    private User $author;

    private User $colleague;

    private User $referent;

    private DocumentType $invoice;

    private DocumentType $contract;

    private DocumentType $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['name' => 'Správce']);
        $this->invoice = $this->linkType('Faktura', 'fa');
        $this->contract = $this->linkType('Smlouva', 'sml');
        $this->order = $this->linkType('Objednávka', 'obj');
        $all = Role::query()->create(['name' => 'Vše', 'name_key' => 'vse', 'all_types' => true]);
        $invoices = Role::query()->create(['name' => 'Jen faktury', 'name_key' => 'jen faktury']);
        $invoices->documentTypes()->sync([$this->invoice->id]);
        $this->author = User::factory()->create(['name' => 'Jana Autorka', 'role_id' => $all->id]);
        $this->colleague = User::factory()->create(['name' => 'Kolega', 'role_id' => $all->id]);
        $this->referent = User::factory()->create(['name' => 'Referent', 'role_id' => $invoices->id]);
    }

    public function test_a_person_links_two_documents_both_sides_see_it_and_both_histories_record_it(): void
    {
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura FV-1');
        $contract = $this->linkDocument($this->colleague, $this->contract, 'Smlouva S-1');
        Sanctum::actingAs($this->author);

        $response = $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $contract->id])->assertCreated();
        $this->assertSame([[$contract->id, 'manual', null, 'Jana Autorka']], array_map(fn (array $link) => [$link['document']['id'], $link['origin'], $link['direction'], $link['created_by']['name']], $response->json('data.links')));
        $this->assertSame(['id' => $this->contract->id, 'name' => 'Smlouva', 'color' => $this->contract->color, 'icon' => $this->contract->icon], $response->json('data.links.0.document.document_type'));
        $this->assertTrue($response->json('data.can_link'));
        $this->assertTrue($response->json('data.links.0.can_unlink'));

        $this->assertSame([$invoice->id], array_column(array_column($this->getJson("/api/documents/{$contract->id}/related")->assertOk()->json('data.links'), 'document'), 'id'), 'One row, seen from both sides.');
        $this->assertSame(1, DocumentLink::query()->count());
        $this->postJson("/api/documents/{$contract->id}/related", ['document_id' => $invoice->id])->assertCreated();
        $this->assertSame(1, DocumentLink::query()->count(), 'Linking again from the other side changes nothing.');

        foreach ([[$invoice, 'Smlouva S-1'], [$contract, 'Faktura FV-1']] as [$document, $other]) {
            $sentences = array_column($this->getJson("/api/documents/{$document->id}/history")->assertOk()->json('data'), 'sentence', 'event');
            $this->assertStringContainsString('„'.$other.'“', $sentences['document.linked'] ?? '', 'History of '.$document->name);
        }
        $this->assertSame(2, AuditEvent::query()->where('event', 'document.linked')->count(), 'One event on each side, not repeated.');
        $this->assertSame(['related_document_id' => $contract->id, 'origin' => 'manual'], AuditEvent::query()->where('event', 'document.linked')->where('subject_id', $invoice->id)->sole()->context);
    }

    public function test_the_other_document_answers_404_when_invisible_or_missing_403_when_seen_but_not_allowed_and_422_for_itself(): void
    {
        $own = $this->linkDocument($this->referent, $this->invoice, 'Moje faktura');
        $hidden = $this->linkDocument($this->author, $this->contract, 'Skrytá smlouva');
        $foreign = $this->linkDocument($this->author, $this->invoice, 'Cizí faktura');
        $other = $this->linkDocument($this->author, $this->invoice, 'Další cizí faktura');

        Sanctum::actingAs($this->referent);
        $invisible = $this->postJson("/api/documents/{$own->id}/related", ['document_id' => $hidden->id])->assertNotFound();
        $missing = $this->postJson("/api/documents/{$own->id}/related", ['document_id' => 999999])->assertNotFound();
        $this->assertSame($missing->json('message'), $invisible->json('message'), 'An invisible document answers like a missing one.');
        $this->postJson("/api/documents/{$own->id}/related", ['document_id' => $own->id])->assertUnprocessable()->assertJsonValidationErrors('document_id');
        $this->postJson("/api/documents/{$own->id}/related", ['document_id' => 'abc'])->assertUnprocessable();
        $this->postJson("/api/documents/{$foreign->id}/related", ['document_id' => $other->id])->assertForbidden();
        $this->assertFalse($this->getJson("/api/documents/{$foreign->id}/related")->assertOk()->json('data.can_link'), 'Only the administrator or the author adds links from a detail.');

        $this->postJson("/api/documents/{$own->id}/related", ['document_id' => $foreign->id])->assertCreated();
        $this->assertTrue($this->getJson("/api/documents/{$foreign->id}/related")->json('data.links.0.can_unlink'), 'The author of either document may remove the link.');
        $this->assertSame(0, DocumentLink::query()->where('document_a_id', $hidden->id)->orWhere('document_b_id', $hidden->id)->count());
    }

    public function test_a_removed_link_is_logical_restored_by_adding_it_again_and_removing_twice_answers_404(): void
    {
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura');
        $order = $this->linkDocument($this->author, $this->order, 'Objednávka');
        Sanctum::actingAs($this->author);
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated();
        $id = DocumentLink::query()->sole()->id;

        Sanctum::actingAs($this->colleague);
        $this->deleteJson("/api/documents/{$invoice->id}/related/{$order->id}")->assertForbidden();
        Sanctum::actingAs($this->author);
        $this->assertSame([], $this->deleteJson("/api/documents/{$order->id}/related/{$invoice->id}")->assertOk()->json('data.links'));
        $this->assertNotNull(DocumentLink::query()->sole()->removed_at, 'The removal is logical.');
        $this->assertSame($this->author->id, DocumentLink::query()->sole()->removed_by);
        $this->deleteJson("/api/documents/{$order->id}/related/{$invoice->id}")->assertNotFound();
        $this->assertSame(2, AuditEvent::query()->where('event', 'document.unlinked')->count());

        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated();
        $this->assertSame([$id, null, 'manual'], [DocumentLink::query()->sole()->id, DocumentLink::query()->sole()->removed_at, DocumentLink::query()->sole()->origin], 'The same row is restored.');
    }

    public function test_links_work_in_every_state_and_change_neither_the_state_nor_updated_at(): void
    {
        $approved = $this->linkDocument($this->author, $this->invoice, 'Schválená faktura', status: DocumentStatus::Approved->value);
        $inApproval = $this->linkDocument($this->author, $this->contract, 'Smlouva ve schvalování', status: DocumentStatus::InApproval->value);
        DB::table('documents')->update(['updated_at' => '2026-01-01 10:00:00']);
        Sanctum::actingAs($this->author);

        $this->postJson("/api/documents/{$approved->id}/related", ['document_id' => $inApproval->id])->assertCreated();
        $this->deleteJson("/api/documents/{$approved->id}/related/{$inApproval->id}")->assertOk();
        $this->postJson("/api/documents/{$approved->id}/related", ['document_id' => $inApproval->id])->assertCreated();

        $this->assertSame([['approved', '2026-01-01 10:00:00'], ['in_approval', '2026-01-01 10:00:00']], Document::query()->orderBy('id')->get()
            ->map(fn (Document $document) => [$document->status, $document->updated_at?->format('Y-m-d H:i:s')])->all());
        $this->assertSame(0, AuditEvent::query()->where('event', 'document.updated')->count());
    }

    public function test_a_hidden_linked_document_never_shows_in_detail_list_counts_filters_history_or_activity(): void
    {
        $this->configureLinking($this->invoice, [$this->contract->id => ['fields' => ['contract_number']]]);
        app(AppSettings::class)->set(Request::create('/'), $this->admin, AppSettings::OUR_COMPANY, [['ico' => '87654321']]);
        $linked = $this->linkDocument($this->author, $this->invoice, 'Faktura se smlouvou');
        $plain = $this->linkDocument($this->author, $this->invoice, 'Faktura bez smlouvy');
        $contract = $this->linkDocument($this->author, $this->contract, 'Tajná smlouva');
        Sanctum::actingAs($this->author);
        $this->postJson("/api/documents/{$linked->id}/related", ['document_id' => $contract->id])->assertCreated();
        $this->assertCount(1, $this->getJson("/api/documents/{$linked->id}/related")->json('data.links'), 'The author sees the contract.');
        $this->indexedFile($contract, 'Dodavatel: Tajný dodavatel, IČO: 61835297');
        foreach ([$linked, $plain, $contract] as $document) {
            app(DocumentLinks::class)->refresh($document);
        }

        Sanctum::actingAs($this->referent);
        $detail = fn (Document $document) => $this->getJson("/api/documents/{$document->id}/related")->assertOk()->json('data');
        $this->assertSame($detail($plain), $detail($linked), 'The detail of a linked invoice reads like one without a link.');
        $this->assertSame([[], false], [$detail($linked)['counterparty'], $detail($linked)['our_company_missing']], 'The counterparty comes from the invoice itself; the hidden contract gives nothing (milestone 19).');

        $list = fn (string $query) => $this->getJson('/api/documents?with=related&'.$query)->assertOk()->collect('data')->mapWithKeys(fn (array $row) => [$row['id'] => $row['related']])->all();
        $this->assertEquals([$plain->id => [], $linked->id => []], $list('sort=id'));
        $this->assertSame([], $list('linked=with'));
        $this->assertSame([], $list('linked=review'));
        $this->assertEqualsCanonicalizing([$linked->id, $plain->id], array_keys($list('linked=without')));
        $hidden = $this->getJson("/api/documents?related_to={$contract->id}")->assertNotFound()->json();
        $this->assertSame($this->getJson('/api/documents?related_to=999999')->assertNotFound()->json('message'), $hidden['message'], 'A hidden anchor reads like a missing one.');

        $history = fn (Document $document) => array_column($this->getJson("/api/documents/{$document->id}/history")->assertOk()->json('data'), 'event');
        $this->assertSame($history($plain), $history($linked), 'No link event in the history of the invoice.');
        $this->assertNotContains('document.linked', array_column($this->getJson('/api/activity')->assertOk()->json('data'), 'event'));

        Sanctum::actingAs($this->author);
        $this->assertContains('document.linked', $history($linked));
        $this->assertSame([['kind' => 'company', 'value' => '61835297']], $this->getJson("/api/documents/{$contract->id}/related")->json('data.counterparty'));
        $this->assertEquals([
            $linked->id => [['document_type' => ['id' => $this->contract->id, 'name' => 'Smlouva', 'color' => $this->contract->color, 'icon' => $this->contract->icon], 'count' => 1]],
            $contract->id => [['document_type' => ['id' => $this->invoice->id, 'name' => 'Faktura', 'color' => $this->invoice->color, 'icon' => $this->invoice->icon], 'count' => 1]],
        ], $list('linked=with'), 'Both sides of the link, each with the type of the other.');
        $this->assertSame([$linked->id], array_column($this->getJson("/api/documents?related_to={$contract->id}")->assertOk()->json('data'), 'id'));

        Storage::fake('documents');
        DocumentType::query()->whereKey([$this->invoice->id, $this->contract->id])->update(['counterparties' => true]);
        $this->indexedFile($contract, "Supplier: Harrowgate Joinery Ltd, VAT No: GB318407265\n", 'druha.txt');
        $shared = $this->linkDocument($this->author, $this->invoice, 'Faktura téhož dodavatele');
        $this->indexedFile($shared, "VAT No: GB318407265\n", 'faktura.txt');
        $own = $this->linkDocument($this->referent, $this->invoice, 'Faktura referenta');
        foreach ([$linked, $plain, $contract, $shared, $own] as $document) {
            app(DocumentLinks::class)->refresh($document);
        }
        $secret = (int) CounterpartyIdentifier::query()->where('kind', 'company')->where('value', '61835297')->value('counterparty_id');
        $common = (int) CounterpartyIdentifier::query()->where('kind', 'vat')->where('value', 'GB318407265')->value('counterparty_id');
        $this->assertEqualsCanonicalizing([$secret => 1, $common => 2], array_column($this->getJson('/api/counterparties')->assertOk()->json('data'), 'documents_count', 'id'), 'The author sees the counterparties of the contract (milestone 22).');

        Sanctum::actingAs($this->referent);
        $missing = fn (string $url) => Arr::except((array) $this->getJson($url)->assertNotFound()->json(), ['trace']);
        $this->assertSame([$common => 1], array_column($this->getJson('/api/counterparties')->assertOk()->json('data'), 'documents_count', 'id'), 'The register: only the counterparty of an invoice, counted without the contract.');
        $this->assertSame([1, [['document_type' => ['id' => $this->invoice->id, 'name' => 'Faktura', 'color' => $this->invoice->color, 'icon' => $this->invoice->icon], 'count' => 1]]],
            [$this->getJson("/api/counterparties/$common")->assertOk()->json('data.documents_count'), $this->getJson("/api/counterparties/$common")->json('data.by_type')], 'Its page counts the invoice only.');
        $this->assertSame($missing('/api/counterparties/999999'), $missing("/api/counterparties/$secret"), 'The page of the counterparty only on the contract reads like a missing one.');
        $this->assertSame($this->getJson('/api/counterparties?q=99999999')->assertOk()->json(), $this->getJson('/api/counterparties?q=61835297')->assertOk()->json(), 'Its IČO finds what an IČO nobody holds finds.');
        $this->assertSame($missing('/api/documents?counterparty_id=999999'), $missing("/api/documents?counterparty_id=$secret"), 'The filter of the list too.');
        $this->assertSame([$shared->id], array_column($this->getJson("/api/documents?counterparty_id=$common")->assertOk()->json('data'), 'id'));
        $parties = $this->getJson('/api/documents?with=counterparty&sort=id')->assertOk()->collect('data')->mapWithKeys(fn (array $row) => [$row['id'] => array_column($row['counterparties'], 'id')])->all();
        $this->assertSame([$linked->id => [], $plain->id => [], $shared->id => [$common], $own->id => []], $parties, 'with=counterparty: the linked invoice reads like the plain one.');
        $choose = fn (int $id) => $this->putJson("/api/documents/{$own->id}/counterparty", ['counterparty_ids' => [$id]])->assertUnprocessable()->json();
        $this->assertSame($choose(999999), $choose($secret), 'The manual choice refuses it like a missing one.');
        $this->getJson("/api/documents/{$contract->id}/counterparty")->assertNotFound();
        $this->assertSame([$common], array_column($this->putJson("/api/documents/{$own->id}/counterparty", ['counterparty_ids' => [$common]])->assertOk()->json('data.counterparties'), 'id'), 'The visible one may be chosen.');
    }

    public function test_cited_numbers_without_a_link_count_candidates_only_among_documents_the_user_may_open(): void
    {
        $restricted = Role::query()->create(['name' => 'Jen vlastní', 'name_key' => 'jen vlastni', 'all_types' => true, 'sees_all_documents' => false]);
        $viewer = User::factory()->create(['role_id' => $restricted->id]);
        $invoice = $this->linkDocument($viewer, $this->invoice, 'Faktura s odkazy');
        $hiddenOrder = $this->linkDocument($this->author, $this->order, 'Cizí objednávka');
        $ownOrder = $this->linkDocument($viewer, $this->order, 'Vlastní objednávka');
        $secondOwn = $this->linkDocument($viewer, $this->order, 'Druhá vlastní objednávka');
        $this->ownNumber($hiddenOrder, 'PO-1001');
        $this->ownNumber($ownOrder, 'PO-1002');
        $this->ownNumber($hiddenOrder, 'PO-1003');
        $this->ownNumber($ownOrder, 'PO-1003');
        $this->ownNumber($ownOrder, 'PO-1004');
        $this->ownNumber($secondOwn, 'PO-1004');
        foreach (['PO-1001', 'PO-1002', 'PO-1003', 'PO-1004', 'PO-1999'] as $number) {
            $this->cites($invoice, $this->order, $number);
        }

        Sanctum::actingAs($viewer);
        $states = $this->getJson("/api/documents/{$invoice->id}/related")->assertOk()->collect('data.references')
            ->mapWithKeys(fn (array $reference) => [$reference['number'] => [$reference['state'], array_column($reference['candidates'], 'id')]])->all();
        $this->assertSame([
            'PO-1001' => ['not_found', []],
            'PO-1002' => ['single', [$ownOrder->id]],
            'PO-1003' => ['single', [$ownOrder->id]],
            'PO-1004' => ['ambiguous', [$ownOrder->id, $secondOwn->id]],
            'PO-1999' => ['not_found', []],
        ], $states, 'A hidden candidate reads like none, and it is not counted.');

        Sanctum::actingAs($this->admin);
        $this->assertSame(['single', 'single', 'ambiguous', 'ambiguous', 'not_found'], array_column($this->getJson("/api/documents/{$invoice->id}/related")->json('data.references'), 'state'));

        Sanctum::actingAs($this->referent);
        $referentsInvoice = $this->linkDocument($this->referent, $this->invoice, 'Faktura referenta');
        $this->cites($referentsInvoice, $this->order, 'PO-1001');
        $this->assertSame([], $this->getJson("/api/documents/{$referentsInvoice->id}/related")->json('data.references'), 'A number of a type the role does not allow does not show at all.');
        $this->assertSame([], array_column($this->getJson('/api/documents?linked=unresolved')->json('data'), 'id'));

        Sanctum::actingAs($viewer);
        $this->assertSame([$invoice->id], array_column($this->getJson('/api/documents?linked=unresolved')->json('data'), 'id'));
    }

    public function test_the_filter_unresolved_drops_a_document_once_a_visible_candidate_is_linked_or_its_link_was_removed(): void
    {
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura');
        $order = $this->linkDocument($this->author, $this->order, 'Objednávka');
        $this->cites($invoice, $this->order, 'PO-2001');
        Sanctum::actingAs($this->author);
        $unresolved = fn () => array_column($this->getJson('/api/documents?linked=unresolved')->assertOk()->json('data'), 'id');
        $this->assertSame([$invoice->id], $unresolved());

        $this->ownNumber($order, 'PO-2001');
        app(DocumentLinks::class)->resolve($invoice);
        $this->assertSame([[min($invoice->id, $order->id), max($invoice->id, $order->id)]], $this->activeLinks());
        $this->assertSame([], $unresolved());
        $this->assertSame([], $this->getJson("/api/documents/{$invoice->id}/related")->json('data.references'), 'The linked number does not show twice.');

        $this->deleteJson("/api/documents/{$invoice->id}/related/{$order->id}")->assertOk();
        $this->assertSame([], $unresolved(), 'A removal by a person is a decision, not an open reference.');
        app(DocumentLinks::class)->resolve($invoice);
        $this->assertSame([], $this->activeLinks(), 'A link a person removed never comes back automatically.');
    }

    public function test_removing_a_link_marked_for_review_offers_the_other_candidate(): void
    {
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura');
        $wrong = $this->linkDocument($this->author, $this->order, 'Špatná objednávka');
        $right = $this->linkDocument($this->colleague, $this->order, 'Správná objednávka');
        $this->ownNumber($wrong, 'PO-4201');
        $this->cites($invoice, $this->order, 'PO-4201');
        $links = app(DocumentLinks::class);
        $links->resolve($invoice);
        $this->ownNumber($right, 'PO-4201');
        $links->resolve($invoice);
        Sanctum::actingAs($this->author);
        $this->deleteJson("/api/documents/{$invoice->id}/related/{$wrong->id}")->assertOk();

        $references = $this->getJson("/api/documents/{$invoice->id}/related")->assertOk()->json('data.references');
        $this->assertSame([['single', [$right->id], [true]]], array_map(fn (array $reference) => [$reference['state'], array_column($reference['candidates'], 'id'), array_column($reference['candidates'], 'can_link')], $references));
        $this->assertSame([$invoice->id], array_column($this->getJson('/api/documents?linked=unresolved')->assertOk()->json('data'), 'id'));

        Sanctum::actingAs($this->colleague);
        $this->assertSame([true], array_column($this->getJson("/api/documents/{$invoice->id}/related")->json('data.references.0.candidates'), 'can_link'), 'The author of the candidate may link it.');
        Sanctum::actingAs($this->referent);
        $this->assertSame([], $this->getJson("/api/documents/{$invoice->id}/related")->json('data.references'), 'Orders are not allowed for this role.');
    }

    public function test_a_link_marked_for_review_shows_the_mark_only_to_who_sees_two_candidates_and_can_be_kept(): void
    {
        $restricted = Role::query()->create(['name' => 'Jen vlastní', 'name_key' => 'jen vlastni', 'all_types' => true, 'sees_all_documents' => false]);
        $viewer = User::factory()->create(['role_id' => $restricted->id]);
        $invoice = $this->linkDocument($viewer, $this->invoice, 'Faktura');
        $first = $this->linkDocument($viewer, $this->order, 'První objednávka');
        $this->ownNumber($first, 'PO-3001');
        $this->cites($invoice, $this->order, 'PO-3001');
        $links = app(DocumentLinks::class);
        $links->resolve($invoice);
        $this->assertSame('rule', DocumentLink::query()->sole()->origin);
        $this->assertSame(['related_document_id' => $first->id, 'origin' => 'rule', 'source' => 'text'], AuditEvent::query()->where('event', 'document.linked')->where('subject_id', $invoice->id)->sole()->context);
        $this->assertNull(AuditEvent::query()->where('event', 'document.linked')->where('subject_id', $invoice->id)->sole()->actor_id, 'Automatic links are the system\'s.');

        $second = $this->linkDocument($this->author, $this->order, 'Druhá objednávka');
        $this->ownNumber($second, 'PO-3001');
        $links->resolve($invoice);
        $link = DocumentLink::query()->sole();
        $this->assertNotNull($link->needs_review_at, 'A new candidate marks the automatic link, it does not remove it.');

        Sanctum::actingAs($viewer);
        $this->assertFalse($this->getJson("/api/documents/{$invoice->id}/related")->json('data.links.0.needs_review'), 'The second candidate is hidden from the viewer.');
        Sanctum::actingAs($this->admin);
        $this->assertTrue($this->getJson("/api/documents/{$invoice->id}/related")->json('data.links.0.needs_review'));
        $this->postJson("/api/documents/{$invoice->id}/related/{$first->id}/confirm")->assertOk();
        $this->assertFalse($this->getJson("/api/documents/{$invoice->id}/related")->json('data.links.0.needs_review'));
        $this->postJson("/api/documents/{$invoice->id}/related/{$first->id}/confirm")->assertNotFound();

        $links->resolve($invoice);
        $this->assertNull(DocumentLink::query()->sole()->needs_review_at, 'A kept link is marked again only for a new candidate.');
        $third = $this->linkDocument($this->author, $this->order, 'Třetí objednávka');
        $this->ownNumber($third, 'PO-3001');
        $links->resolve($invoice);
        $this->assertNotNull(DocumentLink::query()->sole()->needs_review_at);
        $this->assertSame(2, AuditEvent::query()->where('event', 'document.link_kept')->count());
    }

    public function test_keeping_a_link_answers_like_a_link_without_a_mark_to_who_sees_one_candidate_only(): void
    {
        $restricted = Role::query()->create(['name' => 'Jen vlastní', 'name_key' => 'jen vlastni', 'all_types' => true, 'sees_all_documents' => false]);
        $viewer = User::factory()->create(['role_id' => $restricted->id]);
        $invoice = $this->linkDocument($viewer, $this->invoice, 'Faktura');
        $order = $this->linkDocument($viewer, $this->order, 'Objednávka');
        $this->ownNumber($order, 'PO-3601');
        $this->cites($invoice, $this->order, 'PO-3601');
        $links = app(DocumentLinks::class);
        $links->resolve($invoice);
        $hidden = $this->linkDocument($this->author, $this->order, 'Skrytá objednávka');
        $this->ownNumber($hidden, 'PO-3601');
        $links->resolve($invoice);
        $this->assertNotNull(DocumentLink::query()->sole()->needs_review_at);

        Sanctum::actingAs($viewer);
        $flagged = $this->postJson("/api/documents/{$invoice->id}/related/{$order->id}/confirm")->assertNotFound()->json('message');
        $this->assertNotNull(DocumentLink::query()->sole()->needs_review_at, 'Nothing changes for a mark the viewer never saw.');
        $this->assertSame(0, AuditEvent::query()->where('event', 'document.link_kept')->count());
        DB::table('document_links')->update(['needs_review_at' => null]);
        $this->assertSame($this->postJson("/api/documents/{$invoice->id}/related/{$order->id}/confirm")->assertNotFound()->json('message'), $flagged, 'Like a link without a mark.');
    }

    public function test_after_keeping_a_link_only_a_new_candidate_the_user_sees_brings_the_mark_back(): void
    {
        $restricted = Role::query()->create(['name' => 'Jen vlastní', 'name_key' => 'jen vlastni', 'all_types' => true, 'sees_all_documents' => false]);
        $viewer = User::factory()->create(['role_id' => $restricted->id]);
        $invoice = $this->linkDocument($viewer, $this->invoice, 'Faktura');
        $first = $this->linkDocument($viewer, $this->order, 'První');
        $second = $this->linkDocument($viewer, $this->order, 'Druhá');
        $this->ownNumber($first, 'PO-3701');
        $this->cites($invoice, $this->order, 'PO-3701');
        $links = app(DocumentLinks::class);
        $links->resolve($invoice);
        $this->ownNumber($second, 'PO-3701');
        $links->resolve($invoice);
        Sanctum::actingAs($viewer);
        $this->assertTrue($this->getJson("/api/documents/{$invoice->id}/related")->json('data.links.0.needs_review'));
        $this->postJson("/api/documents/{$invoice->id}/related/{$first->id}/confirm")->assertOk();
        $this->assertEqualsCanonicalizing([$first->id, $second->id], DocumentLink::query()->sole()->kept_candidates);

        $hidden = $this->linkDocument($this->author, $this->order, 'Skrytá');
        $this->ownNumber($hidden, 'PO-3701');
        $links->resolve($invoice);
        $this->assertNotNull(DocumentLink::query()->sole()->needs_review_at, 'The system marks it for the new candidate…');
        $this->assertFalse($this->getJson("/api/documents/{$invoice->id}/related")->json('data.links.0.needs_review'), '…but the viewer cannot see it, so no mark.');
        Sanctum::actingAs($this->admin);
        $this->assertTrue($this->getJson("/api/documents/{$invoice->id}/related")->json('data.links.0.needs_review'));

        Sanctum::actingAs($viewer);
        $third = $this->linkDocument($viewer, $this->order, 'Třetí');
        $this->ownNumber($third, 'PO-3701');
        $links->resolve($invoice);
        $this->assertTrue($this->getJson("/api/documents/{$invoice->id}/related")->json('data.links.0.needs_review'), 'A new candidate the viewer sees brings the mark back.');
    }

    public function test_the_mark_of_a_link_both_ways_comes_from_the_side_that_raised_it(): void
    {
        $this->configureLinking($this->invoice);
        $first = $this->linkDocument($this->author, $this->invoice, 'Faktura A');
        $second = $this->linkDocument($this->author, $this->invoice, 'Faktura B');
        $this->ownNumber($first, 'FV-3801');
        $this->ownNumber($second, 'FV-3802');
        $this->cites($first, $this->invoice, 'FV-3802');
        $this->cites($second, $this->invoice, 'FV-3801');
        $links = app(DocumentLinks::class);
        $links->resolve($first);
        $links->resolve($second);
        $this->assertSame(DocumentLink::BOTH, DocumentLink::query()->sole()->direction);

        $twin = $this->linkDocument($this->author, $this->invoice, 'Faktura A2');
        $this->ownNumber($twin, 'FV-3801');
        $links->resolve($second);
        $links->resolve($first);
        $this->assertSame($second->id, DocumentLink::query()->sole()->review_document_id, 'B cites FV-3801, now ambiguous; A citing B is still unique and does not clear it.');
        Sanctum::actingAs($this->admin);
        $this->assertTrue($this->getJson("/api/documents/{$first->id}/related")->json('data.links.0.needs_review'));
        $this->assertTrue($this->getJson("/api/documents/{$second->id}/related")->json('data.links.0.needs_review'));
    }

    public function test_a_link_from_a_field_opens_from_the_cited_side_with_the_name_of_the_field(): void
    {
        $citing = $this->linkDocument($this->author, $this->invoice, 'Faktura', ['order_number' => 'PO-3901']);
        $order = $this->linkDocument($this->author, $this->order, 'Objednávka');
        $this->ownNumber($order, 'PO-3901');
        DocumentReference::query()->create(['document_id' => $citing->id, 'kind' => DocumentReference::REFERENCE, 'type_id' => $this->order->id, 'number' => 'PO-3901', 'canonical' => 'PO-3901', 'source' => DocumentReference::FROM_FIELD, 'source_key' => 'order_number']);
        app(DocumentLinks::class)->resolve($citing);
        Sanctum::actingAs($this->author);

        $fromOrder = $this->getJson("/api/documents/{$order->id}/related")->assertOk()->json('data.links.0');
        $this->assertSame(['cited_by', 'field', 'Číslo objednávky', 'PO-3901'], [$fromOrder['direction'], $fromOrder['source'], $fromOrder['source_label'], $fromOrder['number']]);
        $this->assertSame('Číslo objednávky', $this->getJson("/api/documents/{$citing->id}/related")->json('data.links.0.source_label'));
    }

    public function test_an_approver_sees_both_documents_but_may_not_change_their_link_and_input_types_are_strict(): void
    {
        $onlyOwn = Role::query()->create(['name' => 'Jen vlastní', 'name_key' => 'jen vlastni', 'all_types' => true, 'sees_all_documents' => false]);
        $approver = User::factory()->create(['role_id' => $onlyOwn->id]);
        $department = Department::factory()->create();
        $level = WorkflowLevel::create(['department_id' => $department->id, 'level_order' => 1, 'name' => 'Vedoucí']);
        $level->approvers()->attach([$approver->id]);
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura ke schválení');
        $order = $this->linkDocument($this->author, $this->order, 'Objednávka ke schválení');
        Sanctum::actingAs($this->author);
        foreach ([$invoice, $order] as $document) {
            $document->forceFill(['department_id' => $department->id])->save();
            $this->postJson("/api/documents/{$document->id}/submit")->assertOk();
        }
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated();
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => true])->assertUnprocessable();

        Sanctum::actingAs($approver);
        $seen = $this->getJson("/api/documents/{$invoice->id}/related")->assertOk()->json('data');
        $this->assertSame([[$order->id, false]], array_map(fn (array $link) => [$link['document']['id'], $link['can_unlink']], $seen['links']));
        $this->assertFalse($seen['can_link']);
        $this->deleteJson("/api/documents/{$invoice->id}/related/{$order->id}")->assertForbidden();
        $this->postJson("/api/documents/{$order->id}/related", ['document_id' => $invoice->id])->assertForbidden();
        $this->assertCount(1, $this->activeLinks());
    }

    public function test_an_approver_may_count_a_link_in_the_detail_that_the_list_column_does_not(): void
    {
        $invoicesOnly = Role::query()->create(['name' => 'Faktury všech', 'name_key' => 'faktury vsech', 'all_types' => false, 'sees_all_documents' => true]);
        $invoicesOnly->documentTypes()->sync([$this->invoice->id]);
        $approver = User::factory()->create(['role_id' => $invoicesOnly->id]);
        $department = Department::factory()->create();
        $level = WorkflowLevel::create(['department_id' => $department->id, 'level_order' => 1, 'name' => 'Vedoucí']);
        $level->approvers()->attach([$approver->id]);
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura k objednávce ke schválení');
        $order = $this->linkDocument($this->author, $this->order, 'Objednávka ke schválení');
        Sanctum::actingAs($this->author);
        $order->forceFill(['department_id' => $department->id])->save();
        $this->postJson("/api/documents/{$order->id}/submit")->assertOk();
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated();

        Sanctum::actingAs($approver);
        $this->assertSame([$order->id], array_column(array_column($this->getJson("/api/documents/{$invoice->id}/related")->assertOk()->json('data.links'), 'document'), 'id'),
            'The detail counts what the approver may open: the order waits for their approval.');
        $row = $this->getJson('/api/documents?with=related')->assertOk()->collect('data')->firstWhere('id', $invoice->id);
        $this->assertIsArray($row);
        $this->assertSame([], $row['related'], 'Lists count only documents the role lists; the order is not one of them (docs/administrace.md, Propojení dokladů).');
    }

    public function test_adding_a_removed_automatic_link_by_hand_makes_it_a_fresh_manual_link(): void
    {
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura');
        $order = $this->linkDocument($this->author, $this->order, 'Objednávka');
        $this->ownNumber($order, 'PO-4101');
        $this->cites($invoice, $this->order, 'PO-4101');
        app(DocumentLinks::class)->resolve($invoice);
        DB::table('document_links')->update(['created_at' => '2026-01-01 10:00:00']);
        Sanctum::actingAs($this->author);
        $this->deleteJson("/api/documents/{$invoice->id}/related/{$order->id}")->assertOk();

        $link = $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated()->json('data.links.0');
        $this->assertSame(['manual', null, null, null, 'Jana Autorka'], [$link['origin'], $link['direction'], $link['number'], $link['source'], $link['created_by']['name']]);
        $this->assertNotSame('2026-01-01', substr((string) $link['created_at'], 0, 10));
    }

    public function test_an_automatic_link_without_its_number_disappears_but_a_manual_or_kept_one_stays(): void
    {
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura');
        $order = $this->linkDocument($this->author, $this->order, 'Objednávka');
        $manual = $this->linkDocument($this->author, $this->contract, 'Smlouva');
        $this->ownNumber($order, 'PO-4001');
        $this->cites($invoice, $this->order, 'PO-4001');
        $links = app(DocumentLinks::class);
        $links->resolve($invoice);
        Sanctum::actingAs($this->author);
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $manual->id])->assertCreated();
        $this->assertCount(2, $this->activeLinks());

        DB::table('document_references')->where('document_id', $invoice->id)->delete();
        $links->resolve($invoice);
        $this->assertSame([[min($invoice->id, $manual->id), max($invoice->id, $manual->id)]], $this->activeLinks());
        $this->assertSame(['related_document_id' => $order->id, 'origin' => 'rule', 'reason' => 'reference_gone'], AuditEvent::query()->where('event', 'document.unlinked')->where('subject_id', $invoice->id)->sole()->context);
    }

    public function test_the_list_loads_the_related_summary_for_a_whole_page_in_a_fixed_number_of_queries(): void
    {
        $count = function (int $documents): int {
            DB::table('document_links')->delete();
            DB::table('documents')->delete();
            $contract = $this->linkDocument($this->author, $this->contract, 'Smlouva');
            $order = $this->linkDocument($this->author, $this->order, 'Objednávka');
            for ($i = 0; $i < $documents; $i++) {
                $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura '.$i);
                foreach ([$contract, $order] as $other) {
                    [$a, $b] = DocumentLink::pair($invoice->id, $other->id);
                    DocumentLink::query()->create(['document_a_id' => $a, 'document_b_id' => $b, 'origin' => 'manual', 'created_by' => $this->author->id]);
                }
            }
            Sanctum::actingAs($this->referent);
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            $this->getJson('/api/documents?with=related&per_page=100')->assertOk();

            return $queries;
        };

        $count(3);
        $this->assertSame($count(3), $count(30), 'No query per document.');
    }

    public function test_without_the_with_parameter_the_list_has_no_related_key(): void
    {
        $this->linkDocument($this->author, $this->invoice, 'Faktura');
        Sanctum::actingAs($this->author);

        $this->assertArrayNotHasKey('related', $this->getJson('/api/documents')->assertOk()->json('data.0'));
        $this->getJson('/api/documents?with=files')->assertUnprocessable();
        $this->getJson('/api/documents?linked=maybe')->assertUnprocessable();
    }
}
