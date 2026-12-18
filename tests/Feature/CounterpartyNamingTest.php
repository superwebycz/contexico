<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Models\AuditEvent;
use App\Models\Counterparty;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\User;
use App\Models\WorkflowLevel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsCounterparties;
use Tests\TestCase;

/**
 * Milestone 22, part A6: PUT /api/counterparties/{counterparty} names a counterparty. Anyone who sees it (a document
 * the user finds in lists, 6b) names an unnamed one or confirms or corrects a name a document only proposed (part A3b,
 * the decision of the user: a proposal counts as unnamed and confirming it is the same name again); a name of a person
 * is renamed by the administrator only (403 before the name is checked). A participant of an approval who opens the
 * document only through DocumentAccess::visibleTo sees the name in the detail of the document but may not name it. The
 * audit (counterparty.named, .renamed) keeps no name and is for the administrator only.
 */
class CounterpartyNamingTest extends TestCase
{
    use BuildsCounterparties, RefreshDatabase;

    private User $admin;

    private User $reader;

    private DocumentType $invoice;

    private DocumentType $contract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['name' => 'Správce']);
        $this->invoice = $this->partyType('Faktura');
        $this->contract = $this->partyType('Smlouva');
        $this->reader = $this->userOfTypes($this->invoice);
        $this->ours();
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function nameAs(User $user, int $id, array $body): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->putJson("/api/counterparties/$id", $body);
    }

    private function invoiceParty(string ...$written): int
    {
        return $this->counterpartyOn($this->partyDocument($this->invoice, $this->admin), ...$written);
    }

    private function fresh(int $id): Counterparty
    {
        return Counterparty::query()->findOrFail($id);
    }

    /**
     * The events of the counterparty: event => context, oldest first.
     *
     * @return list<array{0: string, 1: array<string, mixed>|null, 2: int|null}>
     */
    private function events(int $id): array
    {
        return array_values(array_map(fn (AuditEvent $event) => [$event->event, $event->context, $event->actor_id],
            AuditEvent::query()->where('subject_type', AuditLog::SUBJECT_COUNTERPARTY)->where('subject_id', $id)->orderBy('id')->get()->all()));
    }

    public function test_whoever_sees_an_unnamed_counterparty_names_it_and_only_the_administrator_renames_it(): void
    {
        $x = $this->invoiceParty('company 41862739');

        $named = $this->nameAs($this->reader, $x, ['name' => "  Alfa \u{200B}  s.r.o.  "])->assertOk();
        $this->assertSame([$x, 'Alfa s.r.o.', false, false, false, false, ['requested_id' => $x]],
            [$named->json('data.id'), $named->json('data.name'), $named->json('data.name_proposed'), $named->json('data.can_name'), $named->json('data.can_rename'), $named->json('data.can_manage'), $named->json('meta')],
            'Cleaned like a remembered name; the user who named it may not rename it.');
        $this->assertSame([Counterparty::NAME_FROM_PERSON, $this->reader->id], [$this->fresh($x)->name_source, $this->fresh($x)->named_by]);

        $this->nameAs($this->reader, $x, ['name' => 'Beta s.r.o.'])->assertForbidden()
            ->assertExactJson(['error' => ['code' => 'not_allowed', 'message' => __('dms.counterparties.errors.not_allowed')]]);
        $this->nameAs($this->reader, $x, ['name' => ''])->assertForbidden()->assertJsonPath('error.code', 'not_allowed');
        $this->nameAs($this->reader, $x, ['name' => 'Alfa s.r.o.'])->assertForbidden();
        $this->assertSame('Alfa s.r.o.', $this->fresh($x)->name);

        $this->assertSame([true, false], [$this->nameAs($this->admin, $x, ['name' => 'Beta a.s.'])->assertOk()->json('data.can_rename'), $this->fresh($x)->nameProposed()]);
        $this->nameAs($this->admin, $x, ['name' => 'Beta a.s.'])->assertOk();
        $this->assertSame([['counterparty.named', [], $this->reader->id], ['counterparty.renamed', [], $this->admin->id]], $this->events($x),
            'One event per change, the same name again changes nothing; never the name in the audit.');

        Sanctum::actingAs($this->reader);
        $this->assertSame([], preg_grep('/^counterparty\./', array_column($this->getJson('/api/activity')->assertOk()->json('data'), 'event')), 'The events are for the administrator only, even the own one.');
        Sanctum::actingAs($this->admin);
        $audit = $this->getJson('/api/audit?per_page=100')->assertOk();
        $this->assertEqualsCanonicalizing(['counterparty.named', 'counterparty.renamed'], array_values(preg_grep('/^counterparty\./', array_column($audit->json('data'), 'event')) ?: []));
        $this->assertStringNotContainsString('Alfa', (string) $audit->getContent());
        $this->assertStringNotContainsString('Beta', (string) $audit->getContent());
    }

    public function test_a_name_has_two_characters_with_a_letter_or_a_digit_at_most_150(): void
    {
        $x = $this->invoiceParty('company 41862739');

        $this->nameAs($this->reader, $x, [])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->nameAs($this->reader, $x, ['name' => ['Alfa']])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->nameAs($this->reader, $x, ['name' => str_repeat('a', 151)])->assertUnprocessable()->assertJsonValidationErrors('name');
        foreach (['A', '  –  ', '!?', "\u{200B}A\u{200B}"] as $name) {
            $this->nameAs($this->reader, $x, ['name' => $name])->assertUnprocessable()
                ->assertExactJson(['error' => ['code' => 'name', 'message' => __('dms.counterparties.errors.name')]]);
        }
        $this->assertSame([null, []], [$this->fresh($x)->name, $this->events($x)], 'Nothing is written.');

        $this->assertSame(str_repeat('a', 150), $this->nameAs($this->reader, $x, ['name' => str_repeat('a', 150)])->assertOk()->json('data.name'));
        $y = $this->invoiceParty('company 52714069');
        $this->assertSame('AB', $this->nameAs($this->reader, $y, ['name' => '<b>AB</b>'])->assertOk()->json('data.name'), 'Tags out, as in a remembered name.');
        $z = $this->invoiceParty('vat GB318407265');
        $this->assertSame('Alfa s.r.o.', $this->nameAs($this->reader, $z, ['name' => 'Alfa s.r.o.'])->assertOk()->json('data.name'), 'Names are not unique.');
    }

    public function test_a_hidden_counterparty_answers_like_a_missing_one_and_a_merged_id_names_its_target(): void
    {
        $x = $this->invoiceParty('company 41862739');
        $hidden = $this->counterpartyOn($this->partyDocument($this->contract, $this->admin), 'company 52714069');

        $missing = Arr::except((array) $this->nameAs($this->reader, 999999, ['name' => 'Alfa'])->assertNotFound()->json(), ['trace']);
        $this->assertSame($missing, Arr::except((array) $this->nameAs($this->reader, $hidden, ['name' => 'Alfa'])->assertNotFound()->json(), ['trace']));
        $this->assertSame($missing, Arr::except((array) $this->nameAs($this->reader, $hidden, [])->assertNotFound()->json(), ['trace']), '404 before the name is checked.');
        $this->assertNull($this->fresh($hidden)->name);

        $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, $this->fresh($hidden), $this->fresh($x));
        $named = $this->nameAs($this->reader, $hidden, ['name' => 'Alfa s.r.o.'])->assertOk();
        $this->assertSame([$x, 'Alfa s.r.o.', ['requested_id' => $hidden]], [$named->json('data.id'), $named->json('data.name'), $named->json('meta')], 'The merged id names its visible target.');
        $this->assertSame('Alfa s.r.o.', $this->fresh($x)->name);

        $this->app['auth']->forgetGuards();
        $this->putJson("/api/counterparties/$x", ['name' => 'Beta'])->assertUnauthorized();
    }

    public function test_a_participant_who_opens_the_document_only_for_the_approval_sees_the_name_but_may_not_name_it(): void
    {
        $finance = Department::factory()->create(['name' => 'Finance']);
        $level = WorkflowLevel::query()->create(['department_id' => $finance->id, 'level_order' => 1, 'name' => 'Kontrola']);
        $level->approvers()->attach([$this->reader->id]);
        $author = $this->userOfTypes($this->contract);
        $contract = $this->partyDocument($this->contract, $author, 'Smlouva ke schválení');
        $this->assertSame($finance->id, $contract->department_id);
        $z = $this->counterpartyOn($contract, 'company 52714069');
        Sanctum::actingAs($author);
        $this->postJson("/api/documents/{$contract->id}/submit")->assertOk();

        Sanctum::actingAs($this->reader);
        $this->getJson("/api/documents/{$contract->id}")->assertOk();
        $this->assertSame([['id' => $z, 'name' => null, 'visible' => false]], array_map(fn (array $party) => Arr::only($party, ['id', 'name', 'visible']), $this->getJson("/api/documents/{$contract->id}/counterparty")->assertOk()->json('data.counterparties')),
            'The participant sees the counterparty of the document, without its page.');
        $this->getJson("/api/counterparties/$z")->assertNotFound();
        $this->nameAs($this->reader, $z, ['name' => 'Gama s.r.o.'])->assertNotFound();
        $this->assertSame([], $this->getJson('/api/counterparties')->assertOk()->json('data'));
        $this->assertSame([null, []], [$this->fresh($z)->name, $this->events($z)]);

        $this->nameAs($author, $z, ['name' => 'Gama s.r.o.'])->assertOk();
        Sanctum::actingAs($this->reader);
        $this->assertSame('Gama s.r.o.', $this->getJson("/api/documents/{$contract->id}/counterparty")->assertOk()->json('data.counterparties.0.name'), 'The name shows in the detail of the document (point 5).');
    }

    public function test_whoever_sees_a_proposal_confirms_it_with_the_same_name_and_only_the_administrator_renames_it_then(): void
    {
        $document = $this->partyDocument($this->invoice, $this->admin);
        $this->counterparties()->sync([$document->id => self::party('company 41862739')], [], [$document->id => [['kind' => 'company', 'value' => '41862739', 'name' => 'Alfa s.r.o.']]]);
        $x = (int) $this->holder('company 41862739');
        Sanctum::actingAs($this->reader);
        $this->assertSame(['Alfa s.r.o.', true, true, false], array_values(Arr::only($this->getJson("/api/counterparties/$x")->assertOk()->json('data'), ['name', 'name_proposed', 'can_name', 'can_rename'])));
        $this->assertTrue($this->getJson('/api/counterparties')->assertOk()->json('data.0.name_proposed'), 'The register marks the proposal.');

        $confirmed = $this->nameAs($this->reader, $x, ['name' => 'Alfa s.r.o.'])->assertOk();
        $this->assertSame(['Alfa s.r.o.', false, false, false], array_values(Arr::only($confirmed->json('data'), ['name', 'name_proposed', 'can_name', 'can_rename'])));
        $this->assertSame([Counterparty::NAME_FROM_PERSON, $this->reader->id], [$this->fresh($x)->name_source, $this->fresh($x)->named_by]);
        $this->assertSame([['counterparty.named', [], $this->reader->id]], $this->events($x), 'Confirming a proposal names the counterparty.');
        $this->nameAs($this->reader, $x, ['name' => 'Alfa a.s.'])->assertForbidden()->assertJsonPath('error.code', 'not_allowed');
        $this->assertSame('Alfa s.r.o.', $this->fresh($x)->name);

        $other = $this->partyDocument($this->invoice, $this->admin);
        $this->counterparties()->sync([$other->id => self::party('company 52714069')], [], [$other->id => [['kind' => 'company', 'value' => '52714069', 'name' => 'Beta']]]);
        $y = (int) $this->holder('company 52714069');
        $this->assertSame('Beta Trading s.r.o.', $this->nameAs($this->reader, $y, ['name' => 'Beta Trading s.r.o.'])->assertOk()->json('data.name'), 'A user corrects a proposal.');
        $this->assertSame([['counterparty.named', [], $this->reader->id]], $this->events($y));
        $this->nameAs($this->admin, $y, ['name' => 'Beta Trading a.s.'])->assertOk();
        $this->assertSame(['counterparty.named', 'counterparty.renamed'], array_column($this->events($y), 0));
    }
}
