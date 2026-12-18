<?php

namespace Tests\Feature;

use App\Classification\RuleEngine;
use App\Classification\RuleSubject;
use App\Extraction\TextNormalizer;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsClassification;
use Tests\Concerns\BuildsSearchData;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * The column boundary (tab) of the stored text must not change search, snippets or classification
 * conditions; regular expressions see it as \t.
 */
class ColumnGapTest extends TestCase
{
    use BuildsClassification, BuildsSearchData, CommitsFulltextData;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
    }

    public function test_the_container_uses_the_configured_gap(): void
    {
        $this->assertSame(["a\tb", false], app(TextNormalizer::class)->normalize('a   b', 100));

        config(['contexico.classification.line_gap' => 4]);
        $this->assertSame(['a b', false], app(TextNormalizer::class)->normalize('a   b', 100));
    }

    public function test_fulltext_and_snippets_treat_the_gap_as_a_space(): void
    {
        $document = $this->searchable($this->user, 'Doklad bez shody');
        $this->indexedFile($document, "Dodavatel:\tOdběratel:\nKancelář\tborůvkovník Plus", 'faktura.pdf');

        $hit = $this->search('borůvkovník')->assertOk()->json('data.0');
        $this->assertSame($document->id, $hit['id']);
        $this->assertSame('Dodavatel: Odběratel: Kancelář borůvkovník Plus', self::plain($hit['snippet']), 'No tab or line break in the snippet.');

        $this->assertSame([$document->id], $this->ids($this->search('"Kancelář borůvkovník"')), 'A phrase across the column boundary is found.');
        $this->assertSame(['Kancelář borůvkovník'], self::marked($this->search('"Kancelář borůvkovník"')->json('data.0.snippet')));
    }

    public function test_conditions_take_the_gap_as_white_space_and_a_regex_sees_a_tab(): void
    {
        $words = $this->classificationRule('Slova', [['text', 'contains_all', "daňový doklad\nkancelář plus"]]);
        $regex = $this->classificationRule('Výraz', [['text', 'regex', 'Dodavatel:\tOdběratel']]);
        $text = "Daňový\tdoklad\nDodavatel:\tOdběratel:\nKancelář\tPlus";

        $results = collect(app(RuleEngine::class)->evaluate(new RuleSubject('faktura.pdf', $text))['results'])->mapWithKeys(fn (array $r) => [$r['rule']->id => $r['result']]);

        $this->assertSame('matched', $results[$words->id]);
        $this->assertSame('matched', $results[$regex->id]);
    }
}
