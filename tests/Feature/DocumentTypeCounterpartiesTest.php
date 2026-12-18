<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Models\AuditEvent;
use App\Models\DocumentType;
use App\Models\User;
use App\Users\UserAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCounterparties;
use Tests\TestCase;

/**
 * Milestone 22, part A4: the switch Protistrany of a document type — its default for a new type (a text field the reader
 * takes as an identifier field, the first Propojení, the first time the type becomes a target), the switch through the
 * API with its audit and without a new version, and what switching does to the counterparties of the documents.
 */
class DocumentTypeCounterpartiesTest extends TestCase
{
    use BuildsCounterparties, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
    }

    /**
     * @return array<string, array{0: list<array<string, mixed>>, 1: bool|null, 2: bool}>
     */
    public static function newTypes(): array
    {
        $text = fn (string $key, string $name) => ['key' => $key, 'name' => $name, 'data_type' => 'text', 'required' => false];

        return [
            'a field IČO' => [[$text('supplier_ico', 'IČO dodavatele')], null, true],
            'a field keyed ein (part A1)' => [[$text('supplier_ein', 'Dodavatel')], null, true],
            'a field named EIN (part A1)' => [[$text('party', 'Supplier EIN')], null, true],
            'a field VAT ID' => [[$text('vendor', 'Vendor VAT ID')], null, true],
            'no identifier field' => [[$text('counterparty', 'Protistrana')], null, false],
            'an amount VAT is no identifier field' => [[['key' => 'amount_vat', 'name' => 'DPH', 'data_type' => 'amount', 'required' => false]], null, false],
            'no fields' => [[], null, false],
            'switched off by the administrator' => [[$text('supplier_ico', 'IČO dodavatele')], false, false],
            'switched on by the administrator' => [[$text('subject', 'Předmět')], true, true],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     */
    #[DataProvider('newTypes')]
    public function test_a_new_type_switches_counterparties_on_by_an_identifier_field_unless_the_administrator_chooses(array $fields, ?bool $chosen, bool $expected): void
    {
        $response = $this->actingAs($this->admin, 'sanctum')->postJson('/api/document-types', [
            'name' => 'Nový typ', 'code' => 'novy', 'fields' => $fields, ...($chosen === null ? [] : ['counterparties' => $chosen]),
        ])->assertCreated();

        $this->assertSame($expected, $response->json('data.counterparties'));
        $this->assertSame($expected, (bool) DocumentType::query()->where('code', 'novy')->value('counterparties'));
    }

    public function test_the_first_propojeni_of_a_type_and_a_new_target_switch_counterparties_on_and_are_audited(): void
    {
        $invoice = $this->partyType('Faktura', false);
        $order = $this->partyType('Objednávka', false);
        $contract = $this->partyType('Smlouva', false);

        $this->actingAs($this->admin, 'sanctum')->putJson('/api/document-types/'.$invoice->id, [
            'name' => 'Faktura', 'linking' => ['own_from_name' => true, 'targets' => [['target_type_id' => $order->id, 'labels' => ['PO number']]]],
        ])->assertOk()->assertJsonPath('data.counterparties', true);

        $this->assertTrue((bool) DocumentType::query()->whereKey($invoice->id)->value('counterparties'), 'The first Propojení of the type.');
        $this->assertTrue((bool) DocumentType::query()->whereKey($order->id)->value('counterparties'), 'The type became a target for the first time.');
        $this->assertFalse((bool) DocumentType::query()->whereKey($contract->id)->value('counterparties'));
        foreach ([$invoice, $order] as $type) {
            $event = AuditEvent::query()->where('subject_type', 'document_type')->where('subject_id', $type->id)->where('event', 'document_type.updated')
                ->get()->first(fn (AuditEvent $event) => isset($event->context['changes']['counterparties']));
            $this->assertNotNull($event, $type->name.' has the change of the switch in the audit.');
            $this->assertSame(['from' => false, 'to' => true], $event->context['changes']['counterparties']);
        }

        DB::table('document_types')->where('id', $order->id)->update(['counterparties' => false]);
        $this->actingAs($this->admin, 'sanctum')->putJson('/api/document-types/'.$contract->id, [
            'name' => 'Smlouva', 'counterparties' => false, 'linking' => ['own_from_name' => true, 'targets' => [['target_type_id' => $order->id, 'labels' => ['Order No.']]]],
        ])->assertOk()->assertJsonPath('data.counterparties', false);

        $this->assertFalse((bool) DocumentType::query()->whereKey($contract->id)->value('counterparties'), 'The administrator switched it off in the same request.');
        $this->assertFalse((bool) DocumentType::query()->whereKey($order->id)->value('counterparties'), 'An earlier target stays as the administrator set it.');
    }

    public function test_switching_through_the_api_is_audited_without_a_new_version_and_takes_part_in_the_recomputation(): void
    {
        $type = $this->partyType('Poznámka', false);
        $version = $type->version;

        $this->actingAs($this->admin, 'sanctum')->putJson('/api/document-types/'.$type->id, ['name' => 'Poznámka', 'counterparties' => true])
            ->assertOk()->assertJsonPath('data.counterparties', true)->assertJsonPath('data.version', $version);

        $this->assertContains($type->id, app(DocumentLinks::class)->participatingTypes(), 'The switch alone makes the type take part.');
        $event = AuditEvent::query()->where('subject_type', 'document_type')->where('subject_id', $type->id)->latest('id')->firstOrFail();
        $this->assertSame(['counterparties' => ['from' => false, 'to' => true]], $event->context['changes']);

        $this->actingAs($this->admin, 'sanctum')->putJson('/api/document-types/'.$type->id, ['name' => 'Poznámka'])->assertOk()->assertJsonPath('data.counterparties', true);
        $this->assertSame(1, AuditEvent::query()->where('subject_type', 'document_type')->where('subject_id', $type->id)->count(), 'Saving without the key changes and audits nothing.');
    }

    public function test_switching_off_through_the_api_removes_the_automatic_counterparties_hides_the_manual_ones_and_switching_on_waits_for_a_recomputation(): void
    {
        $this->ours();
        $type = $this->partyType('Faktura');
        $type->defineFields([['key' => 'supplier_ico', 'name' => 'IČO dodavatele', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $automatic = $this->partyDocument($type->fresh() ?? $type, $this->admin, 'Faktura 1', ['supplier_ico' => '41862739']);
        $chosen = $this->partyDocument($type->fresh() ?? $type, $this->admin, 'Faktura 2', ['supplier_ico' => '52714069']);
        $links = app(DocumentLinks::class);
        $links->refresh($automatic);
        $links->refresh($chosen);
        $orphan = (int) $this->holder('company 41862739');
        $kept = (int) $this->holder('company 52714069');
        $this->assertNotSame(0, $orphan * $kept, 'The recomputation gave both documents their counterparty.');
        $links->chooseCounterparties(Request::create('/'), $this->admin, $chosen, [$kept]);

        $this->actingAs($this->admin, 'sanctum')->putJson('/api/document-types/'.$type->id, ['name' => 'Faktura', 'counterparties' => false])
            ->assertOk()->assertJsonPath('data.counterparties', false);

        $this->assertSame([], $this->rowsOf($automatic), 'The automatic counterparty is gone.');
        $this->assertNull(DB::table('counterparties')->find($orphan), 'Its counterparty lost its last document, so it was an orphan.');
        $this->assertNotSame([], $this->rowsOf($chosen), 'A manual choice stays stored.');
        $this->assertSame('off', $this->counterparties()->ofDocument($this->admin, $chosen->fresh() ?? $chosen)['state'], 'but no read shows it.');
        $this->assertSame([], $this->counterparties()->manualIdentifiers([$chosen->id]), 'The checks of links do not use it either.');

        $this->actingAs($this->admin, 'sanctum')->putJson('/api/document-types/'.$type->id, ['name' => 'Faktura', 'counterparties' => true])->assertOk();

        $this->assertSame(0, DB::table('documents')->where('document_type_id', $type->id)->whereNotNull('counterparties_refreshed_at')->count(), 'Switching on waits for the recomputation of the documents.');
        $this->assertSame([], $this->rowsOf($automatic), 'Nothing is assigned before it.');
    }

    public function test_the_type_resource_and_the_form_offer_the_switch_in_czech_and_english(): void
    {
        $type = $this->partyType('Faktura');

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/document-types/'.$type->id)->assertOk()->assertJsonPath('data.counterparties', true);
        $this->actingAs($this->admin)->get('/document-types/'.$type->id.'/edit')->assertOk()
            ->assertSee('id="type-counterparties"', false)->assertSee(__('dms.document_types.counterparties_help'))->assertSee('segments', false);
    }

    public function test_the_form_offers_the_switch_in_english(): void
    {
        $type = $this->partyType('Invoice');
        $english = app(UserAccounts::class)->setLocale($this->admin, 'en');

        $this->actingAs($english)->get('/document-types/'.$type->id.'/edit')->assertOk()->assertSee('<html lang="en"', false)
            ->assertSee('Business partners')->assertSee('company ID or VAT number');
    }
}
