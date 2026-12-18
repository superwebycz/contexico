<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Models\AuditEvent;
use App\Models\DocumentLink;
use App\Models\DocumentReference;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsLinks;
use Tests\TestCase;

/**
 * Milestone 19, part A5: how a link a person added came about. Propojit at a cited number keeps the number, where it
 * was found and the citing document once the core checked it (a number of another document answers 422, after 404 and
 * 403); a suggestion keeps its quote; the origin stays manual, so no recomputation removes the link; restoring a
 * removed link records the new basis and the audit keeps the previous one (keys only, never the number).
 */
class LinkBasisTest extends TestCase
{
    use BuildsLinks, RefreshDatabase;

    private User $author;

    private User $colleague;

    private User $referent;

    private DocumentType $invoice;

    private DocumentType $order;

    private DocumentType $contract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->invoice = $this->linkType('Faktura', 'fa');
        $this->order = $this->linkType('Objednávka', 'obj');
        $this->contract = $this->linkType('Smlouva', 'sml');
        $all = Role::query()->create(['name' => 'Vše', 'name_key' => 'vse', 'all_types' => true]);
        $invoices = Role::query()->create(['name' => 'Jen faktury', 'name_key' => 'jen faktury']);
        $invoices->documentTypes()->sync([$this->invoice->id]);
        $this->author = User::factory()->create(['name' => 'Jana Autorka', 'role_id' => $all->id]);
        $this->colleague = User::factory()->create(['name' => 'Kolega', 'role_id' => $all->id]);
        $this->referent = User::factory()->create(['name' => 'Referent', 'role_id' => $invoices->id]);
    }

    public function test_linking_at_a_cited_number_keeps_the_number_and_where_it_was_found_and_a_recomputation_keeps_the_link(): void
    {
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura');
        $first = $this->linkDocument($this->author, $this->order, 'První objednávka');
        $second = $this->linkDocument($this->author, $this->order, 'Druhá objednávka');
        $this->ownNumber($first, 'OBJ-2026-7001');
        $this->ownNumber($second, 'OBJ-2026-7001');
        $this->cites($invoice, $this->order, 'OBJ 2026/7001');
        $links = app(DocumentLinks::class);
        $links->resolve($invoice);
        $this->assertSame([], $this->activeLinks(), 'Two orders with the number: a person chooses.');
        Sanctum::actingAs($this->author);
        $this->assertSame('ambiguous', $this->getJson("/api/documents/{$invoice->id}/related")->assertOk()->json('data.references.0.state'));

        $link = $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $second->id, 'reference' => 'OBJ 2026/7001'])->assertCreated()->json('data.links.0');
        $this->assertSame([$second->id, 'manual', null, null], [$link['document']['id'], $link['origin'], $link['number'], $link['source']], 'The origin stays manual, the columns of automatic links stay empty.');
        $this->assertSame(['kind' => 'number', 'number' => 'OBJ 2026/7001', 'source' => 'text', 'source_label' => 'Číslo objednávky'], $link['basis']);
        $row = DocumentLink::query()->sole();
        $this->assertSame(['number', 'OBJ 2026/7001', 'text', 'Číslo objednávky', $invoice->id, null], [$row->basis, $row->basis_number, $row->basis_source, $row->basis_source_key, $row->basis_document_id, $row->basis_quote]);
        $this->assertSame(['related_document_id' => $second->id, 'origin' => 'manual', 'basis' => 'number', 'source' => 'text'], AuditEvent::query()->where('event', 'document.linked')->where('subject_id', $invoice->id)->sole()->context, 'Keys only, never the number.');
        $this->assertSame([], $this->getJson("/api/documents/{$invoice->id}/related")->json('data.references'), 'The number is resolved by the link.');
        $this->assertSame(['kind' => 'number', 'number' => 'OBJ 2026/7001', 'source' => 'text', 'source_label' => 'Číslo objednávky'], $this->getJson("/api/documents/{$second->id}/related")->json('data.links.0.basis'), 'The same basis from the other side.');

        $links->refresh($invoice);
        $links->resolve($invoice);
        DB::table('document_references')->where('document_id', $invoice->id)->delete();
        $links->resolve($invoice);
        $links->refresh($second);
        $this->assertSame([[min($invoice->id, $second->id), max($invoice->id, $second->id)]], $this->activeLinks(), 'A recomputation never removes a manual link, even when the number is gone.');
        $this->assertSame(['manual', 'number', 'OBJ 2026/7001'], [DocumentLink::query()->sole()->origin, DocumentLink::query()->sole()->basis, DocumentLink::query()->sole()->basis_number]);
    }

    public function test_the_number_may_be_cited_by_the_other_document_and_its_field_names_the_place(): void
    {
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura', ['order_number' => 'PO-7101']);
        $order = $this->linkDocument($this->author, $this->order, 'Objednávka');
        $this->ownNumber($order, 'PO-7101');
        DocumentReference::query()->create(['document_id' => $invoice->id, 'kind' => DocumentReference::REFERENCE, 'type_id' => $this->order->id, 'number' => 'PO-7101', 'canonical' => 'PO-7101', 'source' => DocumentReference::FROM_FIELD, 'source_key' => 'order_number']);
        Sanctum::actingAs($this->author);

        $basis = $this->postJson("/api/documents/{$order->id}/related", ['document_id' => $invoice->id, 'reference' => 'po 7101'])->assertCreated()->json('data.links.0.basis');
        $this->assertSame(['kind' => 'number', 'number' => 'PO-7101', 'source' => 'field', 'source_label' => 'Číslo objednávky'], $basis, 'The reverse: the invoice cites the order; the number as the invoice cites it.');
        $this->assertSame($invoice->id, DocumentLink::query()->sole()->basis_document_id);
    }

    public function test_a_number_the_core_cannot_confirm_answers_422_only_after_404_and_403(): void
    {
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura');
        $order = $this->linkDocument($this->author, $this->order, 'Objednávka');
        $other = $this->linkDocument($this->author, $this->order, 'Jiná objednávka');
        $contract = $this->linkDocument($this->author, $this->contract, 'Smlouva');
        $foreign = $this->linkDocument($this->colleague, $this->invoice, 'Cizí faktura');
        $foreignOrder = $this->linkDocument($this->colleague, $this->order, 'Cizí objednávka');
        $this->ownNumber($order, 'OBJ-2026-7201');
        $this->ownNumber($other, 'OBJ-2026-7202');
        $this->ownNumber($other, 'OBJ-2026-7204');
        $this->ownNumber($contract, 'OBJ-2026-7203');
        $this->ownNumber($foreignOrder, 'OBJ-2026-7201');
        foreach (['OBJ-2026-7201', 'OBJ-2026-7202', 'OBJ-2026-7203', 'OBJ-2026-7204'] as $number) {
            $this->cites($invoice, $this->order, $number);
        }
        $this->cites($foreign, $this->order, 'OBJ-2026-7201');
        DocumentReference::query()->where('document_id', $invoice->id)->where('canonical', 'OBJ-2026-7204')->update(['suppressed' => true]);

        Sanctum::actingAs($this->author);
        foreach ([
            'a number the invoice does not cite' => [$order, 'OBJ-2026-7299'],
            'the own number of another order' => [$order, 'OBJ-2026-7202'],
            'a number set aside' => [$other, 'OBJ-2026-7204'],
            'cited as an order, but the contract owns it' => [$contract, 'OBJ-2026-7203'],
            'cited as an order and owned by a contract, not by this order' => [$order, 'OBJ-2026-7203'],
        ] as $why => [$target, $number]) {
            $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $target->id, 'reference' => $number])->assertUnprocessable()->assertJsonValidationErrors('reference');
            $this->assertSame([], $this->activeLinks(), $why);
        }
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id, 'reference' => str_repeat('1', 121)])->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id, 'reference' => ['OBJ-2026-7201']])->assertUnprocessable()->assertJsonValidationErrors('reference');

        Sanctum::actingAs($this->referent);
        $hidden = $this->postJson("/api/documents/{$foreign->id}/related", ['document_id' => $order->id, 'reference' => 'OBJ-2026-7299'])->assertNotFound()->json('message');
        $this->assertSame($this->postJson("/api/documents/{$foreign->id}/related", ['document_id' => 999999, 'reference' => 'OBJ-2026-7299'])->assertNotFound()->json('message'), $hidden, 'An invisible document answers like a missing one, whatever the number.');
        Sanctum::actingAs($this->author);
        $this->postJson("/api/documents/{$foreign->id}/related", ['document_id' => $foreignOrder->id, 'reference' => 'OBJ-2026-7299'])->assertForbidden();
        $this->assertSame(0, AuditEvent::query()->where('event', 'document.linked')->count());

        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id, 'reference' => 'OBJ-2026-7201'])->assertCreated();
        $this->assertSame('OBJ-2026-7201', DocumentLink::query()->sole()->basis_number);
    }

    public function test_a_suggestion_keeps_its_quote_cut_to_200_characters_and_the_detail_shows_it(): void
    {
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura');
        $contract = $this->linkDocument($this->author, $this->contract, 'Rámcová smlouva');
        $quote = 'k rámcové smlouvě ze dne 3. 2. 2026 '.str_repeat('á', 200);

        app(DocumentLinks::class)->link(Request::create('/'), $this->author, $invoice, $contract, ['kind' => DocumentLink::BASIS_HINT, 'quote' => $quote]);
        $row = DocumentLink::query()->sole();
        $this->assertSame(['manual', 'hint', null, mb_substr($quote, 0, 200)], [$row->origin, $row->basis, $row->basis_number, $row->basis_quote]);
        $this->assertSame(200, mb_strlen((string) $row->basis_quote));
        $this->assertSame(['related_document_id' => $contract->id, 'origin' => 'manual', 'basis' => 'hint'], AuditEvent::query()->where('event', 'document.linked')->where('subject_id', $invoice->id)->sole()->context, 'Never the quote.');

        Sanctum::actingAs($this->author);
        $this->assertSame(['kind' => 'hint', 'quote' => mb_substr($quote, 0, 200)], $this->getJson("/api/documents/{$contract->id}/related")->assertOk()->json('data.links.0.basis'));
    }

    public function test_restoring_a_removed_link_records_the_new_basis_and_the_audit_keeps_the_previous_one(): void
    {
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura');
        $order = $this->linkDocument($this->author, $this->order, 'Objednávka');
        $this->ownNumber($order, 'OBJ-2026-7301');
        $this->cites($invoice, $this->order, 'OBJ-2026-7301');
        Sanctum::actingAs($this->author);

        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated();
        $this->assertNull($this->getJson("/api/documents/{$invoice->id}/related")->json('data.links.0.basis'), 'Through the dialog: no basis.');
        $id = DocumentLink::query()->sole()->id;
        $this->deleteJson("/api/documents/{$invoice->id}/related/{$order->id}")->assertOk();
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id, 'reference' => 'OBJ-2026-7301'])->assertCreated();
        $this->assertSame([$id, 'number', 'OBJ-2026-7301'], [DocumentLink::query()->sole()->id, DocumentLink::query()->sole()->basis, DocumentLink::query()->sole()->basis_number], 'The same row with the new basis.');

        $this->deleteJson("/api/documents/{$invoice->id}/related/{$order->id}")->assertOk();
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated();
        $this->assertSame([null, null, null], [DocumentLink::query()->sole()->basis, DocumentLink::query()->sole()->basis_number, DocumentLink::query()->sole()->basis_source]);

        $this->assertSame([
            ['related_document_id' => $order->id, 'origin' => 'manual'],
            ['related_document_id' => $order->id, 'origin' => 'manual', 'basis' => 'number', 'source' => 'text'],
            ['related_document_id' => $order->id, 'origin' => 'manual'],
        ], AuditEvent::query()->where('event', 'document.linked')->where('subject_id', $invoice->id)->orderBy('id')->get()->map(fn (AuditEvent $event) => $event->context)->all(), 'The history of the bases stays in the audit.');
    }
}
