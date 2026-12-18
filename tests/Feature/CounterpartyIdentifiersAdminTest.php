<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Documents\DocumentLinks;
use App\Models\AuditEvent;
use App\Models\Counterparty;
use App\Models\CounterpartyIdentifier;
use App\Models\DocumentCounterparty;
use App\Models\DocumentLink;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsLinks;
use Tests\TestCase;

/**
 * Milestone 22, part A6: POST and DELETE /api/admin/counterparties/{counterparty}/identifiers, administrator only. An
 * identifier is normalized as the reader normalizes it (201); never an invalid one, one of Naše firma or one another
 * counterparty holds (taken, with that counterparty, so the screen offers a merge). Never the last identifier, never an
 * IČO or a Czech DIČ of the same company as another identifier the counterparty keeps (same_company). Both go through
 * DocumentLinks: the documents with manual rows of the counterparty have the checks of their links again, those with
 * automatic rows are synchronized again after a removal. The audit keeps the kind, never the value.
 */
class CounterpartyIdentifiersAdminTest extends TestCase
{
    use BuildsCounterparties, BuildsLinks, RefreshDatabase;

    private User $admin;

    private DocumentType $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->partyType('Faktura');
        $this->ours();
    }

    private function invoiceParty(string ...$written): int
    {
        return $this->counterpartyOn($this->partyDocument($this->invoice, $this->admin), ...$written);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function add(int $counterparty, array $body, ?User $user = null): TestResponse
    {
        Sanctum::actingAs($user ?? $this->admin);

        return $this->postJson("/api/admin/counterparties/$counterparty/identifiers", $body);
    }

    /**
     * @return TestResponse<Response>
     */
    private function remove(int $counterparty, int $identifier, ?User $user = null): TestResponse
    {
        Sanctum::actingAs($user ?? $this->admin);

        return $this->deleteJson("/api/admin/counterparties/$counterparty/identifiers/$identifier");
    }

    private function identifierId(string $written): int
    {
        $identifier = self::identifier($written);

        return (int) CounterpartyIdentifier::query()->where('kind', $identifier['kind'])->where('value', $identifier['value'])->value('id');
    }

    /**
     * The events of identifiers of the counterparty with their context.
     *
     * @return list<array{0: string, 1: array<string, mixed>|null}>
     */
    private function events(int $counterparty): array
    {
        return array_values(array_map(fn (AuditEvent $event) => [$event->event, $event->context], AuditEvent::query()->where('subject_type', AuditLog::SUBJECT_COUNTERPARTY)
            ->where('subject_id', $counterparty)->where('event', 'like', 'counterparty.identifier%')->orderBy('id')->get()->all()));
    }

    public function test_an_administrator_adds_an_identifier_normalized_never_an_invalid_ours_or_taken_one(): void
    {
        $alfa = $this->invoiceParty('company 41862739');
        $beta = $this->invoiceParty('company 52714069');

        $added = $this->add($alfa, ['kind' => 'vat', 'value' => 'gb 318 4072 65'])->assertCreated();
        $this->assertSame(['requested_id' => $alfa, 'queued' => false], $added->json('meta'));
        $this->assertSame([['company', '41862739', false], ['vat', 'GB318407265', true]], array_map(fn (array $identifier) => [$identifier['kind'], $identifier['value'], $identifier['by_person']], $added->json('data.identifiers')));
        $this->assertSame($this->admin->id, CounterpartyIdentifier::query()->findOrFail($this->identifierId('vat GB318407265'))->added_by);
        $this->assertSame([['counterparty.identifier_added', ['kind' => 'vat']]], $this->events($alfa), 'The kind, never the value.');
        $this->add($alfa, ['kind' => 'company', 'value' => '12-3456789'])->assertCreated()->assertJsonPath('data.identifiers.1', ['id' => $this->identifierId('company 123456789'), 'kind' => 'company', 'value' => '123456789', 'by_person' => true]);

        $error = fn (array $body) => $this->add($alfa, $body)->assertUnprocessable()->json('error');
        foreach ([['company', '12'], ['company', '123-45-6789'], ['vat', '41862739'], ['vat', 'CZ-1234']] as [$kind, $value]) {
            $this->assertSame(['code' => 'invalid', 'message' => __('dms.counterparties.errors.invalid')], $error(['kind' => $kind, 'value' => $value]), "$kind $value");
        }
        foreach ([['company', '876 54 321'], ['vat', 'cz87654321'], ['vat', 'CZ 876 543 21']] as [$kind, $value]) {
            $this->assertSame(['code' => 'ours', 'message' => __('dms.counterparties.errors.ours')], $error(['kind' => $kind, 'value' => $value]), "$kind $value is ours.");
        }
        foreach ([['company', '52714069'], ['vat', 'CZ52714069']] as [$kind, $value]) {
            $this->assertSame(['code' => 'taken', 'message' => __('dms.counterparties.errors.taken'), 'counterparty_id' => $beta], $error(['kind' => $kind, 'value' => $value]), "$kind $value belongs to Beta, also through the twin.");
        }
        $this->assertArrayNotHasKey('counterparty_id', $error(['kind' => 'vat', 'value' => 'GB318407265']), 'Taken by the counterparty itself: nothing to merge with.');
        foreach ([[], ['kind' => 'ein', 'value' => '123456789'], ['kind' => 'company'], ['kind' => 'company', 'value' => str_repeat('1', 41)], ['kind' => ['company'], 'value' => '41862739']] as $body) {
            $this->add($alfa, $body)->assertUnprocessable()->assertJsonMissingPath('error');
        }

        $this->add($alfa, ['kind' => 'vat', 'value' => 'DE274961538'], $this->userOfTypes($this->invoice))->assertForbidden();
        $this->add(999999, ['kind' => 'vat', 'value' => 'DE274961538'])->assertNotFound();
        $this->assertSame(['company 123456789', 'company 41862739', 'vat GB318407265'], $this->identifiersOf($alfa), 'Nothing else was added.');
        $this->assertSame(['company 52714069'], $this->identifiersOf($beta));
    }

    public function test_an_administrator_removes_an_identifier_never_the_last_one_or_one_of_the_same_company_as_another(): void
    {
        $alfa = $this->invoiceParty('company 41862739', 'vat CZ41862739');
        $this->add($alfa, ['kind' => 'vat', 'value' => 'GB318407265'])->assertCreated();
        $beta = $this->invoiceParty('company 52714069');

        foreach (['company 41862739', 'vat CZ41862739'] as $written) {
            $this->remove($alfa, $this->identifierId($written))->assertUnprocessable()
                ->assertExactJson(['error' => ['code' => 'same_company', 'message' => __('dms.counterparties.errors.same_company')]]);
        }
        $this->remove($alfa, $this->identifierId('company 52714069'))->assertNotFound();
        $this->remove($alfa, 999999)->assertNotFound();
        $this->remove(999999, $this->identifierId('company 52714069'))->assertNotFound();
        $this->remove($alfa, $this->identifierId('vat GB318407265'), $this->userOfTypes($this->invoice))->assertForbidden();
        $this->assertSame(['company 41862739', 'vat CZ41862739', 'vat GB318407265'], $this->identifiersOf($alfa));

        $removed = $this->remove($alfa, $this->identifierId('vat GB318407265'))->assertOk();
        $this->assertSame([['company', '41862739'], ['vat', 'CZ41862739']], array_map(fn (array $identifier) => [$identifier['kind'], $identifier['value']], $removed->json('data.identifiers')));
        $this->assertSame(['requested_id' => $alfa, 'queued' => false], $removed->json('meta'));
        $this->assertSame([['counterparty.identifier_added', ['kind' => 'vat']], ['counterparty.identifier_removed', ['kind' => 'vat']]], $this->events($alfa));

        $this->remove($beta, $this->identifierId('company 52714069'))->assertUnprocessable()
            ->assertExactJson(['error' => ['code' => 'last_identifier', 'message' => __('dms.counterparties.errors.last_identifier')]]);
        $this->assertSame(['company 52714069'], $this->identifiersOf($beta));

        $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($beta), Counterparty::query()->findOrFail($alfa));
        $this->assertSame(['company 41862739', 'vat CZ41862739'], array_map(fn (array $identifier) => $identifier['kind'].' '.$identifier['value'],
            $this->remove($beta, $this->identifierId('company 52714069'))->assertOk()->json('data.identifiers')), 'A merged id works on its target.');
    }

    public function test_removing_the_identifier_of_the_last_document_of_a_counterparty_nothing_keeps_answers_without_its_page(): void
    {
        $links = app(DocumentLinks::class);
        $this->configureLinking($this->invoice);
        $orphan = $this->counterparties()->forName(self::party('company 41862739', 'vat GB318407265'));
        $document = $this->linkDocument($this->admin, $this->invoice, 'Doklad');
        $this->indexedFile($document, "Dodavatel: Alfa s.r.o., IČO: 41862739\n", 'priloha.txt');
        $links->refreshMany();
        $this->assertSame([$orphan => DocumentCounterparty::AUTO], $this->rowsOf($document));

        $this->remove($orphan, $this->identifierId('company 41862739'))->assertOk()->assertExactJson(['data' => null, 'meta' => ['requested_id' => $orphan, 'queued' => false]]);
        $this->assertNull(Counterparty::query()->find($orphan), 'Unnamed, without an identifier of a person or a remembered name and without its document: an orphan of the synchronization.');
        $own = (int) $this->holder('company 41862739');
        $this->assertSame([$own => DocumentCounterparty::AUTO], $this->rowsOf($document), 'The number removed has a counterparty of its own.');
        $this->assertSame([['counterparty.identifier_removed', ['kind' => 'company']]], $this->events($orphan));
    }

    public function test_adding_an_identifier_rechecks_a_manual_link_and_removing_it_gives_the_number_a_counterparty_of_its_own(): void
    {
        $links = app(DocumentLinks::class);
        $this->configureLinking($this->invoice);
        $plain = DocumentType::factory()->create(['name' => 'Dodací list', 'counterparties' => false]);
        $this->configureLinking($plain);
        $withText = function (string $text, DocumentType $type) {
            $document = $this->linkDocument($this->admin, $type, 'Doklad');
            $this->indexedFile($document, $text, 'priloha.txt');

            return $document;
        };
        $supplier = $withText("Dodavatel: Alfa s.r.o., IČO: 41862739\n", $this->invoice);
        $chosen = $withText("Faktura bez dodavatele\n", $this->invoice);
        $delivery = $withText("Delivery note\nVAT No: GB318407265\n", $plain);
        $links->refreshMany();
        $alfa = (int) $this->holder('company 41862739');
        Sanctum::actingAs($this->admin);
        $this->putJson("/api/documents/{$chosen->id}/counterparty", ['counterparty_ids' => [$alfa]])->assertOk()->assertJsonPath('data.state', 'manual');
        $this->postJson("/api/documents/{$chosen->id}/related", ['document_id' => $delivery->id])->assertCreated();
        $link = fn () => DocumentLink::query()->where('document_a_id', min($chosen->id, $delivery->id))->where('document_b_id', max($chosen->id, $delivery->id))->sole();
        $this->assertSame(DocumentLink::UNKNOWN, $link()->counterparty_check, 'A company ID and a GB VAT number never compare.');

        $this->add($alfa, ['kind' => 'vat', 'value' => 'GB 318 4072 65'])->assertCreated()->assertJsonPath('meta.queued', false);
        $this->assertSame(DocumentLink::SAME, $link()->counterparty_check, 'The document with the manual choice of the counterparty is checked again at once.');

        $joining = $withText("Invoice\nVAT No: GB318407265\n", $this->invoice);
        $links->refresh($joining);
        $this->assertSame([$alfa => DocumentCounterparty::AUTO], $this->rowsOf($joining), 'The identifier the administrator added finds its documents.');

        $this->remove($alfa, $this->identifierId('vat GB318407265'))->assertOk()->assertJsonPath('meta.queued', false);
        $this->assertSame(DocumentLink::UNKNOWN, $link()->counterparty_check);
        $own = (int) $this->holder('vat GB318407265');
        $this->assertNotSame($alfa, $own);
        $this->assertSame([[$own => DocumentCounterparty::AUTO], [$alfa => DocumentCounterparty::AUTO]], [$this->rowsOf($joining), $this->rowsOf($supplier)], 'The number removed gets a counterparty of its own at once.');
        $this->assertNull(Counterparty::query()->findOrFail($own)->name);
        Sanctum::actingAs($this->admin);
        $this->assertSame([$alfa => 2, $own => 1], array_column($this->getJson('/api/counterparties')->assertOk()->json('data'), 'documents_count', 'id'), 'The supplier and the manual choice stay with Alfa.');
    }
}
