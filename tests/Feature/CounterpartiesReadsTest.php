<?php

namespace Tests\Feature;

use App\Documents\CounterpartyException;
use App\Documents\DocumentAccess;
use App\Models\Counterparty;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 22, part A2: what App\Documents\Counterparties shows (service level; the routes come with parts A5–A7). A
 * user sees a counterparty only with a document the user finds in lists (DocumentAccess::listedFor) of a type with the
 * switch on, and every count comes from those documents only (6b); the administrator sees every counterparty that is
 * not merged, also without documents; a merged id leads to its target only when the user sees the target. The register
 * searches names in the full text (FULLTEXT changes count only after a commit, hence committed data) and identifiers
 * exactly; it is empty without Naše firma. A page of the list reads its counterparties in two queries.
 */
class CounterpartiesReadsTest extends TestCase
{
    use BuildsCounterparties, CommitsFulltextData;

    private User $admin;

    private DocumentType $invoice;

    private DocumentType $order;

    private DocumentType $contract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->partyType('Faktura');
        $this->order = $this->partyType('Objednávka');
        $this->contract = $this->partyType('Smlouva');
        $this->ours();
    }

    private function document(DocumentType $type, ?User $owner = null): Document
    {
        return $this->partyDocument($type, $owner ?? $this->admin);
    }

    private function named(int $id, string $name): void
    {
        $this->counterparties()->name($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($id), $name);
    }

    /**
     * The ids of a page of the register, with the number of documents.
     *
     * @return array<int, int>
     */
    private function register(User $user, ?string $q = null, bool $withoutDocuments = false, int $perPage = 25, int $page = 1): array
    {
        $found = [];
        foreach ($this->counterparties()->listFor($user, $q, $perPage, $withoutDocuments, $page)->items() as $row) {
            $found[$row['id']] = $row['documents_count'];
        }

        return $found;
    }

    /**
     * X has two invoices and an order, Y only an order, Z only a contract, whose type is switched off after it got its
     * counterparties (manual rows stay stored), W comes from a remembered name without documents.
     *
     * @return array{x: int, y: int, z: int, w: int}
     */
    private function world(): array
    {
        $x = $this->counterpartyOn($this->document($this->invoice), 'company 41862739', 'vat CZ41862739');
        $this->counterparties()->sync([$this->document($this->invoice)->id => self::party('company 41862739'), $this->document($this->order)->id => self::party('vat CZ41862739')]);
        $y = $this->counterpartyOn($this->document($this->order), 'vat GB318407265');
        $z = $this->counterpartyOn($this->document($this->contract), 'company 52714069');
        $chosen = $this->document($this->contract);
        $this->counterparties()->choose($this->requestBy($this->admin), $this->admin, $chosen, [$x]);
        $this->contract->forceFill(['counterparties' => false])->save();
        $w = $this->counterparties()->forName(self::party('company 47290615'));

        return ['x' => $x, 'y' => $y, 'z' => $z, 'w' => $w];
    }

    public function test_a_user_sees_only_counterparties_of_documents_listed_for_them_and_counts_only_those(): void
    {
        ['x' => $x, 'y' => $y, 'z' => $z, 'w' => $w] = $this->world();
        $this->named($y, 'Alfa Joinery Ltd');
        $this->named($x, 'Beta s.r.o.');
        $invoices = $this->userOfTypes($this->invoice);

        $this->assertSame([$x => 2], $this->register($invoices), 'Only the invoices count for a role of invoices.');
        $this->assertSame([$y => 1, $x => 3, $z => 0, $w => 0], $this->register($this->admin), 'By name, unnamed last, then id; a switched-off type counts nothing.');
        $this->assertSame([$z => 0, $w => 0], $this->register($this->admin, withoutDocuments: true));
        try {
            $this->register($invoices, withoutDocuments: true);
            $this->fail('Only the administrator asks for counterparties without documents.');
        } catch (CounterpartyException $e) {
            $this->assertSame(['not_allowed', 403], [$e->errorCode, $e->status]);
        }

        $this->assertSame($x, $this->counterparties()->visibleFor($invoices, $x)?->id);
        foreach ([$y, $z, $w, 999999] as $hidden) {
            $this->assertNull($this->counterparties()->visibleFor($invoices, $hidden), "$hidden is hidden like a missing one.");
        }
        foreach ([$x, $y, $z, $w] as $id) {
            $this->assertSame($id, $this->counterparties()->visibleFor($this->admin, $id)?->id);
        }

        $detail = $this->counterparties()->detailFor($invoices, Counterparty::query()->findOrFail($x));
        $this->assertSame([2, [['document_type' => ['id' => $this->invoice->id, 'name' => 'Faktura', 'color' => $this->invoice->color, 'icon' => $this->invoice->icon], 'count' => 2]], false, false, false],
            [$detail['documents_count'], $detail['by_type'], $detail['can_name'], $detail['can_rename'], $detail['can_manage']]);
        $this->assertSame([['kind' => 'company', 'value' => '41862739', 'by_person' => false], ['kind' => 'vat', 'value' => 'CZ41862739', 'by_person' => false]],
            array_map(fn (array $identifier) => ['kind' => $identifier['kind'], 'value' => $identifier['value'], 'by_person' => $identifier['by_person']], $detail['identifiers']));
        $admin = $this->counterparties()->detailFor($this->admin, Counterparty::query()->findOrFail($x));
        $this->assertSame([3, [$this->invoice->id => 2, $this->order->id => 1], true, true], [$admin['documents_count'], array_column(array_map(fn (array $row) => ['id' => $row['document_type']['id'], 'count' => $row['count']], $admin['by_type']), 'count', 'id'), $admin['can_rename'], $admin['can_manage']]);
        $this->assertTrue($this->counterparties()->detailFor($this->admin, Counterparty::query()->findOrFail($w))['can_name']);
        $this->assertSame(0, $this->counterparties()->detailFor($this->admin, Counterparty::query()->findOrFail($z))['documents_count']);

        $access = app(DocumentAccess::class);
        foreach ([[$invoices, 2], [$this->admin, 3]] as [$user, $count]) {
            $this->assertSame($count, $this->counterparties()->filter($access->listedFor(Document::query(), $user), $user, Counterparty::query()->findOrFail($x))->count(), 'The list with the filter has the count of the page of the counterparty.');
        }

        $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($y), Counterparty::query()->findOrFail($x));
        $this->assertSame($x, $this->counterparties()->visibleFor($invoices, $y)?->id, 'A merged id leads to a visible target.');
        $this->assertSame(2, $this->counterparties()->filter($access->listedFor(Document::query(), $invoices), $invoices, Counterparty::query()->findOrFail($y))->count(), 'The filter of a merged one is the filter of its target.');
        $this->counterparties()->merge($this->requestBy($this->admin), $this->admin, Counterparty::query()->findOrFail($w), Counterparty::query()->findOrFail($z));
        $this->assertNull($this->counterparties()->visibleFor($invoices, $w), 'Not to a hidden one.');
        $this->assertSame($z, $this->counterparties()->visibleFor($this->admin, $w)?->id);
        $this->assertSame([$x => 2], $this->register($invoices), 'The order of Y moved to X and still does not count for a role of invoices.');
        $this->assertSame([$x => 4, $z => 0], $this->register($this->admin), 'The merged ones are gone from the register.');
    }

    public function test_the_page_of_a_counterparty_counts_the_documents_listed_for_the_user_never_those_only_its_author_opens(): void
    {
        $invoices = $this->userOfTypes($this->invoice);
        $x = $this->counterpartyOn($this->document($this->invoice), 'company 41862739');
        $authored = $this->document($this->order, $invoices);
        $this->counterparties()->sync([$authored->id => self::party('company 41862739')]);
        $access = app(DocumentAccess::class);
        $this->assertTrue($access->canView($invoices, $authored), 'The author opens the order the role does not list.');
        $byType = fn (array $detail) => array_column(array_map(fn (array $row) => ['id' => $row['document_type']['id'], 'count' => $row['count']], $detail['by_type']), 'count', 'id');

        $detail = $this->counterparties()->detailFor($invoices, Counterparty::query()->findOrFail($x));
        $this->assertSame([1, [$this->invoice->id => 1]], [$detail['documents_count'], $byType($detail)], 'The count and the types come from DocumentAccess::listedFor (6b), not from what the user may open.');
        $this->assertSame([$x => 1], $this->register($invoices));
        $this->assertSame(1, $this->counterparties()->filter($access->listedFor(Document::query(), $invoices), $invoices, Counterparty::query()->findOrFail($x))->count(), 'The list with the filter has the count of the page.');
        $admin = $this->counterparties()->detailFor($this->admin, Counterparty::query()->findOrFail($x));
        $this->assertSame([2, [$this->invoice->id => 1, $this->order->id => 1]], [$admin['documents_count'], $byType($admin)]);
    }

    public function test_the_register_finds_names_in_the_full_text_and_identifiers_exactly(): void
    {
        $javor = $this->counterpartyOn($this->document($this->invoice), 'company 12345678', 'vat CZ12345678');
        $alej = $this->counterpartyOn($this->document($this->invoice), 'vat GB123456789');
        $rybnik = $this->counterpartyOn($this->document($this->invoice), 'company 123456789');
        $unnamed = $this->counterpartyOn($this->document($this->order), 'vat DE274961538');
        $dicOnly = $this->counterpartyOn($this->document($this->order), 'vat CZ63195728');
        $this->named($javor, 'Truhlářství Javor s.r.o.');
        $this->named($alej, 'Javorová alej a.s.');
        $this->named($rybnik, 'Elektro Rybník');
        $invoices = $this->userOfTypes($this->invoice);

        $this->assertSame([$alej, $javor], array_keys($this->register($this->admin, 'javor')), 'Every word is a prefix.');
        $this->assertSame([$alej, $javor], array_keys($this->register($this->admin, 'Jav')));
        $this->assertSame([$javor], array_keys($this->register($this->admin, 'truhlářství javor')), 'Every word must match.');
        $this->assertSame([], $this->register($this->admin, 'Rybníkář'));
        foreach ([['123 45 678', $javor], ['12345678', $javor], ['cz 123 456 78', $javor], ['gb 123 4567 89', $alej], ['12-3456789', $rybnik], ['123456789', $rybnik], ['de274961538', $unnamed], ['631 95 728', $dicOnly]] as [$q, $id]) {
            $this->assertSame([$id], array_keys($this->register($this->admin, $q)), "$q is an identifier.");
        }
        $this->assertSame([], $this->register($this->admin, '87654321'), 'An identifier nobody holds finds nothing.');
        $this->assertSame([], $this->register($invoices, 'de274961538'), 'A user finds only visible counterparties.');
        foreach (['a', 'ab', 'the', ' – '] as $q) {
            try {
                $this->register($this->admin, $q);
                $this->fail("$q has no word the full text keeps.");
            } catch (CounterpartyException $e) {
                $this->assertSame(['query_too_short', 422], [$e->errorCode, $e->status]);
            }
        }

        $this->assertSame([$rybnik, $alej, $javor, $unnamed, $dicOnly], array_keys($this->register($this->admin, '')));
        $page = $this->counterparties()->listFor($this->admin, null, 3, false, 2);
        $this->assertSame([5, 3, 2, [$unnamed, $dicOnly]], [$page->total(), $page->perPage(), $page->currentPage(), array_column($page->items(), 'id')]);
        $this->assertSame(['id' => $javor, 'name' => 'Truhlářství Javor s.r.o.', 'name_proposed' => false, 'identifiers' => [['kind' => 'company', 'value' => '12345678'], ['kind' => 'vat', 'value' => 'CZ12345678']], 'documents_count' => 1],
            $this->counterparties()->listFor($this->admin, 'truhlářství', 25)->items()[0]);
        $this->assertSame(50, $this->counterparties()->listFor($this->admin, null, 500)->perPage(), 'At most 50 on a page.');
    }

    public function test_the_register_is_empty_without_our_company_and_unavailable_without_a_type_with_the_switch(): void
    {
        $id = $this->counterpartyOn($this->document($this->invoice), 'company 41862739');
        $this->assertTrue($this->counterparties()->available());
        $this->assertFalse($this->counterparties()->ourCompanyMissing());

        $this->noOurs();
        $this->assertTrue($this->counterparties()->ourCompanyMissing());
        $this->assertFalse($this->counterparties()->available());
        $page = $this->counterparties()->listFor($this->admin, 'x', 25);
        $this->assertSame([0, []], [$page->total(), $page->items()], 'Empty, whatever the query.');
        $this->assertSame($id, $this->counterparties()->visibleFor($this->admin, $id)?->id);

        $this->ours();
        DocumentType::query()->update(['counterparties' => false]);
        $this->assertFalse($this->counterparties()->available());
        $this->assertSame([$id => 0], $this->register($this->admin), 'Without a type with the switch nothing counts.');
    }

    public function test_the_counterparties_of_a_page_of_the_list_come_in_two_queries(): void
    {
        $invoice = $this->document($this->invoice);
        $order = $this->document($this->order);
        $contract = $this->document($this->contract);
        $plain = $this->document($this->invoice);
        $this->counterparties()->sync([
            $invoice->id => self::party('vat CZ41862739', 'company 41862739', 'vat GB318407265'),
            $order->id => self::party('vat GB318407265'),
            $contract->id => self::party('company 52714069'),
        ]);
        $czech = (int) $this->holder('company 41862739');
        $british = (int) $this->holder('vat GB318407265');
        $this->named($british, 'Harrowgate Joinery Ltd');
        $this->contract->forceFill(['counterparties' => false])->save();
        $ids = [$invoice->id, $order->id, $contract->id, $plain->id];
        $invoices = $this->userOfTypes($this->invoice);

        $this->assertSame([
            $invoice->id => [
                ['id' => $british, 'name' => 'Harrowgate Joinery Ltd', 'name_proposed' => false, 'identifier' => ['kind' => 'vat', 'value' => 'GB318407265'], 'source' => 'auto'],
                ['id' => $czech, 'name' => null, 'name_proposed' => false, 'identifier' => ['kind' => 'company', 'value' => '41862739'], 'source' => 'auto'],
            ],
            $order->id => [['id' => $british, 'name' => 'Harrowgate Joinery Ltd', 'name_proposed' => false, 'identifier' => ['kind' => 'vat', 'value' => 'GB318407265'], 'source' => 'auto']],
            $contract->id => [],
            $plain->id => [],
        ], $this->counterparties()->forDocuments($this->admin, $ids), 'By name, unnamed last; the first identifier with company identifiers first; nothing of a switched-off type.');
        $this->assertSame([$invoice->id => 2, $order->id => 0, $contract->id => 0, $plain->id => 0], array_map('count', $this->counterparties()->forDocuments($invoices, $ids)), 'Only documents the user finds in lists.');

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $this->counterparties()->forDocuments($invoices, $ids);
        $this->assertSame(2, $queries, 'The rows with the names, then the identifiers.');
        $this->assertSame([], $this->counterparties()->forDocuments($invoices, []));
    }

    public function test_the_counterparties_of_a_document_and_their_state(): void
    {
        $participant = $this->userOfTypes($this->invoice);
        $invoice = $this->document($this->invoice, $participant);
        $authored = $this->document($this->order, $participant);
        $contract = $this->document($this->contract);
        $this->contract->forceFill(['counterparties' => false])->save();
        $state = fn (Document $document, ?User $user = null) => $this->counterparties()->ofDocument($user ?? $this->admin, $document);

        $this->assertSame(['state' => 'off', 'counterparties' => [], 'set_by' => null, 'set_at' => null], $state($contract));
        $this->assertSame('pending', $state($invoice)['state'], 'Not computed yet.');
        DB::table('documents')->where('id', $invoice->id)->update(['counterparties_refreshed_at' => now()]);
        $this->assertSame('none', $state($invoice)['state']);

        $this->counterparties()->sync([$invoice->id => self::party('company 41862739', 'vat CZ41862739'), $authored->id => self::party('vat GB318407265')]);
        $czech = (int) $this->holder('company 41862739');
        $british = (int) $this->holder('vat GB318407265');
        $this->assertSame(['state' => 'auto', 'counterparties' => [['id' => $czech, 'name' => null, 'name_proposed' => false, 'identifiers' => [['kind' => 'company', 'value' => '41862739'], ['kind' => 'vat', 'value' => 'CZ41862739']], 'visible' => true]], 'set_by' => null, 'set_at' => null], $state($invoice, $participant));
        $this->assertSame([['id' => $british, 'name' => null, 'name_proposed' => false, 'identifiers' => [['kind' => 'vat', 'value' => 'GB318407265']], 'visible' => false]], $state($authored, $participant)['counterparties'], 'An author of an order the role does not list sees the name, never the page.');

        $this->counterparties()->choose($this->requestBy($this->admin), $this->admin, $invoice, [$british, $czech]);
        $manual = $this->counterparties()->ofDocument($participant, $invoice);
        $this->assertSame(['manual', [$czech, $british], [true, true], ['id' => $this->admin->id, 'name' => $this->admin->name]], [$manual['state'], array_column($manual['counterparties'], 'id'), array_column($manual['counterparties'], 'visible'), $manual['set_by']], 'A manual row on a listed document makes the counterparty visible.');
        $this->assertIsString($manual['set_at']);

        $this->noOurs();
        $this->assertSame('our_company_missing', $state($invoice)['state']);
    }

    public function test_the_identifiers_of_a_manual_choice_are_those_of_the_chosen_counterparties(): void
    {
        $chosen = $this->document($this->invoice);
        $automatic = $this->document($this->invoice);
        $this->counterparties()->sync([$automatic->id => self::party('company 52714069')]);
        $czech = $this->counterpartyOn($this->document($this->invoice), 'vat CZ41862739', 'company 41862739');
        $british = $this->counterpartyOn($this->document($this->invoice), 'vat GB318407265');
        $this->counterparties()->choose($this->requestBy($this->admin), $this->admin, $chosen, [$british, $czech]);

        $this->assertSame([$chosen->id => [['kind' => 'company', 'value' => '41862739'], ['kind' => 'vat', 'value' => 'CZ41862739'], ['kind' => 'vat', 'value' => 'GB318407265']]],
            $this->counterparties()->manualIdentifiers([$chosen->id, $automatic->id]), 'Company identifiers first, each once; a document without a manual choice is not there.');
        $this->assertSame([], $this->counterparties()->manualIdentifiers([]));

        $this->invoice->forceFill(['counterparties' => false])->save();
        $this->assertSame([], $this->counterparties()->manualIdentifiers([$chosen->id]), 'A manual choice of a switched-off type is not read.');
    }
}
