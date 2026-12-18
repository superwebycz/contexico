<?php

namespace AiSuggest\Tests\Suggestion;

use AiSuggest\Catalog\Catalog;
use AiSuggest\Config\Config;
use AiSuggest\Contexico\ContexicoApi;
use AiSuggest\Eval\Evaluator;
use AiSuggest\Http\CurlTransport;
use AiSuggest\Provider\FakeProvider;
use AiSuggest\Provider\ModelProvider;
use AiSuggest\Provider\ProviderResult;
use AiSuggest\Queue\JobStore;
use AiSuggest\Settings\AdminSettings;
use AiSuggest\Suggestion\OutputSchema;
use AiSuggest\Suggestion\Prompt;
use AiSuggest\Suggestion\PromptBuilder;
use AiSuggest\Suggestion\Validator;
use AiSuggest\Tests\Fixtures;
use AiSuggest\Tests\Support\StubServer;
use AiSuggest\Worker\JobLog;
use AiSuggest\Worker\Processor;
use PHPUnit\Framework\TestCase;

/**
 * Contexico 0.19 (Návrhy souvislostí): with the switch on and link targets in the catalogue, the model may name other
 * documents the text mentions without a number — a type code and a literal quote. Only what passes the validator is
 * sent (a link target of the chosen type, the quote in the text, at most 5); the reasons for leaving one out stay in the
 * module, and with the switch off nothing changes. The model is never called for them alone.
 */
final class RelationsTest extends TestCase
{
    private const TEXT = "Faktura – daňový doklad\nČíslo faktury: FV-2026-1921\nDodávka 12 skříní do archivu dle smlouvy ze dne 15. 6. 2026.\nNavazuje na rámcovou   smlouvu\nze dne 3. 2. 2026.\n";

    private const NOW = 1_800_000_000;

    private ?StubServer $contexico = null;

    private string $directory = '';

    protected function tearDown(): void
    {
        $this->contexico?->stop();
        if ($this->directory !== '') {
            foreach (glob($this->directory.'/*/*') ?: [] as $file) {
                unlink($file);
            }
            foreach (glob($this->directory.'/*') ?: [] as $entry) {
                is_dir($entry) ? rmdir($entry) : unlink($entry);
            }
            rmdir($this->directory);
        }
    }

    private static function linkingCatalog(): Catalog
    {
        $types = array_map(fn (array $type) => [...$type, 'linking' => $type['code'] === 'faktura' ? ['smlouva', 'objednavka'] : []], Fixtures::catalog()->types);
        $types[] = ['id' => 3, 'code' => 'objednavka', 'name' => 'Objednávka', 'fields' => [], 'linking' => []];

        return Catalog::fromApi(['data' => $types], ['data' => Fixtures::catalog()->departments]);
    }

    /**
     * @param  list<mixed>  $relations
     * @return array<string, mixed>
     */
    private static function answer(array $relations): array
    {
        return [
            'document_type_code' => 'faktura', 'department' => 'Finanční', 'overall_confidence' => 'high', 'reason' => 'Faktura.', 'summary' => '',
            'fields' => [['key' => 'invoice_number', 'value' => 'FV-2026-1921', 'evidence' => 'Číslo faktury: FV-2026-1921', 'confidence' => 'high']],
            'references' => [], 'relations' => $relations,
        ];
    }

    public function test_only_relations_with_a_literal_quote_of_a_link_target_are_sent_and_the_reasons_stay_in_the_module(): void
    {
        $result = (new Validator(self::linkingCatalog(), relations: true))->validate(self::answer([
            ['type_code' => 'smlouva', 'quote' => 'dle smlouvy ze dne 15. 6. 2026'],
            ['type_code' => 'smlouva', 'quote' => "rámcovou smlouvu\n ze dne 3. 2. 2026"],
            ['type_code' => 'smlouva', 'quote' => 'dle  smlouvy ze dne 15. 6. 2026'],
            ['type_code' => 'faktura', 'quote' => 'Číslo faktury: FV-2026-1921'],
            ['type_code' => 'objednavka', 'quote' => 'objednávky ze dne 1. 1. 2026'],
            ['type_code' => 'smlouva', 'quote' => ''],
            ['type_code' => 'smlouva', 'quote' => str_repeat('smlouva ', 30)],
            ['type_code' => 'smlouva'],
            'nonsense',
        ]), self::TEXT, false);

        $this->assertSame([
            ['type_code' => 'smlouva', 'quote' => 'dle smlouvy ze dne 15. 6. 2026'],
            ['type_code' => 'smlouva', 'quote' => 'rámcovou smlouvu ze dne 3. 2. 2026'],
        ], $result->payload()['relations'], 'The quote with its whitespace collapsed, as the text is compared.');
        $this->assertSame(['duplicate', 'not_a_link_target', 'quote_not_in_text', 'no_quote', 'quote_too_long', 'no_quote', 'not_a_link_target'], $result->droppedRelations);
        $this->assertArrayNotHasKey('dropped', $result->payload(), 'Left-out relations never go to the closed list of dropped codes.');
        $this->assertArrayNotHasKey('references', $result->payload());

        $many = array_map(fn (int $day) => ['type_code' => 'smlouva', 'quote' => "smlouvy ze dne $day. 3. 2026"], range(1, 7));
        $text = self::TEXT.implode("\n", array_column($many, 'quote'));
        $capped = (new Validator(self::linkingCatalog(), relations: true))->validate(self::answer($many), $text, false);
        $this->assertCount(Validator::MAX_RELATIONS, $capped->relations);
        $this->assertSame(['too_many', 'too_many'], $capped->droppedRelations);

        $off = (new Validator(self::linkingCatalog()))->validate(self::answer([['type_code' => 'smlouva', 'quote' => 'dle smlouvy ze dne 15. 6. 2026']]), self::TEXT, false);
        $this->assertArrayNotHasKey('relations', $off->payload(), 'Switched off: nothing is sent, whatever the model answered.');
        $this->assertSame([[], []], [$off->relations, $off->droppedRelations]);
        $none = (new Validator(self::linkingCatalog(), relations: true))->validate(self::answer([]), self::TEXT, false);
        $this->assertArrayNotHasKey('relations', $none->payload(), 'An empty list is not sent.');
    }

    public function test_a_relation_quoted_across_the_gap_of_a_shortened_text_is_dropped(): void
    {
        $text = "Faktura – daňový doklad\nČíslo faktury: FV-2026-1921\nDodávka 12 skříní do archivu dle smlouvy".PromptBuilder::GAP."ze dne 15. 6. 2026.\nNavazuje na rámcovou smlouvu ze dne 3. 2. 2026.\n";
        $relation = fn (string $quote, bool $truncated) => (new Validator(self::linkingCatalog(), relations: true))->validate(self::answer([['type_code' => 'smlouva', 'quote' => $quote]]), $text, $truncated);

        foreach (['dle smlouvy […] ze dne 15. 6. 2026', 'dle smlouvy ze dne 15. 6. 2026'] as $quote) {
            $across = $relation($quote, true);
            $this->assertSame([[], ['quote_not_in_text']], [$across->relations, $across->droppedRelations], $quote);
        }
        foreach (['do archivu dle smlouvy', 'rámcovou smlouvu ze dne 3. 2. 2026'] as $inside) {
            $kept = $relation($inside, true);
            $this->assertSame([[['type_code' => 'smlouva', 'quote' => $inside]], []], [$kept->relations, $kept->droppedRelations], 'A quote inside the start or the end of the text stays: '.$inside);
        }

        $whole = $relation('dle smlouvy […] ze dne 15. 6. 2026', false);
        $this->assertSame([[['type_code' => 'smlouva', 'quote' => 'dle smlouvy […] ze dne 15. 6. 2026']], []], [$whole->relations, $whole->droppedRelations], 'A text that was not shortened is compared as a whole, even when the document itself contains the gap.');
    }

    public function test_the_model_is_asked_for_relations_only_with_link_targets_and_the_switch_on(): void
    {
        $this->assertArrayNotHasKey('relations', OutputSchema::schema(true)['properties']);
        $schema = OutputSchema::schema(true, true);
        $this->assertSame(array_keys($schema['properties']), $schema['required'], 'Strict structured output: every property is required.');
        $this->assertSame(['type_code', 'quote'], $schema['properties']['relations']['items']['required']);
        $this->assertSame(array_keys($schema['properties']['relations']['items']['properties']), $schema['properties']['relations']['items']['required']);
        $this->assertFalse($schema['properties']['relations']['items']['additionalProperties']);

        $builder = new PromptBuilder(12000);
        $this->assertStringNotContainsString('"relations"', $builder->build(self::linkingCatalog(), self::TEXT, 'n0nce')->system);
        $this->assertStringNotContainsString('"relations"', $builder->build(Fixtures::catalog(), self::TEXT, 'n0nce', true)->system, 'Without link targets (an older core) nothing is asked.');
        $asked = $builder->build(self::linkingCatalog(), self::TEXT, 'n0nce', true);
        $this->assertStringContainsString('without their number', $asked->system);
        $this->assertStringContainsString('"link_targets"', $asked->system);

        $this->assertSame(['AI_RELATION_HINTS' => '1'], array_intersect_key(AdminSettings::toEnv(['relation_hints' => true]), ['AI_RELATION_HINTS' => 1]));
        $this->assertArrayNotHasKey('AI_RELATION_HINTS', AdminSettings::toEnv(['relation_hints' => false]));
        $this->assertSame(['relation_hints'], AdminSettings::overridden(new Config(['AI_RELATION_HINTS' => '0'])));
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/manifest.json'), true);
        $switch = array_values(array_filter($manifest['settings'], fn (array $field) => $field['key'] === 'relation_hints'))[0] ?? null;
        $this->assertSame(['boolean', false], [$switch['type'] ?? null, $switch['default'] ?? null], 'Off after an update: nothing switches itself on.');
    }

    public function test_the_worker_asks_for_relations_with_the_switch_on_and_never_calls_the_model_for_them_alone(): void
    {
        $this->contexico = new StubServer;
        $this->directory = sys_get_temp_dir().'/ai-suggest-relations-'.bin2hex(random_bytes(4));
        $store = new JobStore(':memory:');
        $types = ['data' => array_map(fn (array $type) => [...$type, 'version' => 1], self::linkingCatalog()->types)];
        $provider = new class(self::answer([['type_code' => 'smlouva', 'quote' => 'dle smlouvy ze dne 15. 6. 2026']])) implements ModelProvider
        {
            /**
             * @var list<array<string, mixed>>
             */
            public array $schemas = [];

            /**
             * @param  array<string, mixed>  $answer
             */
            public function __construct(private readonly array $answer) {}

            public function suggest(Prompt $prompt, array $schema): ProviderResult
            {
                $this->schemas[] = $schema;

                return new ProviderResult($this->answer, 10, 10, 0, 'recorded');
            }

            public function name(): string
            {
                return 'recorded';
            }

            public function isCloud(): bool
            {
                return false;
            }
        };
        $run = function (array $env, mixed $rule) use ($store, $types, $provider): ?string {
            $this->contexico?->respond([
                ['status' => 200, 'body' => ['data' => ['id' => 42, 'name' => 'faktura.pdf', 'status' => 'new', 'text_status' => 'done', 'rule_suggestion' => $rule]]],
                ['status' => 200, 'body' => $types],
                ['status' => 200, 'body' => ['data' => Fixtures::catalog()->departments]],
                ['status' => 200, 'body' => ['data' => ['text' => self::TEXT]]],
                ['status' => 200, 'body' => ['data' => []]],
            ]);
            $store->enqueue('evt_'.count($provider->schemas).'_'.(int) ($rule !== null), 42, self::NOW);
            $url = (string) $this->contexico?->url;

            return (new Processor($store, new ContexicoApi(new CurlTransport([$url], 5), $url, 'ctx_token'), $provider, new Config($env), new JobLog($this->directory, false)))->runOnce(self::NOW);
        };
        $lastPut = function (): array {
            $requests = array_values(array_filter($this->contexico?->requests() ?? [], fn (array $request) => $request['method'] === 'PUT'));

            return (array) json_decode($requests[count($requests) - 1]['body'], true);
        };

        $this->assertSame('suggested', $run([], null));
        $this->assertArrayNotHasKey('relations', $provider->schemas[0]['properties'], 'Off by default.');
        $this->assertArrayNotHasKey('relations', $lastPut());

        $this->assertSame('suggested', $run(['AI_RELATION_HINTS' => '1'], null));
        $this->assertArrayHasKey('relations', $provider->schemas[1]['properties']);
        $this->assertSame([['type_code' => 'smlouva', 'quote' => 'dle smlouvy ze dne 15. 6. 2026']], $lastPut()['relations']);
        $log = (string) file_get_contents($this->directory.'/ai-suggest.log');
        $this->assertStringContainsString('"relations":1', $log);
        $this->assertStringNotContainsString('15. 6. 2026', $log, 'Counts only, never a quote.');

        $complete = ['document_type' => ['id' => 1, 'code' => 'faktura'], 'department' => ['id' => 10, 'name' => 'Finanční'], 'fields' => ['invoice_number', 'due_date', 'amount_total', 'quantity', 'payment', 'cost_center', 'approver'], 'references' => 1];
        $this->assertSame('rules_complete', $run(['AI_RELATION_HINTS' => '1'], $complete), 'Complete rules: the model is not called for relations alone (a documented limit).');
        $this->assertCount(2, $provider->schemas);
    }

    public function test_the_evaluation_counts_relations_found_wrong_and_missing_where_they_are_expected(): void
    {
        $this->directory = sys_get_temp_dir().'/ai-eval-relations-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
        file_put_contents($this->directory.'/catalog.json', (string) json_encode(['document_types' => ['data' => self::linkingCatalog()->types], 'departments' => ['data' => Fixtures::catalog()->departments]]));
        $case = function (string $name, string $text, ?array $relations): void {
            mkdir("$this->directory/$name");
            file_put_contents("$this->directory/$name/document.txt", $text);
            file_put_contents("$this->directory/$name/expected.json", (string) json_encode(['document_type_code' => 'faktura', 'department' => 'Finanční', 'fields' => [], ...($relations === null ? [] : ['relations' => $relations])]));
        };
        $case('a', "Faktura A\ndle smlouvy ze dne 15.6.2026\n", [['type_code' => 'smlouva', 'quote' => 'dle smlouvy ze dne 15. 6. 2026']]);
        $case('b', "Faktura B\nk rámcové smlouvě ze dne 3. 2. 2026\n", [['type_code' => 'smlouva', 'quote' => 'k rámcové smlouvě ze dne 3. 2. 2026']]);
        $case('c', "Faktura C\nbez souvislosti\n", []);
        $case('d', "Faktura D\ndle objednávky ze dne 1. 1. 2026\n", null);
        $case('e', "Faktura E\nDatum vystavení: 1. 3. 2026\ndle smlouvy ze dne 1. 3. 2026\n", [['type_code' => 'smlouva', 'quote' => 'dle smlouvy ze dne 1. 3. 2026']]);
        $answer = fn (array $relations) => ['document_type_code' => 'faktura', 'department' => '', 'overall_confidence' => 'low', 'reason' => '', 'fields' => [], 'references' => [], 'relations' => $relations];
        $fake = new FakeProvider(['rules' => [
            ['contains' => 'Faktura A', 'output' => $answer([['type_code' => 'smlouva', 'quote' => 'smlouvy ze dne 15.6.2026']])],
            ['contains' => 'Faktura B', 'output' => $answer([])],
            ['contains' => 'Faktura C', 'output' => $answer([['type_code' => 'smlouva', 'quote' => 'bez souvislosti']])],
            ['contains' => 'Faktura D', 'output' => $answer([['type_code' => 'objednavka', 'quote' => 'dle objednávky ze dne 1. 1. 2026']])],
            ['contains' => 'Faktura E', 'output' => $answer([['type_code' => 'smlouva', 'quote' => 'Datum vystavení: 1. 3. 2026']])],
        ]]);

        $report = (new Evaluator($fake, 12000, relations: true))->run($this->directory);
        $this->assertSame([4, 3, 1, 2, 2], [$report['relation_cases'], $report['relations_expected'], $report['relations_found'], $report['relations_wrong'], $report['relations_missing']],
            'a found (a shorter quote of the same passage), b missing, c invented one, d has no expectation, e another passage with the same date (wrong and missing).');
        $this->assertContains('b: missing relation smlouva "k rámcové smlouvě ze dne 3. 2. 2026"', $report['errors']);
        $this->assertContains('c: wrong relation smlouva "bez souvislosti"', $report['errors']);
        $this->assertContains('e: wrong relation smlouva "Datum vystavení: 1. 3. 2026"', $report['errors']);
        $this->assertStringContainsString('Relations found:         1 of 3 expected, wrong: 2, missing: 2', Evaluator::format($report));
        $this->assertSame(0, (new Evaluator($fake, 12000))->run($this->directory)['relation_cases'], 'Not asked unless the evaluation asks for them.');
        $this->assertTrue(Evaluator::sameQuote('dle smlouvy ze dne 15. 6. 2026', 'smlouvy ze dne 15.6.2026'));
        $this->assertTrue(Evaluator::sameQuote('dle smlouvy ze dne 15. 6. 2026', 'Dodávka skříní dle smlouvy ze dne 15. 06. 2026.'), 'A longer passage that contains it.');
        $this->assertTrue(Evaluator::sameQuote('under the framework agreement dated 10 March 2026', 'framework agreement dated 10 March 2026'));
        $this->assertFalse(Evaluator::sameQuote('ze dne 15. 6. 2026', 'ze dne 16. 6. 2026'));
        foreach (['dle', 'smlouvy', '2026', 'ze dne', '15. 6. 2026', 'dle smlouvy', 'Datum vystavení: 15. 6. 2026', ''] as $part) {
            $this->assertFalse(Evaluator::sameQuote('dle smlouvy ze dne 15. 6. 2026', $part), "A lone word, a lone date or another passage is not the mention: \"$part\"");
        }
        $this->assertFalse(Evaluator::sameQuote('rámcovou smlouvu o dodávkách nábytku', 'nábytku'));
    }

    public function test_the_shipped_evaluation_cases_quote_their_relations_literally_in_czech_and_english(): void
    {
        ['catalog' => $catalog, 'cases' => $cases] = Evaluator::load(dirname(__DIR__, 2).'/eval/fixtures');
        $languages = [];
        $count = 0;
        foreach ($cases as $case) {
            foreach ($case['expected']['relations'] ?? [] as $relation) {
                $count++;
                $type = $catalog->type($case['expected']['document_type_code']);
                $this->assertContains($relation['type_code'], $type['linking'] ?? [], $case['name']);
                $this->assertStringContainsString($relation['quote'], $case['text'], $case['name'].': the quote is literal');
                $languages[] = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/eval/fixtures/'.$case['name'].'/expected.json'), true)['language'] ?? '';
            }
        }
        $this->assertSame(12, $count);
        $this->assertEqualsCanonicalizing(['cs', 'en'], array_values(array_unique($languages)));
    }
}
