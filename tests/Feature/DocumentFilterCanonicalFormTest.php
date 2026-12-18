<?php

namespace Tests\Feature;

use App\Documents\DocumentListCriteria;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocumentFilterCases;
use Tests\Concerns\CommitsFulltextData;
use Tests\Concerns\DocumentFilterCases;
use Tests\TestCase;

/**
 * Milestone 26, part 0, assumption 3: the canonical form of complex criteria (a group with one type and fields of every
 * data type, a searched text with Hledat jen or Hledat doslovně, a business partner, a merged one, a period and a range
 * of creation) reads back to itself after the array cast stored it, does not depend on the time zone, and the list set
 * by hand and the list of the stored criteria give the same documents with the same tz, for the administrator and the
 * user of the role with only Faktura. The clock stands on 30 November 2026, 20:00 UTC: already December in
 * Pacific/Kiritimati (UTC+14), so a period gives other days there.
 */
class DocumentFilterCanonicalFormTest extends TestCase
{
    use BuildsDocumentFilterCases, CommitsFulltextData;

    private const ZONES = ['Europe/Prague', 'Pacific/Kiritimati'];

    private DocumentFilterCases $cases;

    public function test_stored_criteria_read_back_to_themselves_and_list_the_same_documents_as_the_list_set_by_hand(): void
    {
        $this->travelTo(Carbon::parse('2026-11-30 20:00:00', 'UTC'));
        $c = $this->cases = $this->buildDocumentFilterCases();
        DB::table('documents')->where('id', $c->id('own-old-choice'))->update(['created_at' => '2026-11-30 09:00:00']);
        $fields = ['supplier' => ['contains' => 'Netkraj'], 'payment' => ['value' => 'transfer'], 'amount_due' => ['min' => '1000', 'currency' => 'CZK'],
            'due_date' => ['period' => 'this_month'], 'quantity' => ['max' => '10', 'min' => '']];
        $sets = [
            'group with one type and fields' => ['group_id' => $c->oneTypeGroup->id, 'document_type_id' => $c->invoice->id, 'fields' => $fields],
            'text with Hledat jen' => ['q' => '  fakturách Netkraj ', 'only_type' => $c->invoice->id, 'context_document' => $c->id('own-current')],
            'text with Hledat doslovně in a group' => ['q' => 'faktury Netkraj', 'literal' => '1', 'group_id' => $c->oneTypeGroup->id, 'sort_hint' => 'x'],
            'business partner, status and department' => ['status' => 'draft', 'counterparty_id' => (string) $c->visibleCounterparty, 'department_id' => $c->department->id],
            'merged business partner' => ['counterparty_id' => $c->mergedCounterparty],
            'period of creation' => ['created_period' => 'this_month', 'document_type_id' => $c->invoice->id],
            'range of creation' => ['created_to' => '2026-11-30', 'created_from' => '2026-11-01'],
            'without a business partner and links' => ['linked' => 'without', 'counterparty_id' => 'none'],
            'everything at once' => ['fields' => $fields, 'q' => 'Netkraj', 'only_type' => $c->invoice->id, 'created_period' => 'this_month', 'counterparty_id' => $c->visibleCounterparty,
                'status' => 'draft', 'department_id' => $c->department->id, 'document_type_id' => $c->invoice->id, 'group_id' => $c->oneTypeGroup->id],
        ];

        $listed = [];
        foreach ($sets as $name => $set) {
            foreach ($c->users() as $who => $user) {
                $utc = DocumentListCriteria::fromParams($set, $user)->toParams();
                foreach (self::ZONES as $zone) {
                    $params = DocumentListCriteria::fromParams($set, $user, $zone)->toParams();
                    $stored = self::filterCaseRead(self::filterCaseStored($params));
                    $this->assertSame($utc, $params, "$name, $who, $zone: the canonical form does not depend on the zone.");
                    $this->assertSame($params, $stored, "$name, $who, $zone: the array cast gives back the same strings.");
                    $this->assertSame($params, DocumentListCriteria::fromParams($stored, $user, $zone)->toParams(), "$name, $who, $zone: the stored form reads back to itself.");
                    $byHand = $this->listed($user, $set, $zone);
                    $this->assertSame($byHand, $this->listed($user, $stored, $zone), "$name, $who, $zone: the same documents as the list set by hand.");
                    $listed[$name][$who][$zone] = $byHand;
                }
            }
        }

        $this->assertSame([
            'document_type_id' => (string) $c->invoice->id, 'group_id' => (string) $c->oneTypeGroup->id,
            'fields' => ['due_date' => ['period' => 'this_month'], 'quantity' => ['max' => '10'], 'amount_due' => ['currency' => 'CZK', 'min' => '1000'], 'payment' => ['value' => 'transfer'], 'supplier' => ['contains' => 'Netkraj']],
        ], DocumentListCriteria::fromParams($sets['group with one type and fields'], $c->accountant)->toParams(), 'Every value a string, the fields in the order of the definition, the operators in the order of OPERATORS, empty ones left out.');
        $this->assertSame(['q' => 'fakturách Netkraj', 'only_type' => (string) $c->invoice->id, 'context_document' => (string) $c->id('own-current')], DocumentListCriteria::fromParams($sets['text with Hledat jen'], $c->admin)->toParams(),
            'The text trimmed; context_document stays in the canonical form (a saved filter has to leave it out itself).');
        $this->assertSame(['group_id' => (string) $c->oneTypeGroup->id, 'q' => 'faktury Netkraj', 'literal' => '1'], DocumentListCriteria::fromParams($sets['text with Hledat doslovně in a group'], $c->accountant)->toParams(), 'Unknown keys are dropped.');
        $this->assertSame(['counterparty_id' => (string) $c->mergedCounterparty], DocumentListCriteria::fromParams($sets['merged business partner'], $c->accountant)->toParams(), 'The merged id stays as given, not its target.');
        $this->assertSame([
            'group with one type and fields' => ['own-current', ''],
            'text with Hledat jen' => ['own-current own-old-choice', 'own-current own-old-choice'],
            'text with Hledat doslovně in a group' => ['own-current own-old-choice own-closed-department', 'own-current own-old-choice own-closed-department'],
            'business partner, status and department' => ['own-current', 'own-current'],
            'merged business partner' => ['own-current', 'own-current'],
            'period of creation' => ['own-current own-old-choice own-closed-department', 'own-current own-closed-department'],
            'range of creation' => ['own-current own-old-choice own-closed-department', 'own-old-choice'],
            'without a business partner and links' => ['own-old-choice own-closed-department', 'own-old-choice own-closed-department'],
            'everything at once' => ['own-current', ''],
        ], array_map(fn (array $users) => array_values($users['role']), $listed), 'The documents of the role in Prague and in Kiritimati: the period and the date field give other days.');
        $this->assertSame(['own-current admin-invoice', 'own-current admin-invoice'], array_map(fn (string $zone) => $this->listed($c->admin, $sets['merged business partner'], $zone), self::ZONES),
            'The administrator gets the target with every document of it.');
    }

    /**
     * The documents of GET /api/documents for the user with the parameters and the zone, by case name.
     *
     * @param  array<array-key, mixed>  $params
     */
    private function listed(User $user, array $params, string $zone): string
    {
        Sanctum::actingAs($user);

        return $this->cases->caseNames((array) $this->getJson('/api/documents?'.http_build_query([...$params, 'tz' => $zone, 'per_page' => 100, 'sort' => 'id']))->assertOk()->json('data.*.id'));
    }
}
