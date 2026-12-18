<?php

namespace Tests\Feature;

use App\Classification\RuleEngine;
use App\Classification\RuleSubject;
use App\Models\ClassificationRule;
use App\Models\Department;
use App\Models\DocumentType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClassification;
use Tests\TestCase;

class RuleEngineTest extends TestCase
{
    use BuildsClassification, RefreshDatabase;

    /**
     * @return array{winner: ClassificationRule|null, results: list<array{rule: ClassificationRule, result: string, reason: string|null}>}
     */
    private function evaluate(string $filename, ?string $text, bool $record = false): array
    {
        return app(RuleEngine::class)->evaluate(new RuleSubject($filename, $text), $record);
    }

    private function winner(string $filename, ?string $text): ?string
    {
        return $this->evaluate($filename, $text)['winner']?->name;
    }

    public function test_contains_any_and_contains_all_with_one_expression_per_line(): void
    {
        $this->classificationRule('any', [['text', 'contains_any', "dobropis\nfaktura"]]);
        $this->classificationRule('all', [['text', 'contains_all', "smlouva\no dílo"]]);

        $this->assertSame('any', $this->winner('a.pdf', 'Toto je FAKTURA'));
        $this->assertSame('all', $this->winner('a.pdf', 'Smlouva o dílo'));
        $this->assertNull($this->winner('a.pdf', 'Smlouva kupní'));
    }

    public function test_whole_words_prefix_and_normalization(): void
    {
        $this->classificationRule('slovo', [['text', 'contains_any', 'faktur']]);
        $this->classificationRule('predpona', [['text', 'contains_any', 'faktur*']]);

        $this->assertSame('predpona', $this->winner('a.pdf', 'Faktura'), 'faktur without * does not find faktura');
        $this->assertSame('slovo', $this->winner('a.pdf', 'FAKTUR'));
    }

    public function test_filename_and_text_sources_are_combined_with_and(): void
    {
        $this->classificationRule('dodavatel', [['filename', 'contains_any', 'alza*'], ['text', 'contains_any', 'daňový doklad']]);

        $this->assertSame('dodavatel', $this->winner('alza-2026-10.pdf', 'Daňový doklad'));
        $this->assertNull($this->winner('jiny.pdf', 'Daňový doklad'));
        $this->assertNull($this->winner('alza.pdf', 'Objednávka'));
    }

    public function test_negation_and_conditions_on_missing_text(): void
    {
        $this->classificationRule('faktura bez dobropisu', [['text', 'contains_any', 'faktura'], ['text', 'contains_any', 'dobropis', true]]);
        $this->classificationRule('jen nazev bez textu', [['filename', 'contains_any', 'scan*'], ['text', 'contains_any', 'cokoli', true]]);
        $this->classificationRule('text povinny', [['filename', 'contains_any', 'scan*'], ['text', 'contains_any', 'cokoli']]);

        $this->assertSame('faktura bez dobropisu', $this->winner('a.pdf', 'Faktura'));
        $this->assertNull($this->winner('a.pdf', 'Faktura – dobropis'));
        $this->assertSame('jen nazev bez textu', $this->winner('scan-001.pdf', null), 'A negated text condition holds for an item without text.');
        $results = collect($this->evaluate('scan-001.pdf', null)['results'])->mapWithKeys(fn (array $r) => [$r['rule']->name => $r['result']]);
        $this->assertSame(RuleEngine::NOT_MATCHED, $results['text povinny'], 'A text condition never holds without text.');
    }

    public function test_priority_decides_and_equal_priority_falls_back_to_id(): void
    {
        $second = $this->classificationRule('druhe', [['text', 'contains_any', 'faktura']]);
        $first = $this->classificationRule('prvni', [['text', 'contains_any', 'faktura']]);
        $first->forceFill(['priority' => 1])->save();
        $second->forceFill(['priority' => 1])->save();

        $this->assertSame('druhe', $this->winner('a.pdf', 'faktura'), 'Same priority: lower id first.');

        $first->forceFill(['priority' => 0])->save();
        $evaluation = $this->evaluate('a.pdf', 'faktura');
        $this->assertSame('prvni', $evaluation['winner']?->name);
        $this->assertSame([RuleEngine::MATCHED, RuleEngine::MATCHED], array_column($evaluation['results'], 'result'), 'Every rule is evaluated for the test tool.');
    }

    public function test_disabled_rules_and_rules_with_inactive_targets_are_skipped_with_a_reason(): void
    {
        $type = DocumentType::factory()->create(['active' => false]);
        $department = Department::factory()->create(['active' => false]);
        $this->classificationRule('vypnute', [['text', 'contains_any', 'faktura']], ['enabled' => false]);
        $this->classificationRule('neaktivni typ', [['text', 'contains_any', 'faktura']], ['document_type_id' => $type->id]);
        $this->classificationRule('neaktivni oddeleni', [['text', 'contains_any', 'faktura']], ['department_id' => $department->id]);
        $this->classificationRule('platne', [['text', 'contains_any', 'faktura']]);

        $evaluation = $this->evaluate('a.pdf', 'faktura');

        $this->assertSame('platne', $evaluation['winner']?->name);
        $this->assertSame(['disabled', 'inactive_type', 'inactive_department', null], array_column($evaluation['results'], 'reason'));
    }

    public function test_pathological_regex_is_skipped_with_an_error_and_other_rules_continue(): void
    {
        config(['contexico.classification.text_limit' => 60000]);
        $bad = $this->classificationRule('redos', [['text', 'regex', '(a+)+$']]);
        $this->classificationRule('dalsi', [['text', 'contains_any', 'faktura']]);
        $start = microtime(true);

        $evaluation = $this->evaluate('a.pdf', 'faktura '.str_repeat('a', 50000).'!', true);

        $this->assertLessThan(5.0, microtime(true) - $start);
        $this->assertSame('dalsi', $evaluation['winner']?->name);
        $this->assertSame(RuleEngine::ERROR, $evaluation['results'][0]['result']);
        $this->assertSame('regex_error', $bad->refresh()->last_error);
    }

    public function test_regex_condition_ignores_case_but_not_diacritics(): void
    {
        $this->classificationRule('vs', [['text', 'regex', 'variabilní\s+symbol:\s*\d{8}']]);

        $this->assertSame('vs', $this->winner('a.pdf', 'VARIABILNÍ   SYMBOL: 20260042'));
        $this->assertNull($this->winner('a.pdf', 'Variabilni symbol: 20260042'));
    }

    public function test_statistics_change_only_for_the_winner_and_only_when_recorded(): void
    {
        $winner = $this->classificationRule('vitez', [['text', 'contains_any', 'faktura']]);
        $other = $this->classificationRule('dalsi', [['text', 'contains_any', 'faktura']]);

        $this->evaluate('a.pdf', 'faktura');
        $this->assertSame(0, $winner->refresh()->matched_count);

        $this->evaluate('a.pdf', 'faktura', true);
        $this->evaluate('a.pdf', 'faktura', true);

        $this->assertSame(2, $winner->refresh()->matched_count);
        $this->assertNotNull($winner->last_matched_at);
        $this->assertSame(0, $other->refresh()->matched_count);
    }

    public function test_text_beyond_the_limit_is_not_evaluated(): void
    {
        config(['contexico.classification.text_limit' => 20]);
        $this->classificationRule('pozde', [['text', 'contains_any', 'faktura']]);

        $this->assertNull($this->winner('a.pdf', str_repeat('x ', 20).'faktura'));
    }

    public function test_two_hundred_rules_with_ten_conditions_over_fifty_thousand_characters_stay_fast(): void
    {
        $type = DocumentType::factory()->create();
        for ($i = 0; $i < 200; $i++) {
            $this->classificationRule("pravidlo $i", array_fill(0, 10, ['text', 'contains_all', "slovo$i\ndalsi$i"]), ['document_type_id' => $type->id]);
        }
        $text = str_repeat('lorem ipsum dolor sit amet ', 1900);
        $start = microtime(true);

        $this->assertNull($this->evaluate('a.pdf', $text)['winner']);
        $this->assertLessThan(10.0, microtime(true) - $start);
    }
}
