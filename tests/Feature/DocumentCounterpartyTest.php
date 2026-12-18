<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Enums\DocumentStatus;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsCounterparties;
use Tests\TestCase;

/**
 * Milestone 22, part A5: the counterparties of a document through GET and PUT /api/documents/{document}/counterparty —
 * the states of the detail, the order of the answers (404, 403, 409, 422), the manual choice and restoring the automatic
 * one with their audit, the document itself untouched, and the check of a link following the choice.
 */
class DocumentCounterpartyTest extends TestCase
{
    use BuildsCounterparties, RefreshDatabase;

    private User $admin;

    private User $author;

    private DocumentType $invoice;

    private DocumentLinks $links;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->author = User::factory()->create();
        $this->links = app(DocumentLinks::class);
        $this->invoice = $this->partyType('Faktura');
        $this->invoice->defineFields([['key' => 'supplier_ico', 'name' => 'IČO dodavatele', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $this->invoice = $this->invoice->fresh() ?? $this->invoice;
        $this->ours();
    }

    private function invoiceOf(User $owner, string $name, ?string $ico = null): Document
    {
        $document = $this->partyDocument($this->invoice, $owner, $name, $ico === null ? [] : ['supplier_ico' => $ico]);
        $this->links->refresh($document);

        return $document->fresh() ?? $document;
    }

    private function url(Document $document): string
    {
        return '/api/documents/'.$document->id.'/counterparty';
    }

    public function test_the_detail_shows_the_state_and_who_may_change_it(): void
    {
        $auto = $this->invoiceOf($this->author, 'Faktura 1', '41862739');
        $none = $this->invoiceOf($this->author, 'Faktura 2');
        $pending = $this->partyDocument($this->invoice, $this->author, 'Faktura 3', ['supplier_ico' => '52714069']);

        $this->actingAs($this->author, 'sanctum')->getJson($this->url($auto))->assertOk()
            ->assertJsonPath('data.state', 'auto')->assertJsonPath('data.can_change', true)
            ->assertJsonPath('data.counterparties.0.identifiers.0', ['kind' => 'company', 'value' => '41862739'])->assertJsonPath('data.counterparties.0.visible', true);
        $this->actingAs($this->author, 'sanctum')->getJson($this->url($none))->assertOk()->assertJsonPath('data.state', 'none');
        $this->actingAs($this->author, 'sanctum')->getJson($this->url($pending))->assertOk()->assertJsonPath('data.state', 'pending');

        $reader = $this->userOfTypes($this->invoice);
        $this->actingAs($reader, 'sanctum')->getJson($this->url($auto))->assertOk()->assertJsonPath('data.can_change', false);
        $this->actingAs($this->userOfTypes($this->partyType('Jiný typ')), 'sanctum')->getJson($this->url($auto))->assertNotFound();

        $this->noOurs();
        $this->actingAs($this->author, 'sanctum')->getJson($this->url($auto))->assertOk()->assertJsonPath('data.state', 'our_company_missing')->assertJsonPath('data.counterparties', []);
        $this->ours();
        DB::table('document_types')->where('id', $this->invoice->id)->update(['counterparties' => false]);
        $this->actingAs($this->author, 'sanctum')->getJson($this->url($auto))->assertOk()->assertJsonPath('data.state', 'off');
    }

    public function test_a_choice_answers_in_the_order_404_403_409_422(): void
    {
        $document = $this->invoiceOf($this->author, 'Faktura 1', '41862739');
        $other = $this->invoiceOf($this->author, 'Faktura 2', '52714069');
        $otherParty = (int) $this->holder('company 52714069');
        $hiddenType = $this->partyType('Smlouva');
        $hiddenType->defineFields([['key' => 'counterparty_ico', 'name' => 'IČO protistrany', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $contract = $this->partyDocument($hiddenType->fresh() ?? $hiddenType, $this->admin, 'Smlouva', ['counterparty_ico' => '63418270']);
        $this->links->refresh($contract);
        $hidden = (int) $this->holder('company 63418270');
        $ours = $this->counterparties()->nameByIdentifier('company', '87654321', 'Naše firma');

        $this->actingAs($this->userOfTypes($this->partyType('Jiný typ')), 'sanctum')->putJson($this->url($document), ['counterparty_ids' => [$otherParty]])->assertNotFound();
        $this->actingAs($this->userOfTypes($this->invoice), 'sanctum')->putJson($this->url($document), ['counterparty_ids' => ['x']])->assertForbidden();

        $this->noOurs();
        $this->actingAs($this->author, 'sanctum')->putJson($this->url($document), ['counterparty_ids' => ['x']])->assertStatus(409)->assertJsonPath('error.code', 'our_company_missing');
        $this->ours();
        DB::table('document_types')->where('id', $this->invoice->id)->update(['counterparties' => false]);
        $this->actingAs($this->author, 'sanctum')->putJson($this->url($document), ['counterparty_ids' => ['x']])->assertStatus(409)->assertJsonPath('error.code', 'counterparties_off');
        DB::table('document_types')->where('id', $this->invoice->id)->update(['counterparties' => true]);

        $reader = $this->userOfTypes($this->invoice);
        $readersDocument = $this->invoiceOf($reader, 'Faktura čtenáře', '74185296');
        foreach ([
            'six' => [1, 2, 3, 4, 5, 6],
            'duplicates' => [$otherParty, $otherParty],
            'not a number' => ['x'],
            'missing' => [999999],
            'ours' => [$ours],
        ] as $case => $ids) {
            $errors = (array) $this->actingAs($this->author, 'sanctum')->putJson($this->url($document), ['counterparty_ids' => $ids])->assertUnprocessable()->json('errors');
            $this->assertNotSame([], array_filter(array_keys($errors), fn (string $key) => str_starts_with($key, 'counterparty_ids')), $case);
        }
        $this->actingAs($this->author, 'sanctum')->putJson($this->url($document), [])->assertUnprocessable();
        $this->actingAs($reader, 'sanctum')->putJson($this->url($readersDocument), ['counterparty_ids' => [$hidden]])->assertUnprocessable()
            ->assertJsonValidationErrors(['counterparty_ids' => __('dms.document_counterparty.errors.not_found')]);
        $this->actingAs($reader, 'sanctum')->putJson($this->url($readersDocument), ['counterparty_ids' => [999999]])->assertUnprocessable()
            ->assertJsonValidationErrors(['counterparty_ids' => __('dms.document_counterparty.errors.not_found')]);
        $this->assertSame('auto', $this->counterparties()->ofDocument($this->author, $document)['state'], 'Nothing was chosen.');
        $this->assertNotSame(0, $other->id);
    }

    public function test_the_author_chooses_and_restores_in_every_state_without_touching_the_document(): void
    {
        $document = $this->invoiceOf($this->author, 'Faktura 1', '41862739');
        $other = $this->invoiceOf($this->author, 'Faktura 2', '52714069');
        $chosen = (int) $this->holder('company 52714069');
        DB::table('documents')->where('id', $document->id)->update(['status' => DocumentStatus::Approved->value, 'updated_at' => '2026-01-02 03:04:05']);
        $before = DB::table('documents')->where('id', $document->id)->first(['metadata', 'updated_at', 'type_version', 'status']);

        $this->actingAs($this->author, 'sanctum')->putJson($this->url($document), ['counterparty_ids' => [$chosen]])->assertOk()
            ->assertJsonPath('data.state', 'manual')->assertJsonPath('data.set_by.id', $this->author->id)->assertJsonPath('data.counterparties.0.id', $chosen);
        $this->assertEquals($before, DB::table('documents')->where('id', $document->id)->first(['metadata', 'updated_at', 'type_version', 'status']), 'Metadata, updated_at, version and state stay.');
        $set = AuditEvent::query()->where('event', 'document.counterparty_set')->where('subject_id', $document->id)->sole();
        $this->assertSame([$chosen], $set->context['counterparty_ids']);
        $this->assertSame('auto', $set->context['previous_source']);

        $this->links->refreshMany();
        $this->assertSame('manual', $this->counterparties()->ofDocument($this->author, $document)['state'], 'The manual choice survives the recomputation of all documents.');

        $this->actingAs($this->admin, 'sanctum')->putJson($this->url($document), ['counterparty_ids' => []])->assertOk()->assertJsonPath('data.state', 'auto')
            ->assertJsonPath('data.counterparties.0.identifiers.0.value', '41862739');
        $this->assertSame(1, AuditEvent::query()->where('event', 'document.counterparty_cleared')->where('subject_id', $document->id)->count());
        $this->assertEquals($before, DB::table('documents')->where('id', $document->id)->first(['metadata', 'updated_at', 'type_version', 'status']));
        $this->assertNotSame(0, $other->id);
    }

    public function test_the_check_of_a_link_follows_the_manual_choice_and_back(): void
    {
        $unknown = $this->invoiceOf($this->author, 'Faktura bez IČO');
        $cited = $this->invoiceOf($this->author, 'Faktura s IČO', '41862739');
        $party = (int) $this->holder('company 41862739');
        $link = $this->links->link($this->requestBy($this->admin), $this->admin, $unknown, $cited);
        $this->assertSame(DocumentLink::UNKNOWN, $link->fresh()?->counterparty_check);

        $this->actingAs($this->author, 'sanctum')->putJson($this->url($unknown), ['counterparty_ids' => [$party]])->assertOk();
        $this->assertSame(DocumentLink::SAME, DocumentLink::query()->findOrFail($link->id)->counterparty_check, 'The chosen counterparty enters the check at once.');

        $this->actingAs($this->author, 'sanctum')->putJson($this->url($unknown), ['counterparty_ids' => []])->assertOk();
        $this->assertSame(DocumentLink::UNKNOWN, DocumentLink::query()->findOrFail($link->id)->counterparty_check, 'Restored: the document gives no identifier again.');
    }
}
