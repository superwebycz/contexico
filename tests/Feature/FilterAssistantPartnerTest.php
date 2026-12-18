<?php

namespace Tests\Feature;

use App\Enums\ModuleStatus;
use App\Models\Counterparty;
use App\Models\DocumentType;
use App\Models\Module;
use App\Models\User;
use App\Modules\SettingsSchema;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 23, part C2 (U12): the name of a business partner from the answer of the filter assistant is looked up by the
 * core in the register with the visibility of the user (full text over committed names, identifiers exactly) — found,
 * several (the first five, more when there are more), none (also for a name the register refuses) or unavailable. A
 * hidden partner answers exactly like an unknown name, a candidate carries only its id, name and first identifier, and
 * the model never gets the register.
 */
class FilterAssistantPartnerTest extends TestCase
{
    use BuildsCounterparties, CommitsFulltextData;

    /**
     * @var array<string, mixed>
     */
    private array $filters = [];

    /**
     * @var list<string>
     */
    private array $sent = [];

    private User $admin;

    private DocumentType $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.modules.enabled' => true, 'contexico.modules.allow_private_network' => true, 'contexico.documents.filter_assistant_per_minute' => 100]);
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->partyType('Faktura');
        $this->ours();
        $fields = SettingsSchema::parse([['key' => 'filter_assistant', 'label' => 'Asistent filtrů', 'type' => 'boolean', 'default' => false]])['fields'];
        (new Module)->forceFill(['slug' => 'ai-asistent', 'name' => 'AI asistent', 'status' => ModuleStatus::Active,
            'manifest' => ['settings' => $fields, 'setting_groups' => [], 'capabilities' => [['key' => 'filter_assistant', 'setting' => 'filter_assistant']]],
            'webhook_url' => 'http://127.0.0.1:9311/webhook', 'webhook_secret' => 'whsec_asistent-filtru', 'settings' => ['filter_assistant' => true]])->save();
        Http::fake(function (ClientRequest $request, array $options) {
            $this->sent[] = $request->body();
            $body = (string) json_encode(['status' => 'ok', 'filters' => $this->filters, 'dropped' => 0]);
            $options['sink']->write($body);

            return Http::response($body);
        });
    }

    /**
     * A named business partner with one invoice of the owner.
     */
    private function partner(string $name, string $identifier, ?User $owner = null): int
    {
        $id = $this->counterpartyOn($this->partyDocument($this->invoice, $owner ?? $this->admin), $identifier);
        $this->counterparties()->name($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($id), $name);

        return $id;
    }

    /**
     * The data of the answer of the core to a proposal naming the partner.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function propose(User $user, ?string $partner, array $filters = []): array
    {
        $this->filters = ['partner' => $partner, ...$filters];
        Sanctum::actingAs($user);

        return (array) $this->postJson('/api/documents/filter-assistant', ['question' => 'faktury od '.$partner])->assertOk()->json('data');
    }

    public function test_a_name_finds_one_several_or_no_business_partner_of_the_register(): void
    {
        $netkraj = $this->partner('Netkraj Studio s.r.o.', 'company 41862739');
        $alfa = [];
        foreach (range(1, 7) as $i) {
            $alfa[] = $this->partner("Alfa Stavby $i s.r.o.", 'company '.(52714060 + $i));
        }
        $beta = [$this->partner('Beta Joinery Ltd', 'vat GB318407265'), $this->partner('Beta Joinery Group', 'company 47290615')];

        $this->assertSame([
            'params' => ['document_type_id' => (string) $this->invoice->id, 'counterparty_id' => (string) $netkraj],
            'partner' => ['query' => 'Netkraj', 'state' => 'found', 'more' => false, 'candidates' => [['id' => $netkraj, 'name' => 'Netkraj Studio s.r.o.', 'identifier' => ['kind' => 'company', 'value' => '41862739']]]],
            'dropped' => 0,
            'module' => ['slug' => 'ai-asistent', 'name' => 'AI asistent'],
        ], $this->propose($this->admin, 'Netkraj', ['document_type_id' => $this->invoice->id]), 'One partner: its filter.');

        $several = $this->propose($this->admin, 'Alfa Stavby');
        $this->assertSame([], $several['params'], 'Several partners: a choice, no filter.');
        $this->assertSame(['query' => 'Alfa Stavby', 'state' => 'several', 'more' => true], Arr::except($several['partner'], 'candidates'));
        $this->assertSame(array_slice($alfa, 0, 5), array_column($several['partner']['candidates'], 'id'), 'The first five by name.');
        foreach ($several['partner']['candidates'] as $candidate) {
            $this->assertSame(['id', 'name', 'identifier'], array_keys($candidate), 'Only id, name and the first identifier; no documents_count.');
        }
        $two = $this->propose($this->admin, 'Beta Joinery');
        $this->assertSame(['state' => 'several', 'more' => false], Arr::only($two['partner'], ['state', 'more']));
        $this->assertEqualsCanonicalizing($beta, array_column($two['partner']['candidates'], 'id'));

        $this->assertSame(['state' => 'found', 'id' => $netkraj], ['state' => $this->propose($this->admin, '41862739')['partner']['state'], 'id' => $this->propose($this->admin, '41862739')['partner']['candidates'][0]['id']], 'An IČO is searched as an identifier.');
        foreach (['Neexistující Firma', 'AB', 'A', 'the', '???'] as $name) {
            $this->assertSame(['query' => $name, 'state' => 'none', 'more' => false, 'candidates' => []], $this->propose($this->admin, $name)['partner'], "$name: none, never 422 or 500.");
        }
        $this->assertSame(['query' => str_repeat('n', 100), 'state' => 'none', 'more' => false, 'candidates' => []], $this->propose($this->admin, str_repeat('n', 150))['partner'], 'A long name is cut like a search of the register.');
        $this->assertNull($this->propose($this->admin, null)['partner']);
        $this->assertSame(1, $this->propose($this->admin, null, ['partner' => ['Netkraj']])['dropped'], 'A partner that is no text is dropped.');

        $answer = $this->propose($this->admin, 'Netkraj', ['without_partner' => true]);
        $this->assertSame(['counterparty_id' => (string) $netkraj], $answer['params']);
        $this->assertSame(1, $answer['dropped'], 'A found partner and "without a partner" contradict each other.');
        $this->assertSame(['counterparty_id' => 'none'], $this->propose($this->admin, null, ['without_partner' => true])['params']);

        $untracked = $this->partyType('Smlouva', false);
        $lost = $this->propose($this->admin, 'Netkraj', ['document_type_id' => $untracked->id]);
        $this->assertSame(['document_type_id' => (string) $untracked->id], $lost['params'], 'The type does not track partners, so the partner falls out.');
        $this->assertSame(['query' => 'Netkraj', 'state' => 'unavailable', 'more' => false, 'candidates' => []], $lost['partner'], 'A partner that fell out is not reported as found.');

        foreach ($this->sent as $body) {
            foreach (['Netkraj Studio', 'Alfa Stavby 6', 'Beta Joinery Ltd', '52714061'] as $register) {
                $this->assertStringNotContainsString($register, $body, 'The model never gets the register.');
            }
        }
    }

    public function test_a_hidden_partner_answers_exactly_like_an_unknown_name(): void
    {
        $contract = $this->partyType('Smlouva');
        $this->counterparties()->name($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($this->counterpartyOn($this->partyDocument($contract, $this->admin), 'company 41862739')), 'Skrytý Partner s.r.o.');
        $visible = $this->partner('Viditelný Partner s.r.o.', 'company 52714069');
        $user = $this->userOfTypes($this->invoice);

        $hidden = $this->propose($user, 'Skrytý Partner');
        $unknown = $this->propose($user, 'Neznámý Partner');
        $this->assertSame(['state' => 'none', 'more' => false, 'candidates' => []], Arr::except($hidden['partner'], 'query'));
        $this->assertSame(Arr::except($unknown, 'partner'), Arr::except($hidden, 'partner'));
        $this->assertSame(Arr::except($unknown['partner'], 'query'), Arr::except($hidden['partner'], 'query'));
        $this->assertSame(Arr::except($this->propose($user, '41862739')['partner'], 'query'), Arr::except($this->propose($user, '99999999')['partner'], 'query'), 'Also by an identifier.');
        $this->assertSame('found', $this->propose($user, 'Viditelný Partner')['partner']['state']);
        $this->assertSame('found', $this->propose($this->admin, 'Skrytý Partner')['partner']['state'], 'The administrator sees it.');
        $this->assertSame(['counterparty_id' => (string) $visible], $this->propose($user, 'Viditelný Partner')['params']);
    }

    public function test_without_naše_firma_business_partners_are_unavailable(): void
    {
        $this->partner('Netkraj Studio s.r.o.', 'company 41862739');
        $this->noOurs();

        $answer = $this->propose($this->admin, 'Netkraj', ['without_partner' => true]);
        $this->assertSame(['query' => 'Netkraj', 'state' => 'unavailable', 'more' => false, 'candidates' => []], $answer['partner']);
        $this->assertSame([], $answer['params']);
        $this->assertSame(1, $answer['dropped'], 'Without partners in use "without a partner" is no filter.');
        $this->assertFalse(json_decode($this->sent[0], true)['catalog']['document_types'][0]['partners'], 'The catalog says partners are not in use.');
    }
}
