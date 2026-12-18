<?php

namespace Tests\Feature;

use App\Enums\ExtractionStatus;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsSearchData;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 6, part A: every word of the query must be found in the document, but each word may be in
 * a different source (name, metadata, any active attachment). Phrases stay within one source.
 */
class SearchAcrossSourcesTest extends TestCase
{
    use BuildsSearchData, CommitsFulltextData;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
    }

    public function test_words_split_between_the_name_and_an_attachment(): void
    {
        $document = $this->searchable($this->user, 'Smlouva o dílo');
        $this->indexedFile($document, 'text přílohy borůvkovník');

        $this->assertSame([$document->id], $this->ids($this->search('smlouva borůvkovník')->assertOk()));
        $this->assertSame([$document->id], $this->ids($this->search('BORUVKOVNIK smlouva')->assertOk()));
    }

    public function test_words_split_between_the_metadata_and_an_attachment(): void
    {
        $document = $this->searchable($this->user, 'Doklad', 'SML-2026-778899 dodavatel');
        $this->indexedFile($document, 'obsah šafránovník');

        $this->assertSame([$document->id], $this->ids($this->search('778899 šafránovník')->assertOk()));
    }

    public function test_words_split_between_two_attachments_of_the_same_document(): void
    {
        $document = $this->searchable($this->user, 'Doklad bez slov');
        $this->indexedFile($document, 'první příloha ořechovec', 'a.pdf');
        $this->indexedFile($document, 'druhá příloha lískovec', 'b.pdf');
        $other = $this->searchable($this->user, 'Jiný doklad');
        $this->indexedFile($other, 'jen ořechovec');

        $this->assertSame([$document->id, $other->id], $this->ids($this->search('ořechovec lískovec')->assertOk()));
    }

    public function test_a_word_missing_from_every_source_puts_the_document_below_full_matches(): void
    {
        $document = $this->searchable($this->user, 'Smlouva o dílo', 'SML-1');
        $this->indexedFile($document, 'borůvkovník');
        $full = $this->searchable($this->user, 'Smlouva borůvkovník chybějícíslovo');

        $this->assertSame([$full->id, $document->id], $this->ids($this->search('smlouva borůvkovník chybějícíslovo')->assertOk()));
        $this->assertSame([$full->id], $this->ids($this->search('smlouva borůvkovník "chybějícíslovo"')));
    }

    public function test_word_only_in_a_removed_attachment_or_in_one_that_is_not_done_does_not_count(): void
    {
        $document = $this->searchable($this->user, 'Smlouva o dílo');
        $removed = $this->indexedFile($document, 'odebranéslovo');
        $removed->forceFill(['removed_at' => now()])->save();
        $this->indexedFile($document, 'nezpracovanéslovo', 'p.pdf', ExtractionStatus::Pending);
        $this->indexedFile($document, 'selhanéslovo', 'f.pdf', ExtractionStatus::Failed);

        foreach (['odebranéslovo', 'nezpracovanéslovo', 'selhanéslovo'] as $word) {
            $this->search($word)->assertOk()->assertJsonPath('meta.total', 0);
            $this->assertSame([['source' => 'name']], $this->search("smlouva $word")->json('data.0.matched_in'), 'Found by the name only.');
        }
    }

    public function test_a_phrase_is_never_joined_across_two_sources(): void
    {
        $document = $this->searchable($this->user, 'Rámcová smlouva');
        $this->indexedFile($document, 'nájemní podmínky');

        $this->search('"smlouva nájemní"')->assertOk()->assertJsonPath('meta.total', 0);
        $this->search('"rámcová smlouva" nájemní')->assertOk()->assertJsonPath('meta.total', 1);
        $this->search('"nájemní podmínky" rámcová')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_halves_of_a_phrase_in_two_attachments_are_not_found(): void
    {
        $document = $this->searchable($this->user, 'Doklad');
        $this->indexedFile($document, 'konec první věty kupní', 'a.pdf');
        $this->indexedFile($document, 'smlouva začíná druhá', 'b.pdf');

        $this->search('"kupní smlouva"')->assertOk()->assertJsonPath('meta.total', 0);
        $this->search('kupní smlouva')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_matched_in_lists_every_source_with_at_least_one_word(): void
    {
        $document = $this->searchable($this->user, 'Smlouva Brno', 'SML-445566');
        $first = $this->indexedFile($document, 'brněnský obsah borůvkovník', 'a.pdf');
        $this->indexedFile($document, 'nic zajímavého', 'b.pdf');
        $third = $this->indexedFile($document, 'zde je 445566 také', 'c.pdf');

        $hit = $this->search('smlouva 445566 borůvkovník')->assertOk()->json('data.0');

        $this->assertSame([
            ['source' => 'name'],
            ['source' => 'metadata'],
            ['source' => 'file', 'file_id' => $first->id, 'name' => 'a.pdf'],
            ['source' => 'file', 'file_id' => $third->id, 'name' => 'c.pdf'],
        ], $hit['matched_in']);
        $this->assertSame(['Smlouva'], self::marked($hit['snippet']), 'The snippet comes from the first source with a match.');
    }

    public function test_snippet_comes_from_the_attachment_when_only_attachments_match(): void
    {
        $document = $this->searchable($this->user, 'Doklad');
        $this->indexedFile($document, 'zde je slovo ořechovec uprostřed', 'a.pdf');
        $this->indexedFile($document, 'a tady lískovec', 'b.pdf');

        $hit = $this->search('ořechovec lískovec')->assertOk()->json('data.0');

        $this->assertSame(['ořechovec'], self::marked($hit['snippet']));
        $this->assertCount(2, $hit['matched_in']);
    }

    public function test_relevance_sums_the_best_score_of_every_word_and_ties_are_ordered_stably(): void
    {
        Carbon::setTestNow('2026-10-01 10:00:00');
        $both = $this->searchable($this->user, 'meruňkovník meruňkovník švestkovník švestkovník');
        $one = $this->searchable($this->user, 'meruňkovník švestkovník');
        $this->indexedFile($one, 'meruňkovník');
        Carbon::setTestNow('2026-10-02 10:00:00');
        $tieOld = $this->searchable($this->user, 'hruškovník jabloň');
        $tieNew = $this->searchable($this->user, 'hruškovník jabloň');
        Carbon::setTestNow();

        $this->assertSame([$both->id, $one->id], $this->ids($this->search('meruňkovník švestkovník')->assertOk()));
        $this->assertSame([$tieNew->id, $tieOld->id], $this->ids($this->search('hruškovník jabloň')->assertOk()), 'Same relevance: newer id first.');
    }

    public function test_paging_and_total_count_documents_not_sources(): void
    {
        $documents = [];

        foreach (range(1, 3) as $i) {
            $documents[] = $document = $this->searchable($this->user, "Smlouva číslo $i");
            $this->indexedFile($document, 'borůvkovník a', 'a.pdf');
            $this->indexedFile($document, 'borůvkovník b', 'b.pdf');
        }

        $response = $this->search('smlouva borůvkovník', ['per_page' => 2])->assertOk()->assertJsonPath('meta.total', 3);
        $second = $this->search('smlouva borůvkovník', ['per_page' => 2, 'page' => 2])->assertOk();

        $this->assertCount(2, $response->json('data'));
        $this->assertCount(1, $second->json('data'));
        $this->assertEqualsCanonicalizing(array_map(fn ($d) => $d->id, $documents), [...$this->ids($response), ...$this->ids($second)]);
    }

    public function test_filters_still_apply_to_cross_source_matches(): void
    {
        $draft = $this->searchable($this->user, 'Smlouva koncept');
        $this->indexedFile($draft, 'borůvkovník');
        $approved = $this->searchable($this->user, 'Smlouva schválená', null, null, null, 'approved');
        $this->indexedFile($approved, 'borůvkovník');

        $this->assertSame([$approved->id], $this->ids($this->search('smlouva borůvkovník', ['status' => 'approved'])->assertOk()));
    }
}
