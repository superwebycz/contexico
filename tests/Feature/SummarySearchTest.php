<?php

namespace Tests\Feature;

use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\Department;
use App\Models\Module;
use App\Models\Role;
use App\Models\User;
use App\Search\DocumentSearch;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsSearchData;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 15, part A: the summary is a source of its own in the same search query, weighted by
 * SEARCH_SUMMARY_WEIGHT; rights, totals and pages stay in SQL.
 */
class SummarySearchTest extends TestCase
{
    use BuildsDocuments, BuildsSearchData, CommitsFulltextData;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        $this->user = User::factory()->create();
    }

    public function test_a_word_only_in_the_summary_finds_the_document_and_the_snippet_names_the_source(): void
    {
        $document = $this->searchable($this->user, 'Smlouva o dodávkách', 'SM-2026-0007');
        $document->forceFill(['summary' => 'Dodávka granulí pro služební psy krajské policie.'])->save();
        $this->indexedFile($document, 'Kupující odebere 400 kg krmiva měsíčně.');
        $this->searchable($this->user, 'Jiná smlouva', 'SM-2026-0008');

        $hit = $this->search('granulí', [], $this->user)->assertOk()->assertJsonPath('meta.total', 1)->json('data.0');
        $this->assertSame($document->id, $hit['id']);
        $this->assertSame([['source' => 'summary']], $hit['matched_in']);
        $this->assertSame(['granulí'], self::marked($hit['snippet']));

        $this->assertSame([$document->id], $this->ids($this->search('granulí krmiva', [], $this->user)), 'One word in the summary, the other in the attachment.');
        $this->assertSame([$document->id], $this->ids($this->search('"služební psy"', [], $this->user)));
        $this->assertSame([], $this->ids($this->search('"psy krmiva"', [], $this->user)), 'A phrase never spans two sources.');
        $this->actingAs($this->user, 'web')->get('/documents')->assertOk()->assertSee("m.source === 'summary'", false)->assertSee(__('dms.search.in_summary'));
    }

    public function test_the_weight_of_the_summary_changes_the_order(): void
    {
        $inSummary = $this->searchable($this->user, 'Doklad A');
        $inSummary->forceFill(['summary' => 'Objednávka kapradin do zahradnictví.'])->save();
        $inMetadata = $this->searchable($this->user, 'Doklad B', 'kapradin');

        config(['contexico.search.summary_weight' => 20]);
        $this->assertSame([$inSummary->id, $inMetadata->id], $this->ids($this->search('kapradin', [], $this->user)));

        config(['contexico.search.summary_weight' => 0]);
        $this->assertSame([$inMetadata->id, $inSummary->id], $this->ids($this->search('kapradin', [], $this->user)), 'Weight 0 still finds the summary, but ranks it last.');

        config(['contexico.search.summary_weight' => -5]);
        $this->assertSame(0.0, DocumentSearch::summaryWeight(), 'A negative weight counts as 0.');
    }

    public function test_totals_and_pages_count_summary_matches_once(): void
    {
        $ids = [];
        foreach (range(1, 5) as $i) {
            $document = $this->searchable($this->user, "Doklad $i", $i % 2 === 0 ? 'ořešák' : null);
            $document->forceFill(['summary' => $i <= 3 ? 'Výsadba ořešák a lísek.' : null])->save();
            $ids[] = $document->id;
        }

        $first = $this->search('ořešák', ['per_page' => 2, 'page' => 1], $this->user)->assertOk()->assertJsonPath('meta.total', 4)->assertJsonPath('meta.last_page', 2);
        $second = $this->search('ořešák', ['per_page' => 2, 'page' => 2], $this->user)->assertOk()->assertJsonPath('meta.total', 4);
        $found = [...$this->ids($first), ...$this->ids($second)];
        $this->assertEqualsCanonicalizing([$ids[0], $ids[1], $ids[2], $ids[3]], $found, 'Documents 1–4 match (summary, metadata or both), each exactly once.');
        $this->assertSame($ids[1], $this->ids($first)[0], 'Summary and metadata together rank first.');
    }

    public function test_a_summary_match_follows_the_rights_and_never_reveals_an_invisible_document(): void
    {
        $invoice = $this->makeType();
        $contract = $this->makeType();
        $department = Department::factory()->create();
        $referent = Role::query()->create(['name' => 'Referent', 'name_key' => 'referent', 'sees_all_documents' => true]);
        $referent->documentTypes()->sync([$invoice->id]);
        $franta = User::factory()->create(['role_id' => $referent->id]);
        $author = User::factory()->create();

        $allowed = $this->searchable($author, 'Faktura za služby', null, $invoice, $department);
        $allowed->forceFill(['summary' => 'Servis rolbiček zimního stadionu.'])->save();
        $hidden = $this->searchable($author, 'Smlouva o servisu', null, $contract, $department);
        $hidden->forceFill(['summary' => 'Servis rolbiček a tajné podmínky.'])->save();

        $response = $this->search('rolbiček', [], $franta)->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertSame([$allowed->id], $this->ids($response));
        $this->assertStringNotContainsString('tajné', (string) $response->getContent());
        $this->search('tajné', [], $franta)->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('data', []);

        $referent->forceFill(['sees_all_documents' => false])->save();
        $this->search('rolbiček', [], $franta->refresh())->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertEqualsCanonicalizing([$allowed->id, $hidden->id], $this->ids($this->search('rolbiček', [], User::factory()->admin()->create())));
    }

    public function test_the_external_search_finds_summaries_for_its_scope(): void
    {
        $document = $this->searchable($this->user, 'Smlouva');
        $document->forceFill(['summary' => 'Pronájem sněžné frézy.'])->save();
        $module = (new Module)->forceFill(['slug' => 'hledac', 'name' => 'Hledač', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['search:read'], 'granted_events' => [], 'activated_at' => now()]);
        $module->save();
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'hledac', 'token_prefix' => 'ctx_hledac', 'token_hash' => hash('sha256', 'ctx_hledac-token-0123456789abcdefghijklmnopqrstuvwxyz'), 'scopes' => ['search:read']])->save();

        $this->app['auth']->forgetGuards();
        $hit = $this->withHeader('Authorization', 'Bearer ctx_hledac-token-0123456789abcdefghijklmnopqrstuvwxyz')->getJson('/api/ext/v1/search?q=frézy')->assertOk()->json('data.0');
        $this->assertSame([$document->id, [['source' => 'summary']]], [$hit['id'], $hit['matched_in']]);
    }
}
