<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsApprovals;
use Tests\Concerns\BuildsSearchData;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

class SearchVisibilityTest extends TestCase
{
    use BuildsApprovals, BuildsSearchData, CommitsFulltextData;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        $this->setUpApprovals();
        $this->stranger = User::factory()->create();
        $this->onlyOwnDocuments();
        $this->document->forceFill(['name' => 'Tajna smlouva viditelnost', 'search_text' => 'VIS-001'])->save();
        $this->indexedFile($this->document, 'priloha obsahuje utajeneslovo');
    }

    /**
     * @return list<string>
     */
    private static function queries(): array
    {
        return ['tajna', 'viditelnost', 'VIS', '001', 'utajeneslovo', '"tajna smlouva"', 'priloha utajeneslovo', 'smlouva utajeneslovo', 'VIS-001 utajeneslovo', '"tajna smlouva" priloha'];
    }

    public function test_author_and_admin_find_the_document_by_every_source(): void
    {
        foreach ([$this->author, $this->admin] as $user) {
            foreach (self::queries() as $query) {
                $this->assertSame([$this->document->id], $this->ids($this->search($query, [], $user)), "$user->name / $query");
            }
        }
    }

    public function test_words_may_be_split_between_the_name_and_an_attachment(): void
    {
        $this->search('smlouva utajeneslovo', [], $this->author)->assertOk()->assertJsonPath('meta.total', 1);
        $this->search('smlouva utajeneslovo', [], $this->stranger)->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_stranger_finds_nothing_and_the_total_has_no_trace(): void
    {
        $own = $this->searchable($this->stranger, 'Tajna smlouva vlastni');

        foreach (self::queries() as $query) {
            $response = $this->search($query, [], $this->stranger)->assertOk();
            $this->assertNotContains($this->document->id, $this->ids($response), $query);
            $this->assertSame(count($this->ids($response)), $response->json('meta.total'), $query);
        }

        $this->search('tajna', ['per_page' => 1], $this->stranger)->assertJsonPath('meta.total', 1)->assertJsonPath('meta.last_page', 1)->assertJsonPath('data.0.id', $own->id);
        $this->search('tajna', ['department_id' => $this->department->id], $this->stranger)->assertJsonPath('meta.total', 0);
        $this->search('tajna', ['status' => 'draft', 'document_type_id' => $this->document->document_type_id], $this->stranger)->assertJsonPath('meta.total', 0);
    }

    public function test_approver_finds_the_document_only_after_submission_and_keeps_it_as_a_former_approver(): void
    {
        $this->search('utajeneslovo', [], $this->first)->assertJsonPath('meta.total', 0);
        $this->search('utajeneslovo', [], $this->second)->assertJsonPath('meta.total', 0);

        $this->submit();

        $this->assertSame([$this->document->id], $this->ids($this->search('utajeneslovo', [], $this->first)));
        $this->assertSame([$this->document->id], $this->ids($this->search('utajeneslovo', [], $this->second)), 'Approvers of later levels see the document too.');

        $this->actAs($this->first)->postJson('/api/documents/'.$this->document->id.'/approval/steps/'.$this->stepId().'/reject', ['comment' => 'Chybi podpis'])->assertOk();
        $this->makeWorkflow($this->department, [['Novy', [$this->second]]]);
        $this->submit();

        $this->assertSame([$this->document->id], $this->ids($this->search('utajeneslovo', [], $this->first)), 'A former approver keeps the access.');
        $this->assertSame([$this->document->id], $this->ids($this->search('tajna', ['status' => 'in_approval'], $this->first)));
        $this->assertSame([$this->document->id], $this->ids($this->search('tajna', [], $this->author)));
        $this->search('tajna', [], $this->stranger)->assertJsonPath('meta.total', 0);
    }

    public function test_status_filter_follows_the_approval_immediately(): void
    {
        $this->submit();
        $this->approve($this->first);
        $this->approve($this->second, 2);

        $this->assertSame([$this->document->id], $this->ids($this->search('tajna', ['status' => 'approved'], $this->author)));
        $this->search('tajna', ['status' => 'draft'], $this->author)->assertJsonPath('meta.total', 0);
        $this->assertSame([$this->document->id], $this->ids($this->search('utajeneslovo', [], $this->first)));
    }

    public function test_every_hit_is_a_document_the_user_can_open(): void
    {
        $other = Department::factory()->create();
        $this->makeWorkflow($other, [['Jedina', [$this->stranger]]]);
        $submitted = $this->documentIn($other, $this->first);
        $submitted->forceFill(['name' => 'Spolecna smlouva odeslana'])->save();
        $this->submit($submitted, $this->first);
        foreach ([$this->author, $this->first, $this->second, $this->stranger, $this->admin] as $index => $owner) {
            $document = $this->searchable($owner, "Spolecna smlouva $index", "spolecna hodnota $index");
            $this->indexedFile($document, "spolecna priloha $index");
        }

        foreach ([$this->author, $this->first, $this->second, $this->stranger, $this->admin] as $user) {
            foreach (['spolecna', 'smlouva', 'hodnota', 'priloha', 'tajna', 'odeslana'] as $query) {
                $hits = $this->ids($this->search($query, ['per_page' => 100], $user)->assertOk());
                Sanctum::actingAs($user);

                foreach ($hits as $id) {
                    $this->getJson("/api/documents/$id")->assertOk();
                }

                $visible = array_map(fn (array $d) => (int) $d['id'], (array) $this->getJson('/api/documents?per_page=100')->json('data'));
                $this->assertEmpty(array_diff($hits, $visible), "$user->name / $query");
            }
        }

        $this->assertContains($submitted->id, $this->ids($this->search('odeslana', [], $this->stranger)), 'The approver of another department finds the submitted document.');
        $this->assertNotContains($submitted->id, $this->ids($this->search('odeslana', [], $this->author)));
    }
}
