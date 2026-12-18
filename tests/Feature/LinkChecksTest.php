<?php

namespace Tests\Feature;

use App\Audit\AuditFeed;
use App\Documents\DocumentLinks;
use App\Documents\LinkingSettings;
use App\Jobs\RecomputeLinkChecks;
use App\Jobs\RefreshDocumentLinks;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\DocumentFileText;
use App\Models\DocumentLink;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsLinks;
use Tests\TestCase;

/**
 * Milestone 19, part A4: the fixed checks of a link — the counterparty (only with Naše firma filled in) and the
 * currency — stored with the link and recomputed with either document and after Naše firma changed (one queued run,
 * one audit event, no text read); k ověření (jiná protistrana) only on automatic links, kept by its own Ponechat apart
 * from the ambiguity of the number; the list filter review; nothing of a document the user does not see.
 */
class LinkChecksTest extends TestCase
{
    use BuildsFileTexts, BuildsLinks, RefreshDatabase;

    private const OURS = '87654321';

    private User $admin;

    private User $author;

    private User $colleague;

    private User $referent;

    private DocumentType $invoice;

    private DocumentType $order;

    private DocumentLinks $links;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $all = Role::query()->create(['name' => 'Vše', 'name_key' => 'vse', 'all_types' => true]);
        $this->author = User::factory()->create(['name' => 'Jana Autorka', 'role_id' => $all->id]);
        $this->colleague = User::factory()->create(['name' => 'Kolega', 'role_id' => $all->id]);
        $this->invoice = DocumentType::factory()->create(['name' => 'Faktura', 'code' => 'fa']);
        $this->invoice->defineFields([
            ['key' => 'number', 'name' => 'Číslo', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'order_number', 'name' => 'Číslo objednávky', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'amount_total', 'name' => 'Celkem', 'data_type' => 'amount', 'required' => false, 'options' => null],
        ]);
        $this->order = DocumentType::factory()->create(['name' => 'Objednávka', 'code' => 'obj']);
        $this->order->defineFields([
            ['key' => 'number', 'name' => 'Číslo', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'amount_total', 'name' => 'Celkem', 'data_type' => 'amount', 'required' => false, 'options' => null],
        ]);
        $this->configureLinking($this->invoice, [$this->order->id => ['fields' => ['order_number']]]);
        $this->configureLinking($this->order);
        $invoices = Role::query()->create(['name' => 'Jen faktury', 'name_key' => 'jen faktury']);
        $invoices->documentTypes()->sync([$this->invoice->id]);
        $this->referent = User::factory()->create(['name' => 'Referent', 'role_id' => $invoices->id]);
        $this->links = $this->app->make(DocumentLinks::class);
    }

    private function ours(string ...$icos): void
    {
        app(AppSettings::class)->set(Request::create('/'), $this->admin, AppSettings::OUR_COMPANY, array_values(array_map(fn (string $ico) => ['ico' => $ico, 'dic' => null], $icos)));
    }

    /**
     * An invoice citing the order number in a field, with the supplier's identifier (a label and its value) and our IČO
     * in its text.
     */
    private function invoiceWith(string $orderNumber, string $supplier, ?string $currency): Document
    {
        $invoice = $this->linkDocument($this->author, $this->invoice, 'Faktura k '.$orderNumber, ['order_number' => $orderNumber, 'amount_total' => $currency === null ? null : ['value' => 1210, 'currency' => $currency]]);
        $this->indexedFile($invoice, "Faktura\nDodavatel: Dodavatel s.r.o., ".$supplier."\nOdběratel: Naše a.s., IČO: ".self::OURS."\n");

        return $invoice;
    }

    private function orderWith(string $number, string $supplier, ?string $currency): Document
    {
        $order = $this->linkDocument($this->author, $this->order, 'Objednávka '.$number, ['number' => $number, 'amount_total' => $currency === null ? null : ['value' => 1000, 'currency' => $currency]]);
        $this->indexedFile($order, "Objednávka\nOdběratel: Naše a.s., IČO: ".self::OURS."\nDodavatel: Dodavatel s.r.o., ".$supplier."\n");

        return $order;
    }

    /**
     * @return array<string, mixed>
     */
    private function linkSeenFrom(Document $document): array
    {
        $links = $this->getJson("/api/documents/{$document->id}/related")->assertOk()->json('data.links');
        $this->assertCount(1, $links);

        return $links[0];
    }

    /**
     * @return list<int>
     */
    private function inReview(): array
    {
        $ids = array_column($this->getJson('/api/documents?linked=review&sort=id')->assertOk()->json('data'), 'id');
        sort($ids);

        return $ids;
    }

    private function linkOf(Document $document, Document $other): DocumentLink
    {
        return DocumentLink::query()->where('document_a_id', min($document->id, $other->id))->where('document_b_id', max($document->id, $other->id))->sole();
    }

    public function test_the_counterparty_and_the_currency_are_the_same_different_or_unknown(): void
    {
        $this->ours(self::OURS);
        $same = [$this->invoiceWith('OBJ-2026-8001', 'IČO: 11223344', 'CZK'), $this->orderWith('OBJ-2026-8001', 'IČO: 11223344', 'CZK')];
        $conflict = [$this->invoiceWith('OBJ-2026-8002', 'IČO: 22334455', 'EUR'), $this->orderWith('OBJ-2026-8002', 'IČO: 33445566', 'CZK')];
        $none = [$this->invoiceWith('OBJ-2026-8003', 'bez IČO', 'CZK'), $this->orderWith('OBJ-2026-8003', 'IČO: 11223344', null)];
        $notComparable = [$this->invoiceWith('OBJ-2026-8004', 'VAT No: GB294173658', 'CZK'), $this->orderWith('OBJ-2026-8004', 'Company No: 44556677', 'czk')];
        $czechVat = [$this->invoiceWith('OBJ-2026-8005', 'DIČ: CZ55667788', 'CZK'), $this->orderWith('OBJ-2026-8005', 'IČO: 55667788', 'CZK')];
        $this->links->refreshMany();
        $this->assertCount(5, $this->activeLinks());

        Sanctum::actingAs($this->author);
        $seen = fn (Document $document) => [$this->linkSeenFrom($document)['checks'], $this->linkSeenFrom($document)['counterparty_review']];
        $this->assertSame([['counterparty' => 'same', 'currency' => 'same', 'identifiers' => null], false], $seen($same[0]));
        $this->assertSame([['counterparty' => 'different', 'currency' => 'different', 'identifiers' => ['document' => [['kind' => 'company', 'value' => '22334455']], 'other' => [['kind' => 'company', 'value' => '33445566']]]], true], $seen($conflict[0]));
        $this->assertSame([['counterparty' => 'different', 'currency' => 'different', 'identifiers' => ['document' => [['kind' => 'company', 'value' => '33445566']], 'other' => [['kind' => 'company', 'value' => '22334455']]]], true], $seen($conflict[1]), 'Each side sees its own identifiers first.');
        $this->assertSame([['counterparty' => 'unknown', 'currency' => 'unknown', 'identifiers' => null], false], $seen($none[0]), 'Only our IČO on the invoice: no counterparty; no amount on the order.');
        $this->assertSame([['counterparty' => 'unknown', 'currency' => 'same', 'identifiers' => null], false], $seen($notComparable[0]), 'A foreign VAT number and a company number cannot be compared.');
        $this->assertSame([['counterparty' => 'same', 'currency' => 'same', 'identifiers' => null], false], $seen($czechVat[0]), 'CZ and the IČO of the same company.');
        $this->assertSame(0, DocumentLink::query()->whereNotNull('needs_review_at')->count(), 'The conflict never touches the ambiguity of the number.');
        $this->assertSame([$conflict[0]->id, $conflict[1]->id], $this->inReview());
        $this->assertNotContains($conflict[0]->id, array_column($this->getJson('/api/documents?linked=unresolved')->json('data'), 'id'), 'unresolved does not change.');

        $rows = DocumentLink::query()->orderBy('id')->get()->toArray();
        $this->links->refreshMany();
        $this->links->refresh($conflict[1]);
        $this->assertSame($rows, DocumentLink::query()->orderBy('id')->get()->toArray(), 'A recomputation without a change writes nothing (the mark keeps its time).');
    }

    public function test_a_manual_link_with_another_counterparty_only_gets_the_badge(): void
    {
        $this->ours(self::OURS);
        $invoice = $this->invoiceWith('OBJ-2026-8101', 'IČO: 22334455', 'CZK');
        $order = $this->orderWith('OBJ-2026-8199', 'IČO: 33445566', 'EUR');
        $this->links->refreshMany();
        $this->assertSame([], $this->activeLinks());

        Sanctum::actingAs($this->author);
        $link = $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id])->assertCreated()->json('data.links.0');
        $this->assertSame(['manual', 'different', 'different', false], [$link['origin'], $link['checks']['counterparty'], $link['checks']['currency'], $link['counterparty_review']], 'Checked at once.');
        $this->assertNull(DocumentLink::query()->sole()->counterparty_review_at);
        $this->assertSame([], $this->inReview());
        $this->postJson("/api/documents/{$invoice->id}/related/{$order->id}/keep-counterparty")->assertNotFound();

        $this->links->refresh($invoice);
        $this->assertSame(['different', null], [DocumentLink::query()->sole()->counterparty_check, DocumentLink::query()->sole()->counterparty_review_at]);
    }

    public function test_keeping_a_link_despite_another_counterparty_uses_its_own_columns_and_the_link_still_goes_with_its_number(): void
    {
        $this->ours(self::OURS);
        $invoice = $this->invoiceWith('OBJ-2026-8201', 'IČO: 22334455', 'CZK');
        $order = $this->orderWith('OBJ-2026-8201', 'IČO: 33445566', 'CZK');
        $sameInvoice = $this->invoiceWith('OBJ-2026-8202', 'IČO: 11223344', 'CZK');
        $sameOrder = $this->orderWith('OBJ-2026-8202', 'IČO: 11223344', 'CZK');
        $this->links->refreshMany();

        Sanctum::actingAs($this->author);
        $this->postJson("/api/documents/{$sameInvoice->id}/related/{$sameOrder->id}/keep-counterparty")->assertNotFound();
        $link = $this->postJson("/api/documents/{$order->id}/related/{$invoice->id}/keep-counterparty")->assertOk()->json('data.links.0');
        $this->assertSame([false, 'different'], [$link['counterparty_review'], $link['checks']['counterparty']], 'The badge stays, the mark goes.');
        $kept = $this->linkOf($invoice, $order);
        $this->assertSame([$this->author->id, $kept->counterparty_compared, null, null, null, null], [$kept->counterparty_kept_by, $kept->counterparty_kept, $kept->confirmed_at, $kept->confirmed_by, $kept->kept_candidates, $kept->needs_review_at]);
        $this->assertNotNull($kept->counterparty_kept_at);
        $this->assertSame([[$order->id, ['related_document_id' => $invoice->id, 'origin' => 'rule', 'check' => 'counterparty']], [$invoice->id, ['related_document_id' => $order->id, 'origin' => 'rule', 'check' => 'counterparty']]],
            AuditEvent::query()->where('event', 'document.link_conflict_kept')->orderBy('id')->get()->map(fn (AuditEvent $event) => [$event->subject_id, $event->context])->all(), 'Both sides, keys only (never IČO).');
        $this->postJson("/api/documents/{$order->id}/related/{$invoice->id}/keep-counterparty")->assertNotFound();
        $this->assertSame([], $this->inReview());

        $this->links->refresh($invoice);
        $this->links->refresh($order);
        $this->assertNull($this->linkOf($invoice, $order)->counterparty_review_at, 'The same conflict stays kept.');

        $this->indexedFile($order, 'Dodatek: Nový dodavatel, IČO: 66778899', 'dodatek.pdf');
        $this->links->refresh($order);
        $this->assertNotNull($this->linkOf($invoice, $order)->counterparty_review_at, 'Another conflict (other identifiers) marks the link again.');
        $this->assertSame([$invoice->id, $order->id], $this->inReview());
        $this->postJson("/api/documents/{$invoice->id}/related/{$order->id}/keep-counterparty")->assertOk();

        $invoice->forceFill(['metadata' => ['order_number' => 'OBJ-2026-8299']])->save();
        $this->links->refresh($invoice);
        $this->assertSame([[min($sameInvoice->id, $sameOrder->id), max($sameInvoice->id, $sameOrder->id)]], $this->activeLinks(), 'Kept despite the counterparty, the automatic link still goes when its number does.');
    }

    public function test_keeping_answers_404_without_a_conflict_before_403_and_a_hidden_document_like_a_missing_one(): void
    {
        $this->ours(self::OURS);
        $invoice = $this->invoiceWith('OBJ-2026-8211', 'IČO: 22334455', 'CZK');
        $order = $this->orderWith('OBJ-2026-8211', 'IČO: 33445566', 'CZK');
        $sameInvoice = $this->invoiceWith('OBJ-2026-8212', 'IČO: 11223344', 'CZK');
        $sameOrder = $this->orderWith('OBJ-2026-8212', 'IČO: 11223344', 'CZK');
        $manualInvoice = $this->invoiceWith('OBJ-2026-8213', 'IČO: 22334455', 'CZK');
        $manualOrder = $this->orderWith('OBJ-2026-8214', 'IČO: 33445566', 'CZK');
        $this->links->refreshMany();
        Sanctum::actingAs($this->author);
        $this->assertSame('different', $this->postJson("/api/documents/{$manualInvoice->id}/related", ['document_id' => $manualOrder->id])->assertCreated()->json('data.links.0.checks.counterparty'));

        Sanctum::actingAs($this->colleague);
        $this->postJson("/api/documents/{$sameInvoice->id}/related/{$sameOrder->id}/keep-counterparty")->assertNotFound();
        $this->postJson("/api/documents/{$manualInvoice->id}/related/{$manualOrder->id}/keep-counterparty")->assertNotFound();
        $this->postJson("/api/documents/{$invoice->id}/related/{$order->id}/keep-counterparty")->assertForbidden();

        Sanctum::actingAs($this->referent);
        $hidden = $this->postJson("/api/documents/{$invoice->id}/related/{$order->id}/keep-counterparty")->assertNotFound()->json('message');
        $missing = $this->postJson("/api/documents/{$invoice->id}/related/999999/keep-counterparty")->assertNotFound()->json('message');
        $this->assertSame(str_replace('999999', 'ID', (string) $missing), str_replace((string) $order->id, 'ID', (string) $hidden), 'The hidden order answers like a missing one.');
        $this->assertNotNull($this->linkOf($invoice, $order)->counterparty_review_at);
        $this->assertSame(0, AuditEvent::query()->where('event', 'document.link_conflict_kept')->count());
    }

    public function test_a_kept_conflict_is_marked_again_only_for_a_conflicting_pair_nobody_kept(): void
    {
        $this->ours(self::OURS);
        $invoice = $this->invoiceWith('OBJ-2026-8221', 'IČO: 22334455', 'CZK');
        $order = $this->orderWith('OBJ-2026-8221', 'IČO: 33445566, IČO: 44556677', 'CZK');
        $this->links->refreshMany();
        Sanctum::actingAs($this->author);
        $this->postJson("/api/documents/{$invoice->id}/related/{$order->id}/keep-counterparty")->assertOk();
        $state = fn () => [$this->linkOf($invoice, $order)->counterparty_check, $this->linkOf($invoice, $order)->counterparty_review_at !== null];

        $this->indexedFile($invoice, 'VAT: DE123456789', 'dodatek.pdf');
        $this->links->refresh($invoice);
        $this->assertSame([['kind' => 'company', 'value' => '22334455'], ['kind' => 'vat', 'value' => 'DE123456789']], $this->linkSeenFrom($invoice)['checks']['identifiers']['document'], 'The check follows the identifiers.');
        $this->assertSame(['different', false], $state(), 'A foreign VAT number compares with no IČO: no new conflict.');

        $this->ours(self::OURS, '44556677');
        $this->links->recomputeChecks();
        $this->assertSame([['kind' => 'company', 'value' => '33445566']], $this->linkSeenFrom($invoice)['checks']['identifiers']['other']);
        $this->assertSame(['different', false], $state(), 'Naše firma took an identifier away: fewer conflicts, no new one.');
        $this->ours(self::OURS);
        $this->links->recomputeChecks();
        $this->assertSame(['different', false], $state(), 'The pair kept before comes back.');
        $this->assertSame([], $this->inReview());

        $this->indexedFile($order, 'Dodatek: Nový dodavatel, Company ID: 66778899', 'dodatek.pdf');
        $this->links->refresh($order);
        $this->assertSame(['different', true], $state(), 'A conflicting pair nobody kept marks the link again.');
        $this->assertSame([$invoice->id, $order->id], $this->inReview());
    }

    public function test_a_type_that_stops_taking_part_in_linking_loses_the_checks_of_its_links_at_once(): void
    {
        $this->ours(self::OURS);
        $invoice = $this->invoiceWith('OBJ-2026-8231', 'IČO: 22334455', 'CZK');
        $order = $this->orderWith('OBJ-2026-8231', 'IČO: 33445566', 'CZK');
        $this->links->refreshMany();
        Sanctum::actingAs($this->author);
        $this->assertSame([$invoice->id, $order->id], $this->inReview());

        $settings = $this->app->make(LinkingSettings::class);
        $settings->save(Request::create('/'), $this->order, null);
        $this->assertSame([$invoice->id, $order->id], $this->inReview(), 'Still a link target: nothing changes.');
        $settings->save(Request::create('/'), $this->invoice, ['own_fields' => ['number'], 'targets' => []]);

        $link = $this->linkOf($invoice, $order);
        $this->assertSame([null, 'unknown', null, 'same'], [$link->removed_at, $link->counterparty_check, $link->counterparty_review_at, $link->currency_check], 'The link stays until a recomputation; its check follows the identifiers the order lost.');
        $this->assertSame([['counterparty' => 'unknown', 'currency' => 'same', 'identifiers' => null], false], [$this->linkSeenFrom($invoice)['checks'], $this->linkSeenFrom($invoice)['counterparty_review']]);
        $this->assertSame([], $this->inReview());
    }

    public function test_an_emptied_our_company_hides_the_stored_check_and_mark_before_the_queued_run(): void
    {
        $this->ours(self::OURS);
        $invoice = $this->invoiceWith('OBJ-2026-8241', 'IČO: 22334455', 'CZK');
        $order = $this->orderWith('OBJ-2026-8241', 'IČO: 33445566', 'CZK');
        $this->links->refreshMany();
        $this->ours();
        $this->assertSame(['different', true], [$this->linkOf($invoice, $order)->counterparty_check, $this->linkOf($invoice, $order)->counterparty_review_at !== null], 'The queued run has not run yet.');

        Sanctum::actingAs($this->author);
        $this->assertSame([['counterparty' => null, 'currency' => 'same', 'identifiers' => null], false], [$this->linkSeenFrom($order)['checks'], $this->linkSeenFrom($order)['counterparty_review']]);
        $this->assertSame([], $this->inReview());
        $this->postJson("/api/documents/{$invoice->id}/related/{$order->id}/keep-counterparty")->assertNotFound();

        $this->links->recomputeChecks();
        $this->assertSame([null, null], [$this->linkOf($invoice, $order)->counterparty_check, $this->linkOf($invoice, $order)->counterparty_review_at]);
    }

    public function test_a_change_of_the_metadata_of_either_document_rechecks_the_currency_also_outside_linking(): void
    {
        $letter = DocumentType::factory()->create(['name' => 'Dopis', 'code' => 'dopis']);
        $letter->defineFields([['key' => 'amount_total', 'name' => 'Částka', 'data_type' => 'amount', 'required' => false, 'options' => null]]);
        $invoice = $this->invoiceWith('OBJ-2026-8251', 'IČO: 22334455', 'CZK');
        $reply = $this->linkDocument($this->author, $letter, 'Dopis k faktuře', ['amount_total' => ['value' => 1210, 'currency' => 'CZK']]);
        Sanctum::actingAs($this->author);
        $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $reply->id])->assertCreated();
        $this->assertSame('same', $this->linkOf($invoice, $reply)->currency_check);

        $queue = Queue::fake();
        $change = function (Document $document, string $currency) use ($queue): void {
            (new UniqueLock(Cache::driver()))->release(new RefreshDocumentLinks($document->id));
            $document->refresh()->forceFill(['metadata' => [...$document->metadata, 'amount_total' => ['value' => 1210, 'currency' => $currency]]])->save();
            $jobs = $queue->pushed(RefreshDocumentLinks::class)->filter(fn (RefreshDocumentLinks $job) => $job->documentId === $document->id);
            $this->assertCount(1, $jobs, 'A change of the metadata queues the recomputation of the document.');
            $jobs->first()?->handle($this->links);
        };

        $change($reply, 'EUR');
        $this->assertSame('different', $this->linkOf($invoice, $reply)->currency_check, 'A type outside linking: queued because of its link.');
        $change($invoice, 'EUR');
        $this->assertSame('same', $this->linkOf($invoice, $reply)->currency_check, 'A participating document: the check follows its metadata too.');
        $this->assertSame('same', $this->linkSeenFrom($reply)['checks']['currency']);
    }

    public function test_a_run_that_failed_is_tried_again_and_brings_every_link_to_the_current_setting(): void
    {
        $invoice = $this->invoiceWith('OBJ-2026-8261', 'IČO: 22334455', 'CZK');
        $order = $this->orderWith('OBJ-2026-8261', 'IČO: 33445566', 'CZK');
        $sameInvoice = $this->invoiceWith('OBJ-2026-8262', 'IČO: 11223344', 'CZK');
        $sameOrder = $this->orderWith('OBJ-2026-8262', 'IČO: 11223344', 'CZK');
        $this->links->refreshMany();
        $this->ours(self::OURS);
        $interrupted = false;
        DocumentLink::saving(function () use (&$interrupted): void {
            if (! $interrupted) {
                $interrupted = true;
                throw new RuntimeException('Interrupted.');
            }
        });

        $job = new RecomputeLinkChecks;
        $this->assertGreaterThan(1, $job->tries, 'A failed run is tried again.');
        try {
            $job->handle($this->links);
            $this->fail('The run should have stopped.');
        } catch (RuntimeException $e) {
            $this->assertSame('Interrupted.', $e->getMessage());
        }
        $this->assertSame([null, null], [$this->linkOf($invoice, $order)->counterparty_check, $this->linkOf($sameInvoice, $sameOrder)->counterparty_check], 'Nothing of the failed chunk stays.');
        $this->assertSame(0, AuditEvent::query()->where('event', 'settings.link_checks_recomputed')->count(), 'No audit for a run that did not finish.');

        $job->handle($this->links);
        $this->assertSame(['different', 'same'], [$this->linkOf($invoice, $order)->counterparty_check, $this->linkOf($sameInvoice, $sameOrder)->counterparty_check]);
        Sanctum::actingAs($this->author);
        $this->assertSame([$invoice->id, $order->id], $this->inReview());
        $this->assertSame([['key' => 'our_company', 'count' => 2, 'changed' => 2, 'review' => 1, 'counterparties' => 0]], AuditEvent::query()->where('event', 'settings.link_checks_recomputed')->get()->map(fn (AuditEvent $event) => $event->context)->all());
    }

    public function test_removing_an_automatic_link_in_conflict_and_restoring_it_at_its_number_gives_a_manual_link_without_a_mark(): void
    {
        $this->ours(self::OURS);
        $invoice = $this->invoiceWith('OBJ-2026-8271', 'IČO: 22334455', 'CZK');
        $order = $this->orderWith('OBJ-2026-8271', 'IČO: 33445566', 'CZK');
        $this->links->refreshMany();
        Sanctum::actingAs($this->author);
        $this->postJson("/api/documents/{$invoice->id}/related/{$order->id}/keep-counterparty")->assertOk();
        $this->indexedFile($order, 'Dodatek: Nový dodavatel, IČO: 66778899', 'dodatek.pdf');
        $this->links->refresh($order);
        $this->assertSame([$invoice->id, $order->id], $this->inReview(), 'Kept, then marked again by a new conflict.');

        $this->deleteJson("/api/documents/{$invoice->id}/related/{$order->id}")->assertOk();
        $this->assertSame([], $this->inReview(), 'A removed link leaves the filter.');
        $this->assertNull($this->linkOf($invoice, $order)->counterparty_review_at);
        $this->links->refresh($invoice);
        $this->links->refresh($order);
        $this->assertSame([], $this->activeLinks(), 'A link a person removed never comes back automatically.');

        $link = $this->postJson("/api/documents/{$invoice->id}/related", ['document_id' => $order->id, 'reference' => 'OBJ-2026-8271'])->assertCreated()->json('data.links.0');
        $this->assertSame(['manual', null, null, 'number', 'OBJ-2026-8271', 'different', false], [$link['origin'], $link['number'], $link['source'], $link['basis']['kind'], $link['basis']['number'], $link['checks']['counterparty'], $link['counterparty_review']]);
        $row = $this->linkOf($invoice, $order);
        $this->assertSame([null, null, null, null, null, null, null], [$row->number, $row->source, $row->source_document_id, $row->counterparty_review_at, $row->counterparty_kept, $row->counterparty_kept_by, $row->counterparty_kept_at], 'Nothing of the automatic link or of its kept conflict stays.');
        $this->assertSame([], $this->inReview(), 'A manual link only gets the badge.');

        $this->links->refresh($invoice);
        $this->links->refresh($order);
        $this->assertSame(['manual', null], [$this->linkOf($invoice, $order)->origin, $this->linkOf($invoice, $order)->counterparty_review_at], 'A recomputation does not mark it again.');
    }

    /**
     * An automatic link of an invoice to the first of two orders with its number (ambiguous once the second arrives)
     * whose counterparty differs.
     *
     * @return array{0: Document, 1: Document}
     */
    private function ambiguousConflict(string $number): array
    {
        $this->ours(self::OURS);
        $invoice = $this->invoiceWith($number, 'IČO: 22334455', 'CZK');
        $first = $this->orderWith($number, 'IČO: 33445566', 'CZK');
        $this->links->refreshMany();
        $second = $this->orderWith($number, 'IČO: 22334455', 'CZK');
        $this->links->refresh($second);
        $this->assertSame([[min($invoice->id, $first->id), max($invoice->id, $first->id)]], $this->activeLinks());

        return [$invoice, $first];
    }

    public function test_a_link_both_ambiguous_and_in_conflict_shows_both_marks_each_with_its_own_keep(): void
    {
        [$invoice, $first] = $this->ambiguousConflict('OBJ-2026-8301');

        Sanctum::actingAs($this->admin);
        $marks = fn () => [$this->linkSeenFrom($invoice)['needs_review'], $this->linkSeenFrom($invoice)['counterparty_review']];
        $this->assertSame([true, true], $marks());
        $this->postJson("/api/documents/{$invoice->id}/related/{$first->id}/keep-counterparty")->assertOk();
        $this->assertSame([true, false], $marks(), 'Ponechat of the conflict leaves the ambiguity.');
        $this->assertSame([], $this->inReview(), 'The ambiguity (per viewer) is not part of the filter.');
        $this->postJson("/api/documents/{$invoice->id}/related/{$first->id}/confirm")->assertOk();
        $this->assertSame([false, false], $marks());
        $link = $this->linkOf($invoice, $first);
        $this->assertSame([$this->admin->id, $this->admin->id], [$link->confirmed_by, $link->counterparty_kept_by]);
    }

    public function test_keeping_the_ambiguity_leaves_the_conflict_and_the_review_filter(): void
    {
        [$invoice, $first] = $this->ambiguousConflict('OBJ-2026-8302');

        Sanctum::actingAs($this->admin);
        $marks = fn () => [$this->linkSeenFrom($invoice)['needs_review'], $this->linkSeenFrom($invoice)['counterparty_review']];
        $this->assertSame([$invoice->id, $first->id], $this->inReview());
        $this->postJson("/api/documents/{$invoice->id}/related/{$first->id}/confirm")->assertOk();
        $this->assertSame([false, true], $marks(), 'Ponechat of the ambiguity leaves the conflict.');
        $link = $this->linkOf($invoice, $first);
        $this->assertSame([$this->admin->id, null, null], [$link->confirmed_by, $link->counterparty_kept_by, $link->counterparty_kept]);
        $this->assertNotNull($link->confirmed_at);
        $this->assertNotNull($link->counterparty_review_at);
        $this->assertSame([$invoice->id, $first->id], $this->inReview());

        $this->postJson("/api/documents/{$invoice->id}/related/{$first->id}/keep-counterparty")->assertOk();
        $this->assertSame([false, false], $marks());
        $this->assertSame([], $this->inReview());
    }

    public function test_the_review_filter_and_the_marks_never_show_a_document_the_user_does_not_see(): void
    {
        $this->ours(self::OURS);
        $invoice = $this->invoiceWith('OBJ-2026-8401', 'IČO: 22334455', 'CZK');
        $order = $this->orderWith('OBJ-2026-8401', 'IČO: 33445566', 'EUR');
        $plain = $this->invoiceWith('OBJ-2026-8499', 'IČO: 22334455', 'CZK');
        $this->links->refreshMany();

        Sanctum::actingAs($this->author);
        $this->assertSame([$invoice->id, $order->id], $this->inReview());
        Sanctum::actingAs($this->referent);
        $detail = fn (Document $document) => $this->getJson("/api/documents/{$document->id}/related")->assertOk()->json('data');
        $this->assertSame($detail($plain)['links'], $detail($invoice)['links'], 'No badge and no mark of a link to the hidden order.');
        $this->assertSame([], $this->inReview(), 'The other document is not listed for the referent: like no conflict at all.');
        $this->getJson('/api/documents?linked=review&document_type_id='.$this->order->id)->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/documents?linked=sometimes')->assertUnprocessable();
    }

    public function test_a_change_of_our_company_rechecks_every_link_in_one_queued_run_without_reading_texts(): void
    {
        $invoice = $this->invoiceWith('OBJ-2026-8501', 'IČO: 22334455', 'EUR');
        $order = $this->orderWith('OBJ-2026-8501', 'IČO: 33445566', 'CZK');
        $this->links->refreshMany();
        $this->assertSame([null, null, 'different'], [$this->linkOf($invoice, $order)->counterparty_check, $this->linkOf($invoice, $order)->counterparty_review_at, $this->linkOf($invoice, $order)->currency_check],
            'Without Naše firma the counterparty is not checked (our own IČO would match everywhere); the currency is.');
        Sanctum::actingAs($this->author);
        $this->assertNull($this->linkSeenFrom($invoice)['checks']['counterparty']);
        $this->assertSame([], $this->inReview());

        $queue = Queue::fake();
        DocumentFileText::query()->update(['content' => null]);
        $handled = 0;
        $save = function (array $rows) use ($queue, &$handled): void {
            Sanctum::actingAs($this->admin);
            $this->putJson('/api/admin/settings', ['our_company' => $rows])->assertOk();
            $jobs = $queue->pushed(RecomputeLinkChecks::class);
            foreach ($jobs->slice($handled) as $job) {
                (new UniqueLock(Cache::driver()))->release($job);
                $job->handle($this->links);
            }
            $handled = $jobs->count();
            Sanctum::actingAs($this->author);
        };

        $save([['ico' => self::OURS, 'dic' => null]]);
        Queue::assertPushed(RecomputeLinkChecks::class, 1);
        $this->assertSame([['counterparty' => 'different', 'currency' => 'different', 'identifiers' => ['document' => [['kind' => 'company', 'value' => '22334455']], 'other' => [['kind' => 'company', 'value' => '33445566']]]], true],
            [$this->linkSeenFrom($invoice)['checks'], $this->linkSeenFrom($invoice)['counterparty_review']], 'From the stored identifiers: the texts are gone.');
        $this->assertSame([$invoice->id, $order->id], $this->inReview());
        $event = AuditEvent::query()->where('event', 'settings.link_checks_recomputed')->sole();
        $this->assertSame([null, 'settings', ['key' => 'our_company', 'count' => 1, 'changed' => 1, 'review' => 1, 'counterparties' => 0]], [$event->actor_id, $event->subject_type, $event->context], 'One event for the run, counts only.');
        $this->assertTrue(AuditFeed::isAdminOnly($event->event));
        $this->assertSame('all', (new RecomputeLinkChecks)->uniqueId());

        $save([['ico' => self::OURS, 'dic' => null]]);
        Queue::assertPushed(RecomputeLinkChecks::class, 1);

        $save([['ico' => self::OURS, 'dic' => null], ['ico' => '33445566', 'dic' => null]]);
        $this->assertSame(['unknown', false], [$this->linkSeenFrom($invoice)['checks']['counterparty'], $this->linkSeenFrom($invoice)['counterparty_review']], 'The supplier of the order is ours now: no counterparty left on the order.');
        $this->assertSame([], $this->inReview());

        $save([]);
        $this->assertSame([null, 'different', false], [$this->linkSeenFrom($invoice)['checks']['counterparty'], $this->linkSeenFrom($invoice)['checks']['currency'], $this->linkSeenFrom($invoice)['counterparty_review']]);
        $this->assertSame([['key' => 'our_company', 'count' => 1, 'changed' => 1, 'review' => 1, 'counterparties' => 0], ['key' => 'our_company', 'count' => 1, 'changed' => 1, 'review' => 0, 'counterparties' => 0], ['key' => 'our_company', 'count' => 1, 'changed' => 1, 'review' => 0, 'counterparties' => 0]],
            AuditEvent::query()->where('event', 'settings.link_checks_recomputed')->orderBy('id')->get()->map(fn (AuditEvent $event) => $event->context)->all(), 'One event per change of Naše firma, none for saving the same value.');
    }
}
