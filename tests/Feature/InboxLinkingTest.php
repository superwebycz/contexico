<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Extraction\InboxTextProcessor;
use App\Jobs\ExtractInboxItemText;
use App\Jobs\RefreshDocumentLinks;
use App\Models\Department;
use App\Models\DocumentLink;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\Role;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsInbox;
use Tests\Concerns\BuildsLinks;
use Tests\Fakes\FakeTextExtractor;
use Tests\TestCase;

/**
 * Milestone 18: Příchozí tell before filing what the document will be linked with (among documents the filing user
 * finds in lists, a hidden one reads like a missing one), and filing an item — the path of almost every document —
 * links it automatically.
 */
class InboxLinkingTest extends TestCase
{
    use BuildsDocuments, BuildsFileTexts, BuildsInbox, BuildsLinks, RefreshDatabase;

    private const TEXT = "Faktura – daňový doklad\nČíslo faktury: FV-2026-5001\nČíslo objednávky: OBJ-2026-5001\nDle smlouvy č. SML-2026-5001\nVaše objednávka č.: OBJ-2026-5999\n";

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
            $this->order->id => ['labels' => ['Číslo objednávky', 'Vaše objednávka č.']],
            $this->contract->id => ['labels' => ['smlouvy č.']],
        ], ['Číslo faktury']);
        $this->configureLinking($this->order);
        $this->configureLinking($this->contract);
        $this->fakeExtractor((new FakeTextExtractor)->returns(self::TEXT));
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

    public function test_the_item_shows_what_it_will_be_linked_with_among_documents_the_filing_user_finds(): void
    {
        $order = $this->linkDocument($this->admin, $this->order, 'Objednávka', ['number' => 'OBJ-2026-5001']);
        $contract = $this->linkDocument($this->admin, $this->contract, 'Smlouva', ['number' => 'SML-2026-5001']);
        $links = $this->app->make(DocumentLinks::class);
        $links->refresh($order);
        $links->refresh($contract);
        $item = $this->arrive();

        Sanctum::actingAs($this->admin);
        $states = fn () => $this->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->invoice->id}")->assertOk()->collect('data.related')
            ->mapWithKeys(fn (array $row) => [$row['number'] => [$row['state'], array_column($row['candidates'], 'id')]])->all();
        $this->assertSame(['OBJ-2026-5001' => ['link', [$order->id]], 'OBJ-2026-5999' => ['not_found', []], 'SML-2026-5001' => ['link', [$contract->id]]], collect($states())->sortKeys()->all());
        $this->assertSame([], $this->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->order->id}")->assertOk()->json('data.related'), 'Another type cites nothing here.');
        $this->getJson("/api/inbox/{$item->id}/related")->assertUnprocessable();

        $clerkRole = Role::query()->create(['name' => 'Zpracovatel', 'name_key' => 'zpracovatel', 'can_process_inbox' => true]);
        $clerkRole->documentTypes()->sync([$this->invoice->id, $this->order->id]);
        $clerk = User::factory()->create(['role_id' => $clerkRole->id]);
        $item->forceFill(['assigned_to' => $clerk->id])->save();
        $this->onlyOwnDocuments();
        Sanctum::actingAs($clerk);
        $this->assertSame(['OBJ-2026-5001' => ['not_found', []], 'OBJ-2026-5999' => ['not_found', []]], collect($states())->sortKeys()->all(),
            'The clerk does not see the order (not theirs) and the role does not allow contracts at all.');
    }

    /**
     * Milestone 19, part A4: the same badge before filing — the identifiers of the item read from its text by the same
     * reader, against the counterparty of each candidate; nothing while Naše firma is empty.
     */
    public function test_the_item_shows_the_counterparty_check_of_what_it_will_be_linked_with(): void
    {
        $this->fakeExtractor((new FakeTextExtractor)->returns(self::TEXT."Dodavatel: Dodavatel s.r.o., IČO: 22334455\nOdběratel: Naše a.s., IČO: 87654321\n"));
        $order = $this->linkDocument($this->admin, $this->order, 'Objednávka', ['number' => 'OBJ-2026-5001']);
        $contract = $this->linkDocument($this->admin, $this->contract, 'Smlouva', ['number' => 'SML-2026-5001']);
        $this->indexedFile($order, "Odběratel: Naše a.s., IČO: 87654321\nDodavatel: Dodavatel s.r.o., IČO: 22334455\n");
        $this->indexedFile($contract, "Objednatel: Naše a.s., IČO: 87654321\nZhotovitel: Jiný s.r.o., DIČ: CZ33445566\n");
        $links = $this->app->make(DocumentLinks::class);
        $links->refresh($order);
        $links->refresh($contract);
        $item = $this->arrive();

        Sanctum::actingAs($this->admin);
        $checks = fn () => $this->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->invoice->id}")->assertOk()->collect('data.related')
            ->filter(fn (array $row) => $row['candidates'] !== [])->mapWithKeys(fn (array $row) => [$row['number'] => $row['candidates'][0]['checks']])->sortKeys()->all();
        $this->assertSame([null, null], array_column($checks(), 'counterparty'), 'Without Naše firma no check.');

        app(AppSettings::class)->set(Request::create('/'), $this->admin, AppSettings::OUR_COMPANY, [['ico' => '87654321', 'dic' => null]]);
        $this->assertSame([
            'OBJ-2026-5001' => ['counterparty' => 'same', 'currency' => 'unknown', 'identifiers' => null],
            'SML-2026-5001' => ['counterparty' => 'different', 'currency' => 'unknown', 'identifiers' => ['document' => [['kind' => 'company', 'value' => '22334455']], 'other' => [['kind' => 'vat', 'value' => 'CZ33445566']]]],
        ], $checks());
    }

    /**
     * Milestone 19, part A4: a candidate the filing user does not find gives no check either — with Naše firma filled in
     * and another counterparty on the hidden order, the answer is the one without the order.
     */
    public function test_a_candidate_the_filing_user_does_not_find_gives_no_check_like_a_missing_one(): void
    {
        $this->fakeExtractor((new FakeTextExtractor)->returns(self::TEXT."Dodavatel: Dodavatel s.r.o., IČO: 22334455\nOdběratel: Naše a.s., IČO: 87654321\n"));
        app(AppSettings::class)->set(Request::create('/'), $this->admin, AppSettings::OUR_COMPANY, [['ico' => '87654321', 'dic' => null]]);
        $item = $this->arrive();
        $clerkRole = Role::query()->create(['name' => 'Zpracovatel', 'name_key' => 'zpracovatel', 'can_process_inbox' => true]);
        $clerkRole->documentTypes()->sync([$this->invoice->id, $this->order->id]);
        $clerk = User::factory()->create(['role_id' => $clerkRole->id]);
        $item->forceFill(['assigned_to' => $clerk->id])->save();
        $this->onlyOwnDocuments();
        $related = fn (User $user) => $this->actingAs($user, 'sanctum')->getJson("/api/inbox/{$item->id}/related?document_type_id={$this->invoice->id}")->assertOk();
        $missing = $related($clerk)->json('data');

        $order = $this->linkDocument($this->admin, $this->order, 'Objednávka', ['number' => 'OBJ-2026-5001']);
        $this->indexedFile($order, "Odběratel: Naše a.s., IČO: 87654321\nDodavatel: Jiný s.r.o., IČO: 33445566\n");
        $this->app->make(DocumentLinks::class)->refresh($order);

        $checks = $related($this->admin)->collect('data.related')->mapWithKeys(fn (array $row) => [$row['number'] => array_column(array_column($row['candidates'], 'checks'), 'counterparty')])->all();
        $this->assertSame(['different'], $checks['OBJ-2026-5001'], 'Who finds the order sees the conflict.');
        $this->assertSame($missing, $related($clerk)->json('data'), 'The hidden order with another counterparty reads exactly like no order at all.');
    }

    public function test_filing_the_item_queues_the_linking_and_the_document_gets_its_links(): void
    {
        $order = $this->linkDocument($this->admin, $this->order, 'Objednávka', ['number' => 'OBJ-2026-5001']);
        $this->app->make(DocumentLinks::class)->refresh($order);
        $item = $this->arrive();
        $queue = Queue::fake();
        Sanctum::actingAs($this->admin);

        $documentId = (int) $this->postJson("/api/inbox/{$item->id}/convert", $this->documentPayload($this->invoice, Department::factory()->create(), ['name' => 'Faktura FV-2026-5001', 'metadata' => []]))->assertCreated()->json('data.document_id');

        $jobs = $queue->pushed(RefreshDocumentLinks::class)->filter(fn (RefreshDocumentLinks $job) => $job->documentId === $documentId);
        $this->assertCount(1, $jobs, 'One recomputation for the filed document, whatever changed in the transaction.');
        $jobs->first()?->handle($this->app->make(DocumentLinks::class));
        $this->assertSame([[$order->id, $documentId]], $this->activeLinks());
        $this->assertSame('rule', DocumentLink::query()->sole()->origin);
        $this->assertSame([false], array_column($this->getJson("/api/documents/{$documentId}/related")->json('data.links'), 'needs_review'), 'Not marked: one candidate.');
    }
}
