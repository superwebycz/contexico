<?php

namespace Tests\Feature;

use App\Documents\LinkingSettings;
use App\Jobs\RecomputeTypeLinks;
use App\Models\AuditEvent;
use App\Models\DocumentType;
use App\Models\DocumentTypeLinking;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsLinks;
use Tests\TestCase;

/**
 * Milestone 18, part C: the Propojení settings of a document type — administrator only, audited, never a new type
 * version, recommended for types recognised by name or code (Czech and English), saved only on confirmation, and the
 * existing documents recomputed only on an explicit request.
 */
class LinkingSettingsTest extends TestCase
{
    use BuildsLinks, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(DocumentType $type, int $target): array
    {
        return [
            'name' => $type->name,
            'linking' => [
                'own_fields' => ['number'],
                'own_labels' => ['Číslo faktury', '  Invoice   No. '],
                'own_from_name' => true,
                'search_words' => ['faktura', 'invoice'],
                'targets' => [['target_type_id' => $target, 'fields' => ['order_number'], 'labels' => ['Číslo objednávky']]],
            ],
        ];
    }

    public function test_the_administrator_saves_the_settings_without_a_new_type_version_and_the_change_is_audited(): void
    {
        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        Sanctum::actingAs($this->admin);

        $saved = $this->putJson("/api/document-types/{$invoice->id}", self::payload($invoice, $order->id))->assertOk();
        $this->assertSame(['Číslo faktury', 'Invoice No.'], $saved->json('data.linking.own_labels'), 'Spaces are tidied.');
        $this->assertSame([['target_type_id' => $order->id, 'fields' => ['order_number'], 'labels' => ['Číslo objednávky']]], $saved->json('data.linking.targets'));
        $this->assertSame(1, $invoice->refresh()->version, 'Not a new version of the type (P-11).');
        $event = AuditEvent::query()->where('event', 'document_type.updated')->where('subject_id', $invoice->id)->sole();
        $this->assertSame(['from' => false, 'to' => true], $event->context['changes']['counterparties'], 'Milestone 22, part A4: the first Propojení switches Protistrany on in the same event.');
        $this->assertNull($event->context['changes']['linking']['from']);
        $this->assertSame(['Číslo faktury', 'Invoice No.'], $event->context['changes']['linking']['to']['own_labels']);

        $this->putJson("/api/document-types/{$invoice->id}", self::payload($invoice, $order->id))->assertOk();
        $this->assertSame(1, AuditEvent::query()->where('event', 'document_type.updated')->where('subject_id', $invoice->id)->count(), 'Saving the same settings is not audited again.');
        $this->putJson("/api/document-types/{$invoice->id}", ['name' => 'Faktura'])->assertOk()->assertJsonPath('data.linking.own_fields', ['number']);
        $this->assertNotNull(DocumentTypeLinking::query()->find($invoice->id), 'Without the linking key the settings stay.');
        $this->putJson("/api/document-types/{$invoice->id}", ['name' => 'Faktura', 'linking' => null])->assertOk()->assertJsonPath('data.linking', null);
        $this->assertNull(DocumentTypeLinking::query()->find($invoice->id));
    }

    public function test_the_settings_are_validated_and_reach_only_the_administrator(): void
    {
        $invoice = $this->linkType('Faktura', 'fa');
        $invoice->defineFields([]);
        $type = DocumentType::factory()->create(['name' => 'Dopis', 'code' => 'dopis']);
        $type->defineFields([['key' => 'sent_on', 'name' => 'Odesláno', 'data_type' => 'date', 'required' => false, 'options' => null]]);
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/document-types/{$type->id}", ['name' => 'Dopis', 'linking' => ['own_fields' => ['sent_on'], 'own_labels' => ['x'], 'targets' => [['target_type_id' => 999999]]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['linking.own_fields.0', 'linking.own_labels.0', 'linking.targets.0.target_type_id']);
        $this->putJson("/api/document-types/{$type->id}", ['name' => 'Dopis', 'linking' => ['own_labels' => array_fill(0, 21, 'Štítek')]])->assertUnprocessable();
        $this->putJson("/api/document-types/{$type->id}", ['name' => 'Dopis', 'linking' => ['own_labels' => ['(?i)regex.*']]])->assertOk()->assertJsonPath('data.linking.own_labels', ['(?i)regex.*']);

        $this->assertNotNull($this->getJson("/api/document-types/{$type->id}")->assertOk()->json('data.linking'));
        Sanctum::actingAs(User::factory()->create());
        $response = $this->getJson("/api/document-types/{$type->id}")->assertOk();
        $this->assertArrayNotHasKey('linking', $response->json('data'), 'The settings name other types; only the administrator gets them.');
        $this->assertArrayNotHasKey('linking_recommendation', $response->json('data'));
        $this->putJson("/api/document-types/{$type->id}", ['name' => 'Dopis', 'linking' => null])->assertForbidden();
    }

    public function test_types_are_recognised_by_name_or_code_in_czech_and_english_and_a_target_only_when_one_type_fits(): void
    {
        foreach ([['Faktura přijatá', 'fp', 'invoice'], ['Invoice', 'inv', 'invoice'], ['Dobropisy', 'x1', 'invoice'], ['Objednávky', 'x2', 'order'], ['Purchase orders', 'x3', 'order'],
            ['Smlouva o dílo', 'x4', 'contract'], ['Agreements', 'x5', 'contract'], ['Dopis', 'smlouva_x', 'contract'], ['Dopis', 'dopis', null]] as [$name, $code, $kind]) {
            $this->assertSame($kind, LinkingSettings::kind($name, $code), $name);
        }

        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        $this->linkType('Smlouva', 'sml');
        $this->linkType('Rámcová smlouva', 'rs');
        $recommendation = $this->app->make(LinkingSettings::class)->recommend($invoice);
        $this->assertNotNull($recommendation);
        $targets = [];
        foreach ($recommendation['targets'] as $target) {
            $targets[$target['kind']] = $target;
        }
        $this->assertSame(['order', 'contract', 'invoice'], array_keys($targets));
        [$orders, $contracts, $invoices] = array_values($targets);
        $this->assertSame($order->id, $orders['target_type_id'], 'One order type: proposed.');
        $this->assertSame(['order_number'], $orders['fields']);
        $this->assertNull($contracts['target_type_id'], 'Two contract types: the administrator chooses.');
        $this->assertCount(2, $contracts['choices']);
        $this->assertSame($invoice->id, $invoices['target_type_id'], 'A credit note cites an invoice: the type itself.');
        $this->assertContains('Číslo objednávky', $orders['labels']);
        $this->assertContains('Your PO number', $orders['labels']);
        $this->assertContains('faktuře', $recommendation['search_words']);
        $this->assertContains('invoice', $recommendation['search_words']);
        $this->assertNull($this->app->make(LinkingSettings::class)->recommend(DocumentType::factory()->create(['name' => 'Dopis', 'code' => 'dopis'])));
    }

    public function test_the_recommendation_is_shown_first_and_saved_for_the_chosen_types_only(): void
    {
        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        $contract = $this->linkType('Smlouva', 'sml');
        Sanctum::actingAs($this->admin);

        $shown = $this->getJson('/api/admin/linking/recommended')->assertOk()->json('data');
        $this->assertSame(['Faktura', 'Objednávka', 'Smlouva'], array_column(array_column($shown, 'document_type'), 'name'));
        $this->assertSame([false, false, false], array_column($shown, 'configured'));
        $this->assertSame(0, DocumentTypeLinking::query()->count(), 'Showing saves nothing.');

        $applied = $this->postJson('/api/admin/linking/recommended', ['type_ids' => [$invoice->id, $order->id]])->assertOk()->json('data');
        $this->assertSame([true, true, false], array_column($applied, 'configured'));
        $this->assertSame([$order->id, $contract->id, $invoice->id], array_column($this->getJson("/api/document-types/{$invoice->id}")->json('data.linking.targets'), 'target_type_id'));
        $this->assertSame(2, AuditEvent::query()->where('event', 'document_type.updated')->get()->filter(fn (AuditEvent $event) => isset($event->context['changes']['linking']))->count());

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/linking/recommended')->assertForbidden();
        $this->postJson('/api/admin/linking/recommended', ['type_ids' => [$contract->id]])->assertForbidden();
    }

    public function test_existing_documents_are_recomputed_only_on_request_in_the_queue(): void
    {
        Queue::fake();
        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        $this->linkDocument($this->admin, $invoice, 'Faktura 1');
        $this->linkDocument($this->admin, $invoice, 'Faktura 2');
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/document-types/{$invoice->id}", self::payload($invoice, $order->id))->assertOk();
        Queue::assertNotPushed(RecomputeTypeLinks::class);

        $this->postJson("/api/document-types/{$invoice->id}/linking/recompute")->assertAccepted()->assertJsonPath('data.documents', 2);
        Queue::assertPushed(RecomputeTypeLinks::class, fn (RecomputeTypeLinks $job) => $job->typeId === $invoice->id);
        $this->assertSame(['name' => 'Faktura', 'count' => 2], AuditEvent::query()->where('event', 'document_type.links_recompute_requested')->sole()->context);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/document-types/{$invoice->id}/linking/recompute")->assertForbidden();
    }
}
