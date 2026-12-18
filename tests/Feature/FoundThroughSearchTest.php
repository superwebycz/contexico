<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use App\Search\LinkedSearch;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 19, part A2: Nalezeno přes souvislost — with a type filter (chip or form) and a rest of the query, the
 * documents of that type that are not direct hits but have an active link (one step) to a document of another type
 * that the rest finds; filters of the request, limits, and a hidden document (by its type or as another user's
 * document) that reads exactly like a missing one, checked by DocumentLinks itself on both sides.
 */
class FoundThroughSearchTest extends TestCase
{
    use BuildsLinks, CommitsFulltextData;

    private User $admin;

    private DocumentType $invoice;

    private DocumentType $order;

    private DocumentType $contract;

    /**
     * @var array<string, Document>
     */
    private array $docs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->invoice = $this->linkType('Faktura', 'fa');
        $this->order = $this->linkType('Objednávka', 'obj');
        $this->contract = $this->linkType('Smlouva', 'sml');
        $this->configureLinking($this->invoice, words: ['faktura', 'faktury', 'invoice', 'invoices']);
        $this->configureLinking($this->order, words: ['objednávka', 'objednávky', 'order', 'orders']);
        $this->configureLinking($this->contract, words: ['smlouva', 'smlouvy', 'contract', 'contracts']);

        foreach ([
            'sml-kappa' => [$this->contract, 'Kupní smlouva Kappa', 'SML-2026-2001'],
            'obj-kappa' => [$this->order, 'Objednávka Kappa kancelářské židle', 'OBJ-2026-2001'],
            'sml-direct' => [$this->contract, 'Smlouva na kancelářské židle', 'SML-2026-2002'],
            'obj-direct' => [$this->order, 'Objednávka židle k přímé smlouvě', 'OBJ-2026-2002'],
            'sml-two-steps' => [$this->contract, 'Smlouva Lambda', 'SML-2026-2003'],
            'fv-lambda' => [$this->invoice, 'Faktura Lambda', 'FV-2026-2003'],
            'sml-removed' => [$this->contract, 'Smlouva s odebranou vazbou', 'SML-2026-2004'],
            'sml-contract' => [$this->contract, 'Smlouva Sigma', 'SML-2026-2005'],
        ] as $key => [$type, $name, $number]) {
            $this->docs[$key] = $this->linkDocument($this->admin, $type, $name);
            $this->ownNumber($this->docs[$key], $number);
        }
        $this->link('sml-kappa', 'obj-kappa');
        $this->link('sml-direct', 'obj-direct');
        $this->link('sml-two-steps', 'fv-lambda');
        $this->link('fv-lambda', 'obj-kappa');
        $this->link('sml-removed', 'obj-kappa', removed: true);
        $this->link('sml-contract', 'sml-direct');
    }

    private function link(string $first, string $second, bool $removed = false): void
    {
        [$from, $to] = [$this->docs[$first]->id, $this->docs[$second]->id];
        [$a, $b] = DocumentLink::pair($from, $to);
        DocumentLink::query()->create(['document_a_id' => $a, 'document_b_id' => $b, 'direction' => DocumentLink::directionFrom($from, $to), 'origin' => DocumentLink::ORIGIN_MANUAL,
            'created_by' => $this->admin->id, 'removed_at' => $removed ? now() : null]);
    }

    /**
     * @param  array<string, string|int>  $params
     * @return array<string, mixed>
     */
    private function search(array $params): array
    {
        return $this->getJson('/api/search?'.http_build_query($params))->assertOk()->json();
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<int, list<int>>
     */
    private static function through(array $response): array
    {
        $found = [];
        foreach ($response['found_through'] as $row) {
            $via = array_map('intval', array_column($row['through'], 'id'));
            sort($via);
            $found[(int) $row['id']] = $via;
        }
        ksort($found);

        return $found;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(string $key, string $number): array
    {
        $document = $this->docs[$key]->refresh()->load('type');

        return ['id' => $document->id, 'name' => $document->name, 'status' => $document->status, 'own_number' => $number,
            'document_type' => ['id' => $document->type->id, 'name' => $document->type->name, 'color' => $document->type->color, 'icon' => $document->type->icon]];
    }

    public function test_a_document_of_the_type_is_found_through_one_active_link_to_another_type_with_the_text(): void
    {
        Sanctum::actingAs($this->admin);

        $chip = $this->search(['q' => 'smlouvy kancelářské židle', 'type_words' => 1]);
        $this->assertSame([$this->docs['sml-direct']->id], array_column($chip['data'], 'id'));
        $this->assertSame([[...$this->summary('sml-kappa', 'SML-2026-2001'), 'through' => [$this->summary('obj-kappa', 'OBJ-2026-2001')]]], $chip['found_through'],
            'Not the direct hit, not two steps away (through the invoice), not through a removed link, not through a contract.');

        $form = $this->search(['q' => 'kancelářské židle', 'document_type_id' => $this->contract->id, 'type_words' => 1]);
        $this->assertSame($chip['found_through'], $form['found_through'], 'A type chosen in the form is a type filter too.');
        $this->assertSame($chip['found_through'], $this->search(['q' => 'kancelářské židle', 'document_type_id' => $this->contract->id, 'type_words' => 1, 'literal' => 1])['found_through']);

        $this->assertSame([$this->docs['fv-lambda']->id], array_keys(self::through($this->search(['q' => 'faktury kancelářské židle', 'type_words' => 1]))), 'An invoice through the order.');
    }

    public function test_nothing_is_found_through_links_without_a_type_filter_without_a_rest_or_without_the_parameter(): void
    {
        Sanctum::actingAs($this->admin);

        foreach ([
            ['q' => 'kancelářské židle', 'type_words' => 1],
            ['q' => 'smlouvy', 'type_words' => 1],
            ['q' => 'smlouvy kancelářské židle'],
            ['q' => 'kancelářské židle', 'document_type_id' => $this->contract->id],
            ['q' => 'smlouvy kancelářské židle', 'type_words' => 1, 'literal' => 1],
            ['q' => 'smlouva k objednávce OBJ-2026-2001 židle', 'type_words' => 1],
        ] as $params) {
            $this->assertSame([], $this->search($params)['found_through'], (string) json_encode($params, JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_the_department_and_the_status_of_the_request_apply_to_the_documents_found(): void
    {
        $approved = $this->linkDocument($this->admin, $this->contract, 'Smlouva Kappa schválená', status: 'approved');
        [$a, $b] = DocumentLink::pair($approved->id, $this->docs['obj-kappa']->id);
        DocumentLink::query()->create(['document_a_id' => $a, 'document_b_id' => $b, 'origin' => DocumentLink::ORIGIN_MANUAL, 'created_by' => $this->admin->id]);
        $elsewhere = Department::factory()->create(['name' => 'Obchod']);
        $this->docs['obj-kappa']->forceFill(['department_id' => $elsewhere->id])->save();
        Sanctum::actingAs($this->admin);

        $all = self::through($this->search(['q' => 'smlouvy kancelářské židle', 'type_words' => 1]));
        $this->assertSame([$this->docs['sml-kappa']->id, $approved->id], array_keys($all));
        $this->assertSame([$approved->id], array_keys(self::through($this->search(['q' => 'smlouvy kancelářské židle', 'type_words' => 1, 'status' => 'approved']))));
        $department = (int) $this->docs['sml-kappa']->department_id;
        $this->assertSame([$this->docs['sml-kappa']->id, $approved->id], array_keys(self::through($this->search(['q' => 'smlouvy kancelářské židle', 'type_words' => 1, 'department_id' => $department]))),
            'The order in another department still leads to them.');
        $this->assertSame([], self::through($this->search(['q' => 'smlouvy kancelářské židle', 'type_words' => 1, 'department_id' => $elsewhere->id])));
    }

    public function test_at_most_twenty_documents_through_the_best_hundred_documents_of_other_types(): void
    {
        $now = now();
        $department = (int) $this->docs['obj-kappa']->department_id;
        DB::table('documents')->insert(array_map(fn (int $i) => ['document_type_id' => $this->order->id, 'type_version' => $this->order->version, 'department_id' => $department, 'status' => 'draft', 'metadata' => '{}',
            'name' => 'Objednávka Omega kancelářské židle', 'created_by' => $this->admin->id, 'created_at' => $now, 'updated_at' => $now], range(1, LinkedSearch::MERGED + 1)));
        $orders = array_values(array_map('intval', DB::table('documents')->where('name', 'Objednávka Omega kancelářské židle')->orderBy('id')->pluck('id')->all()));
        $last = $this->linkDocument($this->admin, $this->contract, 'Smlouva Ypsilon u poslední objednávky');
        $pairs = [[$last->id, $orders[0]]];
        foreach (range(1, LinkedSearch::THROUGH + 4) as $i) {
            $pairs[] = [$this->linkDocument($this->admin, $this->contract, sprintf('Smlouva Ypsilon %02d', $i))->id, $orders[count($orders) - 1]];
        }
        foreach ($pairs as [$from, $to]) {
            [$a, $b] = DocumentLink::pair($from, $to);
            DocumentLink::query()->create(['document_a_id' => $a, 'document_b_id' => $b, 'origin' => DocumentLink::ORIGIN_MANUAL, 'created_by' => $this->admin->id]);
        }
        Sanctum::actingAs($this->admin);

        $found = array_keys(self::through($this->search(['q' => 'smlouvy Omega', 'type_words' => 1])));
        $this->assertCount(LinkedSearch::THROUGH, $found);
        $this->assertNotContains($last->id, $found);

        DocumentLink::query()->where(fn ($q) => $q->whereIn('document_a_id', $orders)->orWhereIn('document_b_id', $orders))->whereNotIn('document_a_id', [$last->id])->whereNotIn('document_b_id', [$last->id])->delete();
        $this->assertSame([], self::through($this->search(['q' => 'smlouvy Omega', 'type_words' => 1])), 'Its order is the 101st hit of the other types (the oldest of equal ones).');
        DB::table('documents')->where('id', $orders[50])->update(['name' => 'Objednávka jiná']);
        $this->assertSame([$last->id => [$orders[0]]], self::through($this->search(['q' => 'smlouvy Omega', 'type_words' => 1])), 'With one hit fewer it is the 100th.');
    }

    public function test_a_hidden_document_on_either_side_reads_exactly_like_a_missing_one(): void
    {
        $role = Role::query()->create(['name' => 'Jen smlouvy', 'name_key' => 'jen smlouvy']);
        $role->documentTypes()->sync([$this->contract->id]);
        $user = User::factory()->create(['role_id' => $role->id]);
        Sanctum::actingAs($user);

        $hidden = $this->search(['q' => 'smlouvy kancelářské židle', 'type_words' => 1]);
        $this->assertSame([], $hidden['found_through'], 'A hidden order with the text adds no contract.');
        $this->docs['obj-kappa']->forceFill(['name' => 'Objednávka Kappa bez předmětu'])->save();
        $missing = $this->search(['q' => 'smlouvy kancelářské židle', 'type_words' => 1]);
        unset($hidden['links'], $hidden['meta']['links'], $missing['links'], $missing['meta']['links']);
        $this->assertSame($missing, $hidden);

        $orders = Role::query()->create(['name' => 'Jen objednávky', 'name_key' => 'jen objednavky']);
        $orders->documentTypes()->sync([$this->order->id]);
        $this->docs['obj-kappa']->forceFill(['name' => 'Objednávka Kappa kancelářské židle'])->save();
        Sanctum::actingAs(User::factory()->create(['role_id' => $orders->id]));
        $withType = $this->search(['q' => 'kancelářské židle', 'document_type_id' => $this->contract->id, 'type_words' => 1]);
        $withoutType = $this->search(['q' => 'kancelářské židle', 'document_type_id' => 999999, 'type_words' => 1]);
        $this->assertSame([], $withType['found_through'], 'A hidden contract is never listed.');
        unset($withType['links'], $withType['meta']['links'], $withoutType['links'], $withoutType['meta']['links']);
        $this->assertSame($withoutType, $withType);
    }

    public function test_another_users_document_hidden_without_a_type_restriction_leads_to_nothing_and_the_service_checks_it_itself(): void
    {
        $role = Role::query()->create(['name' => 'Jen vlastní', 'name_key' => 'jen vlastni', 'all_types' => true, 'sees_all_documents' => false]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $own = $this->linkDocument($user, $this->contract, 'Smlouva Ómikron vlastní');
        $this->ownNumber($own, 'SML-2026-2009');
        $mine = $this->linkDocument($user, $this->order, 'Objednávka Ómikron vlastní');
        foreach ([$this->docs['obj-kappa'], $mine] as $order) {
            [$a, $b] = DocumentLink::pair($own->id, $order->id);
            DocumentLink::query()->create(['document_a_id' => $a, 'document_b_id' => $b, 'origin' => DocumentLink::ORIGIN_MANUAL, 'created_by' => $this->admin->id]);
        }

        $links = app(DocumentLinks::class);
        $none = fn (array $ids): array => [];
        $this->assertSame([], $links->foundThrough($user, [$this->docs['obj-kappa']->id], [$this->contract->id], null, null, $none, LinkedSearch::THROUGH),
            "Another user's draft is not a document to be found through, even when the caller passes it.");
        $this->assertSame([$own->id], array_column($links->foundThrough($user, [$mine->id], [$this->contract->id], null, null, $none, LinkedSearch::THROUGH), 'id'));

        Sanctum::actingAs($user);
        $hidden = $this->search(['q' => 'smlouvy kancelářské židle', 'type_words' => 1]);
        $this->assertSame([], $hidden['found_through'], "Another user's order with the text adds no contract.");
        $this->docs['obj-kappa']->forceFill(['name' => 'Objednávka Kappa bez předmětu'])->save();
        $missing = $this->search(['q' => 'smlouvy kancelářské židle', 'type_words' => 1]);
        unset($hidden['links'], $hidden['meta']['links'], $missing['links'], $missing['meta']['links']);
        $this->assertSame($missing, $hidden);

        $mine->forceFill(['name' => 'Objednávka Ómikron vlastní kancelářské židle'])->save();
        $this->assertSame([$own->id => [$mine->id]], self::through($this->search(['q' => 'smlouvy kancelářské židle', 'type_words' => 1])), 'Through an own order it is found.');
    }
}
