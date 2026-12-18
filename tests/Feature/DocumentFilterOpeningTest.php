<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocumentFilterCases;
use Tests\Concerns\CommitsFulltextData;
use Tests\Concerns\DocumentFilterCases;
use Tests\TestCase;

/**
 * Milestone 26, T1, T3 and T4: a filter stored through the API and opened through the ordinary GET /api/documents with
 * its criteria, its sort and the zone of the browser lists the same documents as the list set by hand, for the
 * administrator and for the user of the role with only Faktura, with a searched text, its options and a sort too. A
 * period is stored as its word and moves with the day of the zone; a fixed range does not. The searched texts need
 * committed FULLTEXT data. The clock stands on 30 November 2026, 20:00 UTC: already December in Pacific/Kiritimati.
 */
class DocumentFilterOpeningTest extends TestCase
{
    use BuildsDocumentFilterCases, CommitsFulltextData;

    private const ZONES = ['Europe/Prague', 'Pacific/Kiritimati'];

    private DocumentFilterCases $cases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-30 20:00:00', 'UTC'));
        $this->cases = $this->buildDocumentFilterCases();
        DB::table('documents')->where('id', $this->cases->id('own-old-choice'))->update(['created_at' => '2026-11-30 09:00:00']);
    }

    public function test_a_stored_filter_lists_the_same_documents_as_the_list_set_by_hand(): void
    {
        $c = $this->cases;
        $fields = ['supplier' => ['contains' => 'Netkraj'], 'payment' => ['value' => 'transfer'], 'due_date' => ['period' => 'this_month']];
        $sets = [
            'group with one type and fields' => [['group_id' => $c->oneTypeGroup->id, 'document_type_id' => $c->invoice->id, 'fields' => $fields], null],
            'text with Hledat jen, by relevance, from the search field of a document' => [['q' => 'fakturách Netkraj', 'only_type' => $c->invoice->id, 'context_document' => $c->id('own-current')], null],
            'text with Hledat doslovně, oldest first' => [['q' => 'faktury Netkraj', 'literal' => '1', 'department_id' => $c->department->id], 'created_at'],
            'text with a type word, newest first' => [['q' => 'faktury Netkraj'], '-created_at'],
            'business partner, status and a period' => [['status' => 'draft', 'counterparty_id' => $c->visibleCounterparty, 'created_period' => 'this_month'], null],
            'without a business partner and links' => [['linked' => 'without', 'counterparty_id' => 'none'], null],
        ];

        $listed = [];
        foreach ($c->users() as $who => $user) {
            Sanctum::actingAs($user);
            foreach ($sets as $name => [$criteria, $sort]) {
                $stored = $this->postJson('/api/document-filters', ['name' => mb_substr($name, 0, 60), 'criteria' => $criteria, 'sort' => $sort])->assertCreated();
                $detail = $this->getJson('/api/document-filters/'.$stored->json('data.id'))->assertOk()->assertJsonPath('data.problems', [])->assertJsonPath('data.sort', $sort);
                $this->assertArrayNotHasKey('context_document', (array) $detail->json('data.criteria'));
                foreach (self::ZONES as $zone) {
                    $byHand = $this->listed($user, $criteria, $sort, $zone);
                    $this->assertSame($byHand, $this->listed($user, (array) $detail->json('data.criteria'), $detail->json('data.sort'), $zone), "$name, $who, $zone: the same documents in the same order.");
                    $listed[$name][$who][$zone] = $byHand;
                }
            }
        }

        $this->assertSame([
            'group with one type and fields' => ['own-current', ''],
            'text with Hledat jen, by relevance, from the search field of a document' => ['own-current own-old-choice', 'own-current own-old-choice'],
            'text with Hledat doslovně, oldest first' => ['own-old-choice own-current', 'own-old-choice own-current'],
            'text with a type word, newest first' => ['own-current own-old-choice', 'own-current own-old-choice'],
            'business partner, status and a period' => ['own-current', 'own-current'],
            'without a business partner and links' => ['own-closed-department own-old-choice', 'own-closed-department own-old-choice'],
        ], array_map(fn (array $users) => array_values($users['role']), $listed),
            'The documents of the role in Prague and in Kiritimati.');
    }

    public function test_a_period_moves_with_the_day_of_the_zone_and_a_fixed_range_does_not(): void
    {
        $c = $this->cases;
        Sanctum::actingAs($c->accountant);
        $period = $this->postJson('/api/document-filters', ['name' => 'Tento měsíc', 'criteria' => ['created_period' => 'this_month'], 'tz' => 'Pacific/Kiritimati'])->assertCreated()->json('data.criteria');
        $range = $this->postJson('/api/document-filters', ['name' => 'Listopad', 'criteria' => ['created_from' => '2026-11-01', 'created_to' => '2026-11-30']])->assertCreated()->json('data.criteria');
        $this->assertSame([['created_period' => 'this_month'], ['created_from' => '2026-11-01', 'created_to' => '2026-11-30']], [$period, $range], 'The word is stored, not its days, and no zone.');
        $all = 'own-closed-department own-current own-old-choice';

        $this->assertSame([$all, 'own-closed-department own-current', $all, 'own-old-choice'], [
            $this->listed($c->accountant, (array) $period, null, 'Europe/Prague'), $this->listed($c->accountant, (array) $period, null, 'Pacific/Kiritimati'),
            $this->listed($c->accountant, (array) $range, null, 'Europe/Prague'), $this->listed($c->accountant, (array) $range, null, 'Pacific/Kiritimati'),
        ], 'On 30 November 20:00 UTC: November in Prague, December in Kiritimati.');

        $this->travelTo(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $this->assertSame(['', 'own-closed-department own-current', $all], [
            $this->listed($c->accountant, (array) $period, null, 'Europe/Prague'), $this->listed($c->accountant, (array) $period, null, 'Pacific/Kiritimati'),
            $this->listed($c->accountant, (array) $range, null, 'Europe/Prague'),
        ], 'On 1 December 12:00 UTC this month is December in Prague too (no document yet) and still in Kiritimati; the fixed range still lists November.');
    }

    /**
     * The documents of GET /api/documents for the user with the criteria, the sort (by relevance or the default without
     * one) and the zone, by case name in the order of the list.
     *
     * @param  array<array-key, mixed>  $criteria
     */
    private function listed(User $user, array $criteria, mixed $sort, string $zone): string
    {
        Sanctum::actingAs($user);

        return $this->cases->caseNames((array) $this->getJson('/api/documents?'.http_build_query([...$criteria, ...(is_string($sort) ? ['sort' => $sort] : []), 'tz' => $zone, 'per_page' => 100]))
            ->assertOk()->json('data.*.id'));
    }
}
