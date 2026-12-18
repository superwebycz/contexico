<?php

namespace AiSuggest\Tests\Eval;

use AiSuggest\Eval\EvalException;
use AiSuggest\Eval\Evaluator;
use AiSuggest\Provider\FakeProvider;
use AiSuggest\Suggestion\PromptBuilder;
use PHPUnit\Framework\TestCase;

final class EvaluatorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/ai-eval-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
        copy(dirname(__DIR__, 2).'/eval/fixtures/catalog.json', $this->directory.'/catalog.json');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->directory.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            rmdir($dir);
        }
        @unlink($this->directory.'/catalog.json');
        rmdir($this->directory);
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private function document(string $name, string $text, array $expected): void
    {
        mkdir("$this->directory/$name");
        file_put_contents("$this->directory/$name/document.txt", $text);
        file_put_contents("$this->directory/$name/expected.json", (string) json_encode($expected));
    }

    public function test_the_scores_are_computed_correctly_on_a_known_output(): void
    {
        $this->document('a', "Faktura FV-1\nSplatnost: 15. 10. 2026\nCelkem: 100 Kč\n", ['document_type_code' => 'faktura', 'department' => 'Finanční', 'fields' => ['invoice_number' => 'FV-1', 'due_date' => '2026-10-15', 'amount_total' => ['value' => 100, 'currency' => 'CZK']]]);
        $this->document('b', "Kupní smlouva KS-9\n", ['document_type_code' => 'smlouva', 'department' => 'Obchodní', 'fields' => ['contract_number' => 'KS-9']]);
        $this->document('c', "Bábovka\n", ['document_type_code' => '', 'department' => '', 'fields' => []]);
        $this->document('d', "Dodací list DL-1\n", ['document_type_code' => 'dodaci_list', 'department' => 'Provozní', 'fields' => ['delivery_number' => 'DL-1']]);

        $fake = new FakeProvider(['rules' => [
            ['contains' => 'Faktura FV-1', 'output' => ['document_type_code' => 'faktura', 'department' => 'finanční', 'overall_confidence' => 'high', 'reason' => '', 'fields' => [
                ['key' => 'invoice_number', 'value' => 'FV-1', 'evidence' => 'Faktura FV-1', 'confidence' => 'high'],
                ['key' => 'due_date', 'value' => '15. 10. 2026', 'evidence' => 'Splatnost: 15. 10. 2026', 'confidence' => 'high'],
                ['key' => 'amount_total', 'value' => '999 Kč', 'evidence' => 'Celkem: 999 Kč', 'confidence' => 'high'],
            ]]],
            ['contains' => 'KS-9', 'output' => ['document_type_code' => 'faktura', 'department' => 'Obchodní', 'overall_confidence' => 'high', 'reason' => '', 'fields' => []]],
            ['contains' => 'DL-1', 'output' => ['document_type_code' => 'dodaci_list', 'department' => 'Provozní', 'overall_confidence' => 'high', 'reason' => '', 'fields' => [
                ['key' => 'delivery_number', 'value' => 'dl-1', 'evidence' => 'DL-1', 'confidence' => 'high'],
            ]]],
        ]]);

        $report = (new Evaluator($fake, 12000))->run($this->directory);

        $this->assertSame(4, $report['documents']);
        $this->assertSame(75.0, $report['type_accuracy'], 'a, c (nothing expected, nothing suggested) and d right; b has a wrong type.');
        $this->assertSame(100.0, $report['department_accuracy'], 'a matches regardless of case and diacritics, b names the right department despite the wrong type, c none, d right.');
        $this->assertSame(60.0, $report['field_accuracy'], '3 of 5 expected values: a invoice number and due date (amount was invented), d delivery number (differs only in case); b contract number missing.');
        $this->assertSame(25.0, $report['unverifiable_share'], '1 of 4 proposed fields had no support in the text.');
        $this->assertSame(['a: missing fields amount_total', 'b: type "faktura" instead of "smlouva"', 'b: missing fields contract_number'], $report['errors']);
        $this->assertSame(['fake', 'fake'], [$report['provider'], $report['model']]);
        $this->assertStringContainsString('Field values correct:     60.0 %', Evaluator::format($report));
        $this->assertStringContainsString('  - b: type "faktura" instead of "smlouva"', Evaluator::format($report));
    }

    public function test_references_are_counted_as_found_or_wrong_only_where_they_are_expected(): void
    {
        $this->document('a', "Faktura FV-1\nDle objednávky OBJ-2026-0107\nCelkem: 100 Kč\n", ['document_type_code' => 'faktura', 'department' => 'Finanční', 'fields' => [], 'references' => [['type_code' => 'objednavka', 'number' => 'OBJ-2026-107']]]);
        $this->document('b', "Kupní smlouva KS-9001\nDodatek ke smlouvě SML-2026-0001\n", ['document_type_code' => 'smlouva', 'department' => 'Obchodní', 'fields' => [], 'references' => []]);
        $this->document('c', "Smlouva KS-9002 navazuje na SML-2026-0002\n", ['document_type_code' => 'smlouva', 'department' => 'Obchodní', 'fields' => []]);
        $this->document('d', "Kupní smlouva KS-9003\nIČO dodavatele uvedené jako číslo smlouvy: SML-2026-0003\n", ['document_type_code' => 'smlouva', 'department' => 'Obchodní', 'fields' => [], 'references' => [], 'tolerated' => [['type_code' => 'smlouva', 'number' => 'SML-2026-0003']]]);
        $answer = fn (string $type, array $references) => ['document_type_code' => $type, 'department' => '', 'overall_confidence' => 'low', 'reason' => '', 'fields' => [], 'references' => $references];
        $fake = new FakeProvider(['rules' => [
            ['contains' => 'Faktura FV-1', 'output' => $answer('faktura', [
                ['type_code' => 'objednavka', 'number' => 'OBJ-2026-0107', 'evidence' => 'objednávky OBJ-2026-0107'],
                ['type_code' => 'smlouva', 'number' => 'SML-2026-0001', 'evidence' => 'Faktura FV-1'],
            ])],
            ['contains' => 'KS-9001', 'output' => $answer('smlouva', [['type_code' => 'smlouva', 'number' => 'SML-2026-0001', 'evidence' => 'Dodatek ke smlouvě SML-2026-0001']])],
            ['contains' => 'KS-9002', 'output' => $answer('smlouva', [['type_code' => 'smlouva', 'number' => 'SML-2026-0002', 'evidence' => 'navazuje na SML-2026-0002']])],
            ['contains' => 'KS-9003', 'output' => $answer('smlouva', [['type_code' => 'smlouva', 'number' => 'SML-2026-0003', 'evidence' => 'číslo smlouvy: SML-2026-0003']])],
        ]]);

        $report = (new Evaluator($fake, 12000))->run($this->directory);

        $this->assertSame([3, 1, 100.0, 1], [$report['reference_cases'], $report['references_expected'], $report['reference_share'], $report['references_wrong']], 'a found (the unsupported one never passed the validator), b invented one, c has no expectation, d a tolerated one is neither wrong nor missing.');
        $this->assertContains('b: wrong reference smlouva SML-2026-1', $report['errors']);
        $this->assertSame([['type_code' => 'objednavka', 'number' => 'OBJ-2026-0107', 'evidence' => 'objednávky OBJ-2026-0107']], $report['references']['a']);
        $this->assertSame(['a', 'b', 'd'], array_keys($report['references']), 'Only the cases that expect references go to the file for the measurement in the core.');
        $this->assertStringContainsString('References found:        100.0 % of 1 expected, wrong: 1', Evaluator::format($report));
    }

    public function test_the_summary_keywords_count_only_documents_that_have_them(): void
    {
        $this->document('a', "Kupní smlouva KS-1\n", ['document_type_code' => 'smlouva', 'department' => '', 'fields' => [], 'summary_keywords' => ['kupní smlouva', 'prodej']]);
        $this->document('b', "Kupní smlouva KS-2\n", ['document_type_code' => 'smlouva', 'department' => '', 'fields' => [], 'summary_keywords' => ['granule']]);
        $this->document('c', "Kupní smlouva KS-3\n", ['document_type_code' => 'smlouva', 'department' => '', 'fields' => []]);
        $output = fn (string $summary) => ['document_type_code' => 'smlouva', 'department' => '', 'overall_confidence' => 'low', 'reason' => '', 'fields' => [], 'summary' => $summary];
        $fake = new FakeProvider(['rules' => [
            ['contains' => 'KS-1', 'output' => $output('KUPNÍ SMLOUVA na prodej traktoru mezi dvěma firmami.')],
            ['contains' => 'KS-2', 'output' => $output('Kupní smlouva na dodávku krmiva.')],
            ['contains' => 'KS-3', 'output' => $output('Kupní smlouva bez klíčových slov.')],
        ]]);

        $report = (new Evaluator($fake, 12000))->run($this->directory);

        $this->assertSame([2, 50.0], [$report['summary_cases'], $report['summary_keyword_share']], 'a mentions a keyword (case and diacritics ignored), b none, c has no keywords and does not count.');
        $this->assertContains('b: the summary mentions none of the expected keywords', $report['errors']);
        $this->assertStringContainsString('Summary with a keyword:   50.0 % of 2 documents with keywords', Evaluator::format($report));
    }

    public function test_provider_errors_are_counted_and_listed(): void
    {
        $this->document('a', 'Faktura', ['document_type_code' => 'faktura', 'department' => '', 'fields' => []]);

        $report = (new Evaluator(new FakeProvider(['fail' => 'http_503']), 12000))->run($this->directory);

        $this->assertSame([0.0, ['a: http_503', 'a: type "" instead of "faktura"'], 0.0], [$report['type_accuracy'], $report['errors'], $report['average_tokens']]);
        $this->assertStringContainsString('model: -', Evaluator::format($report));
    }

    public function test_the_errors_name_missing_and_wrong_fields_by_key_without_their_values(): void
    {
        $this->document('a', "Smlouva SM-1\nCena: 5 000 Kč\nPlatnost do: 31. 12. 2027\nUzavřeno 1. 1. 2026\n", ['document_type_code' => 'smlouva', 'department' => '', 'fields' => ['price' => ['value' => 5000, 'currency' => 'CZK'], 'valid_to' => '2027-12-31', 'contract_number' => 'SM-1']]);
        $this->document('b', "Faktura FV-7\nSplatnost: 15. 10. 2026\nVystaveno: 1. 10. 2026\nZáloha: 40 Kč\nCelkem: 100 Kč\n", ['document_type_code' => 'faktura', 'department' => '', 'fields' => ['amount_total' => ['value' => 100, 'currency' => 'CZK'], 'invoice_number' => 'FV-7', 'due_date' => '2026-10-15']]);
        $this->document('c', "Smlouva SM-3\n", ['document_type_code' => 'smlouva', 'department' => '', 'fields' => ['contract_number' => 'SM-3']]);
        $field = fn (string $key, string $value, string $evidence) => ['key' => $key, 'value' => $value, 'evidence' => $evidence, 'confidence' => 'high'];
        $answer = fn (string $type, array $fields) => ['document_type_code' => $type, 'department' => '', 'overall_confidence' => 'high', 'reason' => '', 'fields' => $fields];
        $fake = new FakeProvider(['rules' => [
            ['contains' => 'SM-1', 'output' => $answer('smlouva', [$field('valid_to', '1. 1. 2026', 'Uzavřeno 1. 1. 2026')])],
            ['contains' => 'FV-7', 'output' => $answer('faktura', [$field('invoice_number', 'FV-7', 'Faktura FV-7'), $field('due_date', '1. 10. 2026', 'Vystaveno: 1. 10. 2026'), $field('amount_total', '40 Kč', 'Záloha: 40 Kč')])],
            ['contains' => 'SM-3', 'output' => $answer('smlouva', [$field('contract_number', 'SM-3', 'Smlouva SM-3')])],
        ]]);

        $report = (new Evaluator($fake, 12000))->run($this->directory);

        $this->assertSame(['a: missing fields price, contract_number', 'a: wrong fields valid_to', 'b: wrong fields amount_total, due_date'], $report['errors'],
            'Keys in the order of expected.json: a misses two and quotes another date for valid_to, b a wrong total and due date; c found everything.');
        foreach ($report['errors'] as $error) {
            $this->assertDoesNotMatchRegularExpression('/\d/', $error, 'Neither the expected nor the suggested value.');
        }
        $this->assertStringContainsString("  - a: missing fields price, contract_number\n  - a: wrong fields valid_to\n  - b: wrong fields amount_total, due_date\n", Evaluator::format($report));

        $failed = (new Evaluator(new FakeProvider(['fail' => 'http_503']), 12000))->run($this->directory);
        $this->assertSame(['a: http_503', 'a: type "" instead of "smlouva"', 'b: http_503', 'b: type "" instead of "faktura"', 'c: http_503', 'c: type "" instead of "smlouva"'], $failed['errors'],
            'A failed call has its provider error and no field lines.');
    }

    public function test_a_broken_fixture_set_gives_a_clear_message(): void
    {
        $message = function (): string {
            try {
                Evaluator::load($this->directory);

                return 'no error';
            } catch (EvalException $e) {
                return $e->getMessage();
            }
        };

        $this->assertSame($this->directory.' contains no documents.', $message());

        $this->document('x', 'text', ['document_type_code' => 'faktura', 'department' => '', 'fields' => []]);
        file_put_contents($this->directory.'/x/expected.json', '{"fields": {}}');
        $this->assertSame('x: needs document.txt and expected.json with document_type_code, department and fields.', $message());

        unlink($this->directory.'/catalog.json');
        $this->assertStringContainsString('catalog.json is missing', $message());
        copy(dirname(__DIR__, 2).'/eval/fixtures/catalog.json', $this->directory.'/catalog.json');
    }

    public function test_the_shipped_fixture_set_is_valid_and_every_expected_value_is_in_its_text(): void
    {
        ['catalog' => $catalog, 'cases' => $cases] = Evaluator::load(dirname(__DIR__, 2).'/eval/fixtures');

        $this->assertGreaterThanOrEqual(25, count($cases));
        $languages = [];
        foreach ($cases as $case) {
            $expected = $case['expected'];
            if ($expected['document_type_code'] === '') {
                $this->assertSame([], $expected['fields'], $case['name']);

                continue;
            }
            $type = $catalog->type($expected['document_type_code']);
            $this->assertNotNull($type, $case['name']);
            $this->assertNotNull($catalog->department($expected['department']), $case['name']);
            $fields = array_column($type['fields'], null, 'key');
            foreach ($expected['fields'] as $key => $value) {
                $this->assertArrayHasKey($key, $fields, $case['name'].': '.$key);
                if (is_string($value) && $fields[$key]['data_type'] === 'text') {
                    $this->assertStringContainsString($value, $case['text'], $case['name'].': '.$key.' must be quotable');
                }
            }
            $languages[] = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/eval/fixtures/'.$case['name'].'/expected.json'), true)['language'] ?? '';
        }
        $this->assertContains('en', $languages);
        $this->assertContains('cs', $languages);
        $this->assertTrue(Evaluator::same(['value' => 1, 'currency' => 'CZK'], ['value' => 1.0, 'currency' => 'CZK']));
        $this->assertFalse(Evaluator::same(['value' => 1, 'currency' => 'CZK'], 'x'));
        $this->assertFalse(Evaluator::same(5, '5'));
    }

    public function test_the_long_contracts_show_price_and_validity_only_in_a_window_larger_than_the_default(): void
    {
        ['catalog' => $catalog, 'cases' => $cases] = Evaluator::load(dirname(__DIR__, 2).'/eval/fixtures');
        $texts = array_column($cases, 'text', 'name');
        $passages = [
            '104-smlouva-dlouha-hodnoty-uprostred' => ['SPB-2026-0418', '1 286 400,00 Kč', '31. 3. 2029'],
            '105-contract-long-values-in-middle' => ['ESA-2026-0732', 'EUR 248,750.00', '30 September 2028'],
        ];

        foreach ($passages as $name => [$number, $price, $validTo]) {
            $text = $texts[$name];
            $length = mb_strlen($text);
            $this->assertTrue($length >= 28000 && $length <= 32000, "$name: $length characters");
            foreach ([$number, $price, $validTo] as $passage) {
                $this->assertSame(1, substr_count($text, $passage), "$name: \"$passage\" appears only once");
            }
            $this->assertLessThan(1000, (int) mb_strpos($text, $number), $name);
            $this->assertEqualsWithDelta(0.35, (int) mb_strpos($text, $price) / $length, 0.03, $name);
            $this->assertEqualsWithDelta(0.68, (int) mb_strpos($text, $validTo) / $length, 0.03, $name);

            $default = (new PromptBuilder(12000))->build($catalog, $text);
            $this->assertTrue($default->truncated, $name);
            $this->assertStringContainsString($number, $default->text, $name);
            $this->assertStringNotContainsString($price, $default->text, "$name: the price is outside the default window");
            $this->assertStringNotContainsString($validTo, $default->text, "$name: valid_to is outside the default window");

            $large = (new PromptBuilder(100000))->build($catalog, $text);
            $this->assertFalse($large->truncated, $name);
            foreach ([$number, $price, $validTo] as $passage) {
                $this->assertStringContainsString($passage, $large->text, $name);
            }
        }
    }
}
