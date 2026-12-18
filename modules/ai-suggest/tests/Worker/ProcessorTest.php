<?php

namespace AiSuggest\Tests\Worker;

use AiSuggest\Config\Config;
use AiSuggest\Contexico\ContexicoApi;
use AiSuggest\Http\CurlTransport;
use AiSuggest\Provider\FakeProvider;
use AiSuggest\Provider\ModelProvider;
use AiSuggest\Provider\ProviderException;
use AiSuggest\Provider\ProviderResult;
use AiSuggest\Queue\JobStore;
use AiSuggest\Suggestion\Prompt;
use AiSuggest\Tests\Fixtures;
use AiSuggest\Tests\Support\StubServer;
use AiSuggest\Worker\JobLog;
use AiSuggest\Worker\Processor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProcessorTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private StubServer $contexico;

    private JobStore $store;

    private string $directory;

    /**
     * @var list<int>
     */
    private array $slept = [];

    protected function setUp(): void
    {
        $this->contexico = new StubServer;
        $this->store = new JobStore(':memory:');
        $this->directory = sys_get_temp_dir().'/ai-suggest-worker-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->contexico->stop();
        array_map('unlink', glob($this->directory.'/*') ?: []);
        is_dir($this->directory) && rmdir($this->directory);
    }

    /**
     * @return array<string, mixed>
     */
    private static function catalogTypes(): array
    {
        return ['data' => array_map(fn (array $type) => [...$type, 'version' => 1], Fixtures::catalog()->types)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function invoiceAnswer(): array
    {
        return ['document_type_code' => 'faktura', 'department' => 'Finanční', 'overall_confidence' => 'high', 'reason' => 'Hlavička <b>Faktura</b>.', 'fields' => [
            ['key' => 'invoice_number', 'value' => 'FV-2026-1001', 'evidence' => 'Číslo faktury: FV-2026-1001', 'confidence' => 'high'],
            ['key' => 'due_date', 'value' => '2026-10-15', 'evidence' => 'Datum splatnosti: 15. 10. 2026', 'confidence' => 'medium'],
        ]];
    }

    /**
     * @param  list<array{status: int, body: mixed}>  $after  responses after item and catalogue
     * @param  array<string, mixed>|null  $types  the catalogue of types, the fixture by default
     */
    private function contexicoAnswers(mixed $ruleSuggestion, array $after, ?array $types = null): void
    {
        $this->contexico->respond([
            ['status' => 200, 'body' => ['data' => ['id' => 42, 'name' => 'faktura.pdf', 'status' => 'new', 'text_status' => 'done', 'rule_suggestion' => $ruleSuggestion]]],
            ['status' => 200, 'body' => $types ?? self::catalogTypes()],
            ['status' => 200, 'body' => ['data' => Fixtures::catalog()->departments]],
            ...$after,
        ]);
    }

    /**
     * @param  array<string, string>  $env
     */
    private function processor(ModelProvider $provider, array $env = [], bool $debug = false): Processor
    {
        return new Processor($this->store, new ContexicoApi(new CurlTransport([$this->contexico->url], 5), $this->contexico->url, 'ctx_token'), $provider, new Config($env), new JobLog($this->directory, $debug), function (int $seconds) {
            $this->slept[] = $seconds;
        });
    }

    private static function fake(): FakeProvider
    {
        return new FakeProvider(['default' => self::invoiceAnswer()]);
    }

    private function log(): string
    {
        return (string) @file_get_contents($this->directory.'/ai-suggest.log');
    }

    private static function longText(): string
    {
        return Fixtures::INVOICE.str_repeat("Položka dodávky: šroubky a matičky, balení po sto kusech.\n", 300);
    }

    public function test_a_job_reads_the_item_asks_the_model_validates_and_puts_only_the_verified_suggestion(): void
    {
        $this->store->enqueue('evt_1', 42, self::NOW);
        $this->contexicoAnswers(null, [['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]], ['status' => 200, 'body' => ['data' => []]]]);

        $this->assertSame('suggested', $this->processor(self::fake())->runOnce(self::NOW));

        $requests = $this->contexico->requests();
        $this->assertSame(['GET /api/ext/v1/inbox/42', 'GET /api/ext/v1/catalog/document-types', 'GET /api/ext/v1/catalog/departments', 'GET /api/ext/v1/inbox/42/text', 'PUT /api/ext/v1/inbox/42/suggestion'], array_map(fn (array $r) => $r['method'].' '.$r['path'], $requests));
        $this->assertSame('Bearer ctx_token', $requests[0]['headers']['authorization']);
        $put = json_decode($requests[4]['body'], true);
        $this->assertSame(['document_type_id' => 1, 'department_id' => 10, 'confidence' => 'high', 'reason' => 'Hlavička Faktura.', 'truncated' => false], array_diff_key($put, ['fields' => 1]));
        $this->assertSame(['invoice_number', 'due_date'], array_column($put['fields'], 'key'));

        $job = $this->store->recent('done')[0];
        $this->assertSame(['suggested', 'fake', 'fake', 1], [$job->result, $job->provider, $job->model, $job->attempts]);
        $this->assertSame(1, $this->store->usage(self::NOW)['day']);
        $this->assertStringContainsString('"result":"suggested"', $this->log());
        $this->assertSame([['date' => gmdate('Y-m-d', self::NOW), 'provider' => 'fake', 'model' => 'fake', 'requests' => 1, 'succeeded' => 1, 'failed' => 0]], array_map(fn (array $r) => array_diff_key($r, ['input_tokens' => 1, 'output_tokens' => 1]), $this->store->usageSince('2000-01-01')));
        foreach (['FV-2026-1001', 'Ukázková dodávka', 'ctx_token'] as $secret) {
            $this->assertStringNotContainsString($secret, $this->log(), 'The log never holds text or the token.');
        }
        $this->assertFileDoesNotExist($this->directory.'/debug-prompts.log');
        $this->assertNull($this->processor(self::fake())->runOnce(self::NOW), 'Nothing more is due.');
    }

    public function test_the_debug_log_holds_prompts_only_when_switched_on_and_starts_with_a_warning(): void
    {
        $this->store->enqueue('evt_1', 42, self::NOW);
        $this->contexicoAnswers(null, [['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]], ['status' => 200, 'body' => ['data' => []]]]);

        $this->processor(self::fake(), debug: true)->runOnce(self::NOW);

        $debug = (string) file_get_contents($this->directory.'/debug-prompts.log');
        $this->assertStringStartsWith(JobLog::WARNING, $debug);
        $this->assertStringContainsString('FV-2026-1001', $debug);
        $this->assertStringNotContainsString('FV-2026-1001', $this->log());
    }

    public function test_rules_come_first_and_excluded_departments_and_types_never_reach_the_model(): void
    {
        $never = new FakeProvider(['fail' => 'must_not_be_called']);
        $cases = [
            'rules_complete' => [['document_type' => ['id' => 2, 'code' => 'smlouva'], 'department' => ['id' => 11, 'name' => 'Obchodní'], 'fields' => ['contract_number']], []],
            'excluded_department' => [['document_type' => null, 'department' => ['id' => 10, 'name' => 'Finanční'], 'fields' => []], ['AI_EXCLUDE_DEPARTMENTS' => 'Personální, financni']],
            'excluded_type' => [['document_type' => ['id' => 2, 'code' => 'smlouva'], 'department' => null, 'fields' => []], ['AI_EXCLUDE_TYPES' => 'smlouva']],
        ];
        foreach ($cases as $expected => [$rule, $env]) {
            $this->store->enqueue('evt_'.$expected, 42, self::NOW);
            $this->contexicoAnswers($rule, []);
            $this->assertSame($expected, $this->processor($never, $env)->runOnce(self::NOW));
        }

        $this->assertSame(3, $this->store->counts()['skipped']);
        $this->assertSame(0, $this->store->usage(self::NOW)['day'], 'The model was not called.');
    }

    public function test_complete_rules_without_any_reference_of_a_linking_type_still_ask_the_model_for_the_references(): void
    {
        $types = ['data' => array_map(fn (array $type) => [...$type, 'version' => 1, 'linking' => $type['code'] === 'smlouva' ? ['faktura'] : []], Fixtures::catalog()->types)];
        $complete = ['document_type' => ['id' => 2, 'code' => 'smlouva'], 'department' => ['id' => 11, 'name' => 'Obchodní'], 'fields' => ['contract_number']];
        $never = new FakeProvider(['fail' => 'must_not_be_called']);
        foreach (['found' => [...$complete, 'references' => 1], 'older core' => $complete] as $case => $rule) {
            $this->store->enqueue('evt_'.$case, 42, self::NOW);
            $this->contexicoAnswers($rule, [], $types);
            $this->assertSame('rules_complete', $this->processor($never)->runOnce(self::NOW), $case);
        }

        $text = "Kupní smlouva č. SML-2026-0107\nNavazuje na fakturu FV-2026-1001.\n";
        $answer = ['document_type_code' => 'smlouva', 'department' => 'Obchodní', 'overall_confidence' => 'high', 'reason' => 'Smlouva.', 'summary' => '',
            'fields' => [['key' => 'contract_number', 'value' => 'SML-2026-0107', 'evidence' => 'Kupní smlouva č. SML-2026-0107', 'confidence' => 'high']],
            'references' => [
                ['type_code' => 'faktura', 'number' => 'FV-2026-1001', 'evidence' => 'Navazuje na fakturu FV-2026-1001'],
                ['type_code' => 'faktura', 'number' => 'SML-2026-0107', 'evidence' => 'Kupní smlouva č. SML-2026-0107'],
            ]];
        $this->store->enqueue('evt_none', 42, self::NOW);
        $this->contexicoAnswers([...$complete, 'references' => 0], [['status' => 200, 'body' => ['data' => ['text' => $text]]], ['status' => 200, 'body' => ['data' => []]]], $types);
        $this->assertSame('suggested', $this->processor(new FakeProvider(['default' => $answer]))->runOnce(self::NOW), 'The rules found no reference: the model is asked.');

        $requests = $this->contexico->requests();
        $put = json_decode($requests[count($requests) - 1]['body'], true);
        $this->assertSame([
            ['type_code' => 'faktura', 'number' => 'FV-2026-1001', 'evidence' => 'Navazuje na fakturu FV-2026-1001'],
            ['type_code' => 'faktura', 'number' => 'SML-2026-0107', 'evidence' => 'Kupní smlouva č. SML-2026-0107'],
        ], $put['references'], 'Both have support in the text; Contexico sets aside the own number of the contract by the settings of the type.');
        $this->assertStringContainsString('"references":2', $this->log());
        $this->assertStringNotContainsString('FV-2026-1001', $this->log(), 'Counts and codes only, never a number.');
    }

    public function test_with_exclusions_an_unclassified_item_is_skipped_unread_and_an_excluded_answer_is_not_sent(): void
    {
        $this->store->enqueue('evt_1', 42, self::NOW);
        $this->contexicoAnswers(['document_type' => ['id' => 1, 'code' => 'faktura'], 'department' => ['id' => 10, 'name' => 'Finanční'], 'fields' => ['invoice_number']], [['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]]]);

        $this->assertSame('excluded_type', $this->processor(self::fake(), ['AI_EXCLUDE_TYPES' => 'faktura '])->runOnce(self::NOW), 'Rules for faktura are excluded before the model.');

        $this->store->enqueue('evt_2', 42, self::NOW);
        $this->contexicoAnswers(['document_type' => ['id' => 1, 'code' => 'faktura'], 'department' => null, 'fields' => []], [['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]]]);
        $this->assertSame('excluded_type', $this->processor(new FakeProvider(['default' => [...self::invoiceAnswer(), 'document_type_code' => 'smlouva', 'fields' => []]]), ['AI_EXCLUDE_TYPES' => 'smlouva'])->runOnce(self::NOW));
        $this->store->enqueue('evt_3', 42, self::NOW);
        $this->contexicoAnswers(null, [['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]]]);
        $before = count($this->contexico->requests());
        $this->assertSame('unclassified', $this->processor(self::fake(), ['AI_EXCLUDE_DEPARTMENTS' => 'FINANČNÍ'])->runOnce(self::NOW), 'No rule places the item: with excluded departments it is skipped.');
        $this->assertSame(['GET /api/ext/v1/inbox/42', 'GET /api/ext/v1/catalog/document-types', 'GET /api/ext/v1/catalog/departments'], array_map(fn (array $r) => $r['method'].' '.$r['path'], array_slice($this->contexico->requests(), $before)), 'Its text is not read.');
        $this->assertSame(1, $this->store->usage(self::NOW)['day'], 'The model answered once (evt_2), that answer was dropped.');

        $this->store->enqueue('evt_4', 42, self::NOW);
        $this->contexicoAnswers(['document_type' => ['id' => 1, 'code' => 'faktura'], 'department' => ['id' => 11, 'name' => 'Obchodní'], 'fields' => ['invoice_number']], [['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]]]);
        $this->assertSame('excluded_department', $this->processor(self::fake(), ['AI_EXCLUDE_DEPARTMENTS' => 'FINANČNÍ'])->runOnce(self::NOW), 'The rules place the item in Obchodní, the model answers Finanční.');
        $this->assertSame(2, $this->store->usage(self::NOW)['day']);
        $this->assertNotContains('PUT', array_column($this->contexico->requests(), 'method'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>|null, 1: array<string, string>, 2: string}>
     */
    public static function exclusionRules(): array
    {
        $winners = [
            'no rule' => null,
            'allowed type without a department' => ['document_type' => ['id' => 1, 'code' => 'faktura'], 'department' => null, 'fields' => []],
            'allowed type and department' => ['document_type' => ['id' => 1, 'code' => 'faktura'], 'department' => ['id' => 10, 'name' => 'Finanční'], 'fields' => []],
            'allowed type, excluded department' => ['document_type' => ['id' => 1, 'code' => 'faktura'], 'department' => ['id' => 12, 'name' => 'Personální'], 'fields' => []],
            'excluded type, allowed department' => ['document_type' => ['id' => 2, 'code' => 'smlouva'], 'department' => ['id' => 10, 'name' => 'Finanční'], 'fields' => []],
            'excluded type without a department' => ['document_type' => ['id' => 2, 'code' => 'smlouva'], 'department' => null, 'fields' => []],
        ];
        $settings = [
            'nothing excluded' => ['AI_EXCLUDE_DEPARTMENTS' => ' , ', 'AI_EXCLUDE_TYPES' => ''],
            'departments' => ['AI_EXCLUDE_DEPARTMENTS' => 'personalni ODDĚLENÍ, PERSONÁLNÍ'],
            'types' => ['AI_EXCLUDE_TYPES' => 'Smlouva'],
            'departments and types' => ['AI_EXCLUDE_DEPARTMENTS' => 'Personální', 'AI_EXCLUDE_TYPES' => 'smlouva'],
        ];
        $expected = [
            'no rule' => ['suggested', 'unclassified', 'unclassified', 'unclassified'],
            'allowed type without a department' => ['suggested', 'unclassified', 'suggested', 'unclassified'],
            'allowed type and department' => ['suggested', 'suggested', 'suggested', 'suggested'],
            'allowed type, excluded department' => ['suggested', 'excluded_department', 'suggested', 'excluded_department'],
            'excluded type, allowed department' => ['suggested', 'suggested', 'excluded_type', 'excluded_type'],
            'excluded type without a department' => ['suggested', 'unclassified', 'excluded_type', 'excluded_type'],
        ];
        $cases = [];
        foreach ($winners as $winner => $rule) {
            foreach (array_keys($settings) as $column => $setting) {
                $cases["$winner, $setting"] = [$rule, $settings[$setting], $expected[$winner][$column]];
            }
        }

        return $cases;
    }

    /**
     * @param  array<string, mixed>|null  $rule
     * @param  array<string, string>  $env
     */
    #[DataProvider('exclusionRules')]
    public function test_the_rule_of_the_core_decides_whether_the_text_is_read_and_sent(?array $rule, array $env, string $expected): void
    {
        $this->store->enqueue('evt_1', 42, self::NOW);
        $this->contexicoAnswers($rule, [['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]], ['status' => 200, 'body' => ['data' => []]]]);

        $this->assertSame($expected, $this->processor(self::fake(), $env)->runOnce(self::NOW));

        $sent = $expected === 'suggested';
        $this->assertSame($sent, in_array('/api/ext/v1/inbox/42/text', array_column($this->contexico->requests(), 'path'), true), 'The text is read only for the model.');
        $this->assertSame($sent ? 1 : 0, $this->store->usage(self::NOW)['day']);
        $this->assertSame($sent ? 'done' : 'skipped', $this->store->find(1)?->status);
    }

    public function test_stale_items_are_skipped_and_empty_or_unusable_answers_are_not_sent(): void
    {
        $this->store->enqueue('evt_1', 42, self::NOW);
        $this->contexico->respond([['status' => 409, 'body' => []]]);
        $this->assertSame('stale_409', $this->processor(self::fake())->runOnce(self::NOW));

        $this->store->enqueue('evt_2', 42, self::NOW);
        $this->contexicoAnswers(null, [['status' => 200, 'body' => ['data' => ['text' => "  \n"]]]]);
        $this->assertSame('empty_text', $this->processor(self::fake())->runOnce(self::NOW));

        $this->store->enqueue('evt_3', 42, self::NOW);
        $this->contexicoAnswers(null, [['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]]]);
        $this->assertSame('no_valid_type', $this->processor(new FakeProvider(['default' => [...self::invoiceAnswer(), 'document_type_code' => 'invented']]))->runOnce(self::NOW));

        $this->assertSame(['done' => 1, 'skipped' => 2], array_intersect_key($this->store->counts(), ['skipped' => 1, 'done' => 1]));
        $this->assertNotContains('PUT', array_column($this->contexico->requests(), 'method'));
    }

    public function test_temporary_failures_are_retried_with_a_growing_delay_then_fail_permanent_ones_fail_at_once(): void
    {
        $this->store->enqueue('evt_1', 42, self::NOW);
        $this->contexico->respond([['status' => 503, 'body' => []]]);
        $processor = $this->processor(self::fake());

        $now = self::NOW;
        foreach ([30, 60, 120, 240] as $delay) {
            $this->assertSame('retry:contexico_503', $processor->runOnce($now));
            $this->assertNull($processor->runOnce($now + $delay - 1));
            $now += $delay;
        }
        $this->assertSame('contexico_503', $processor->runOnce($now), 'The fifth attempt fails for good.');
        $this->assertSame(5, $this->store->recent('failed')[0]->attempts);

        $this->store->enqueue('evt_2', 43, self::NOW);
        $this->contexicoAnswers(null, [['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]]]);
        $permanent = new class implements ModelProvider
        {
            public function suggest(Prompt $prompt, array $schema): ProviderResult
            {
                throw ProviderException::permanent('invalid_output');
            }

            public function name(): string
            {
                return 'broken';
            }

            public function isCloud(): bool
            {
                return false;
            }
        };
        $this->assertSame('invalid_output', $this->processor($permanent)->runOnce($now));
        $this->assertSame(['broken', 1, 0, 1], (fn (array $r) => [$r['provider'], $r['requests'], $r['succeeded'], $r['failed']])($this->store->usageSince('2000-01-01')[0]), 'A failed model call is counted as failed.');

        $this->store->enqueue('evt_3', 44, self::NOW);
        $this->contexico->respond([['status' => 403, 'body' => []]]);
        $this->assertSame('contexico_403', $this->processor(self::fake())->runOnce($now));
        $this->assertSame(3, $this->store->counts()['failed']);
    }

    public function test_a_temporarily_failing_put_is_repeated_in_place_without_a_second_model_call(): void
    {
        $text = ['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]];
        $this->store->enqueue('evt_1', 42, self::NOW);
        $this->contexicoAnswers(null, [$text, ['status' => 503, 'body' => []], ['status' => 429, 'body' => []], ['status' => 200, 'body' => ['data' => []]]]);

        $this->assertSame('suggested', $this->processor(self::fake())->runOnce(self::NOW));
        $this->assertSame([1, 3], $this->slept);
        $this->assertSame(1, $this->store->usage(self::NOW)['day'], 'One model call for three PUT attempts.');
        $this->assertSame(3, count(array_filter($this->contexico->requests(), fn (array $r) => $r['method'] === 'PUT')));

        $this->store->enqueue('evt_2', 43, self::NOW);
        $this->contexicoAnswers(null, [$text, ['status' => 503, 'body' => []]]);
        $this->assertSame('retry:contexico_503', $this->processor(self::fake())->runOnce(self::NOW), 'Still down after the in-place attempts: the job is retried later.');

        $this->store->enqueue('evt_3', 44, self::NOW);
        $this->contexicoAnswers(null, [$text, ['status' => 409, 'body' => []]]);
        $this->slept = [];
        $this->assertSame('stale_409', $this->processor(self::fake())->runOnce(self::NOW));
        $this->assertSame([], $this->slept, 'A stale item is not retried.');
    }

    public function test_an_exhausted_limit_postpones_the_job_until_the_window_frees(): void
    {
        $this->store->recordCall(self::NOW - 600, 100);
        $this->store->enqueue('evt_1', 42, self::NOW);
        $this->contexicoAnswers(null, []);

        $this->assertSame('waiting_limit', $this->processor(self::fake(), ['AI_MAX_REQUESTS_PER_HOUR' => '1'])->runOnce(self::NOW));
        $job = $this->store->recent('waiting_limit')[0];
        $this->assertSame([self::NOW - 600 + 3600, 0], [$job->nextAttemptAt, $job->attempts]);

        $this->store->enqueue('evt_2', 43, self::NOW);
        $this->contexicoAnswers(null, []);
        $this->processor(self::fake(), ['AI_MAX_TOKENS_PER_DAY' => '100'])->runOnce(self::NOW);
        $this->assertSame(self::NOW - 600 + 86400, $this->store->find(2)?->nextAttemptAt);
        $this->assertStringContainsString('"result":"waiting_limit"', $this->log());
    }

    public function test_an_unexpected_error_fails_only_that_job(): void
    {
        $this->store->enqueue('evt_1', 42, self::NOW);
        $this->contexicoAnswers(null, [['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]]]);
        $exploding = new class implements ModelProvider
        {
            public function suggest(Prompt $prompt, array $schema): ProviderResult
            {
                throw new \LogicException('boom with secret text');
            }

            public function name(): string
            {
                return 'exploding';
            }

            public function isCloud(): bool
            {
                return false;
            }
        };

        $this->assertSame('internal_error:LogicException', $this->processor($exploding)->runOnce(self::NOW));
        $this->assertStringNotContainsString('secret text', $this->log());
    }

    public function test_the_job_line_after_the_model_call_counts_the_whole_text_and_says_whether_the_model_saw_only_part_of_it(): void
    {
        $long = self::longText();
        foreach (['evt_long' => $long, 'evt_short' => Fixtures::INVOICE] as $event => $text) {
            $this->store->enqueue($event, 42, self::NOW);
            $this->contexicoAnswers(null, [['status' => 200, 'body' => ['data' => ['text' => $text]]], ['status' => 200, 'body' => ['data' => []]]]);
            $this->assertSame('suggested', $this->processor(self::fake())->runOnce(self::NOW), $event);
        }

        $line = fn (int $job, bool $truncated, int $chars) => ['at' => gmdate('c', self::NOW), 'job' => $job, 'item_id' => 42, 'provider' => 'fake', 'model' => 'fake', 'tokens' => $this->store->find($job)?->tokens, 'duration_ms' => 0, 'attempt' => 1, 'status' => 'done', 'result' => 'suggested', 'dropped' => null, 'truncated' => $truncated, 'text_chars' => $chars];
        $this->assertSame([$line(1, true, mb_strlen($long)), $line(2, false, mb_strlen(Fixtures::INVOICE))], array_map(fn (string $entry) => json_decode($entry, true), explode("\n", trim($this->log()))));
        $this->assertGreaterThan(12000, mb_strlen($long), 'Longer than the default limit of the fake provider.');
        $this->assertNotSame(strlen($long), mb_strlen($long), 'Characters, not bytes.');
        $this->assertStringNotContainsString('šroubky', $this->log(), 'A count and a flag, never text.');
    }

    public function test_a_model_that_times_out_on_a_long_text_leaves_the_count_and_the_flag_on_every_retry_and_on_the_failure(): void
    {
        $long = self::longText();
        $this->store->enqueue('evt_1', 42, self::NOW);
        $processor = $this->processor(new FakeProvider(['fail' => 'timeout']));

        $now = self::NOW;
        foreach ([30, 60, 120, 240, 0] as $delay) {
            $this->contexicoAnswers(null, [['status' => 200, 'body' => ['data' => ['text' => $long]]]]);
            $processor->runOnce($now);
            $now += $delay;
        }

        $lines = array_map(fn (string $entry) => json_decode($entry, true), explode("\n", trim($this->log())));
        $this->assertCount(5, $lines);
        $this->assertSame(['at' => gmdate('c', self::NOW), 'job' => 1, 'item_id' => 42, 'provider' => 'fake', 'attempt' => 1, 'result' => 'retry:timeout', 'next_attempt' => gmdate('c', self::NOW + 30), 'truncated' => true, 'text_chars' => mb_strlen($long)], $lines[0]);
        $this->assertSame(['at' => gmdate('c', $now), 'job' => 1, 'item_id' => 42, 'provider' => 'fake', 'model' => null, 'tokens' => 0, 'duration_ms' => 0, 'attempt' => 5, 'status' => 'failed', 'result' => 'timeout', 'dropped' => null, 'truncated' => true, 'text_chars' => mb_strlen($long)], $lines[4]);
    }

    public function test_lines_written_before_the_model_call_carry_no_count_and_contexico_errors_after_it_do(): void
    {
        $text = ['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]];
        $complete = ['document_type' => ['id' => 2, 'code' => 'smlouva'], 'department' => ['id' => 11, 'name' => 'Obchodní'], 'fields' => ['contract_number']];
        $runs = [
            'rules_complete' => fn () => $this->contexicoAnswers($complete, []),
            'empty_text' => fn () => $this->contexicoAnswers(null, [['status' => 200, 'body' => ['data' => ['text' => "  \n"]]]]),
            'stale_409' => fn () => $this->contexico->respond([['status' => 409, 'body' => []]]),
            'stale_404' => fn () => $this->contexicoAnswers(null, [$text, ['status' => 404, 'body' => []]]),
            'retry:contexico_503' => fn () => $this->contexicoAnswers(null, [$text, ['status' => 503, 'body' => []]]),
        ];
        foreach ($runs as $expected => $answers) {
            $this->store->enqueue('evt_'.$expected, 42, self::NOW);
            $answers();
            $this->assertSame($expected, $this->processor(self::fake())->runOnce(self::NOW));
        }
        $this->store->enqueue('evt_wait', 42, self::NOW);
        $this->contexicoAnswers(null, []);
        $this->assertSame('waiting_limit', $this->processor(self::fake(), ['AI_MAX_REQUESTS_PER_HOUR' => '1'])->runOnce(self::NOW));

        $counted = ['truncated' => false, 'text_chars' => mb_strlen(Fixtures::INVOICE)];
        $lines = array_map(fn (string $entry) => (array) json_decode($entry, true), explode("\n", trim($this->log())));
        $this->assertSame([
            ['rules_complete', []],
            ['empty_text', []],
            ['stale_409', []],
            ['stale_404', $counted],
            ['retry:contexico_503', $counted],
            ['waiting_limit', []],
        ], array_map(fn (array $line) => [$line['result'], array_intersect_key($line, $counted)], $lines));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function refusals(): array
    {
        return [
            'excluded by the settings of the module' => ['item_excluded', 'excluded_by_core', 'skipped'],
            'not placed by the rules' => ['item_unclassified', 'unclassified_by_core', 'skipped'],
            'another refusal' => ['scope_missing', 'contexico_403', 'failed'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_text_refused_by_the_core_is_never_retried_nor_sent_to_the_model(string $code, string $result, string $status): void
    {
        $this->store->enqueue('evt_1', 42, self::NOW);
        $this->contexicoAnswers(null, [['status' => 403, 'body' => ['error' => ['code' => $code, 'message' => 'Refused.']]]]);
        $never = new FakeProvider(['fail' => 'must_not_be_called']);

        $this->assertSame($result, $this->processor($never)->runOnce(self::NOW));
        $this->assertNull($this->processor($never)->runOnce(self::NOW + 86400), 'Nothing is due later: no retry.');
        $job = $this->store->find(1);
        $this->assertSame([$status, $result, 1], [$job?->status, $job?->result, $job?->attempts]);
        $this->assertSame([], $this->store->usageSince('2000-01-01'), 'The model was not called.');
        $this->assertNotContains('PUT', array_column($this->contexico->requests(), 'method'));
    }

    public function test_skips_by_the_exclusions_come_before_the_limit_and_carry_no_count_unless_the_model_was_called(): void
    {
        $refusal = fn (string $code) => ['status' => 403, 'body' => ['error' => ['code' => $code, 'message' => 'Refused.']]];
        $this->store->recordCall(self::NOW - 600, 100);
        $this->store->enqueue('evt_unclassified', 42, self::NOW);
        $this->contexicoAnswers(null, []);
        $this->assertSame('unclassified', $this->processor(self::fake(), ['AI_EXCLUDE_TYPES' => 'smlouva', 'AI_MAX_REQUESTS_PER_HOUR' => '1'])->runOnce(self::NOW), 'Skipped, not postponed by the exhausted limit.');

        foreach (['item_excluded' => 'excluded_by_core', 'item_unclassified' => 'unclassified_by_core'] as $code => $expected) {
            $this->store->enqueue('evt_'.$code, 42, self::NOW);
            $this->contexicoAnswers(null, [$refusal($code)]);
            $this->assertSame($expected, $this->processor(self::fake())->runOnce(self::NOW), $code);
        }
        $this->store->enqueue('evt_put', 42, self::NOW);
        $this->contexicoAnswers(null, [['status' => 200, 'body' => ['data' => ['text' => Fixtures::INVOICE]]], $refusal('item_excluded')]);
        $this->assertSame('excluded_by_core', $this->processor(self::fake())->runOnce(self::NOW), 'The rules changed between the text and the PUT.');
        $this->assertSame([], $this->slept, 'A refused PUT is not repeated in place.');
        $this->assertCount(1, array_filter($this->contexico->requests(), fn (array $r) => $r['method'] === 'PUT'));
        $this->assertSame(2, $this->store->usage(self::NOW)['day'], 'The call recorded before and the one before the refused PUT.');

        $counted = ['truncated' => false, 'text_chars' => mb_strlen(Fixtures::INVOICE)];
        $lines = array_map(fn (string $entry) => (array) json_decode($entry, true), explode("\n", trim($this->log())));
        $this->assertSame([
            ['unclassified', 'skipped', []],
            ['excluded_by_core', 'skipped', []],
            ['unclassified_by_core', 'skipped', []],
            ['excluded_by_core', 'skipped', $counted],
        ], array_map(fn (array $line) => [$line['result'], $line['status'], array_intersect_key($line, $counted)], $lines));
    }

    public function test_by_default_anthropic_gets_a_whole_long_contract_and_ollama_its_first_and_last_twelve_thousand_characters(): void
    {
        $contract = (string) file_get_contents(dirname(__DIR__, 2).'/eval/fixtures/104-smlouva-dlouha-hodnoty-uprostred/document.txt');
        $length = mb_strlen($contract);
        $this->assertTrue($length > 28000 && $length < 32000, "A contract of about 30 000 characters: $length");
        $answer = ['document_type_code' => 'smlouva', 'department' => 'Obchodní', 'overall_confidence' => 'high', 'reason' => 'Smlouva.', 'fields' => [
            ['key' => 'contract_number', 'value' => 'SPB-2026-0418', 'evidence' => 'č. SPB-2026-0418', 'confidence' => 'high'],
        ]];
        $recording = new class(new ProviderResult($answer, 100, 10, 0, 'm')) implements ModelProvider
        {
            private ?Prompt $prompt = null;

            public function __construct(private readonly ProviderResult $result) {}

            public function take(): ?Prompt
            {
                [$prompt, $this->prompt] = [$this->prompt, null];

                return $prompt;
            }

            public function suggest(Prompt $prompt, array $schema): ProviderResult
            {
                $this->prompt = $prompt;

                return $this->result;
            }

            public function name(): string
            {
                return 'recording';
            }

            public function isCloud(): bool
            {
                return false;
            }
        };

        $cases = ['anthropic' => [false, $length], 'ollama' => [true, 12000], 'openai-compatible' => [true, 12000]];
        foreach ($cases as $provider => [$truncated, $chars]) {
            $this->store->enqueue('evt_'.$provider, 42, self::NOW);
            $this->contexicoAnswers(null, [['status' => 200, 'body' => ['data' => ['text' => $contract]]], ['status' => 200, 'body' => ['data' => []]]]);
            $this->assertSame('suggested', $this->processor($recording, ['AI_PROVIDER' => $provider, 'AI_MODEL' => 'm'])->runOnce(self::NOW), $provider);

            $prompt = $recording->take();
            $this->assertNotNull($prompt, $provider);
            $this->assertSame($truncated, $prompt->truncated, $provider);
            $this->assertSame($truncated ? null : $contract, $truncated ? null : $prompt->text, $provider.': the contract exactly as it is.');
            $this->assertTrue(mb_strlen($prompt->text) <= $chars && mb_strlen($prompt->text) >= $chars - 400, $provider.': '.mb_strlen($prompt->text).' characters (cut at a line or a space at most 200 back and forward).');
            foreach (['1 286 400,00 Kč', '31. 3. 2029'] as $middle) {
                $this->assertSame(! $truncated, str_contains($prompt->text, $middle), "$provider: the price and the validity in the middle of the contract");
            }
            $requests = $this->contexico->requests();
            $put = json_decode($requests[count($requests) - 1]['body'] ?? '', true);
            $this->assertSame($truncated, $put['truncated'] ?? null, $provider.': the flag for the core');
            $line = (array) json_decode((string) array_slice(explode("\n", trim($this->log())), -1)[0], true);
            $this->assertSame([$truncated, $length], [$line['truncated'] ?? null, $line['text_chars'] ?? null], $provider.': the line of the log');
        }

        $this->store->enqueue('evt_set', 42, self::NOW);
        $this->contexicoAnswers(null, [['status' => 200, 'body' => ['data' => ['text' => $contract]]], ['status' => 200, 'body' => ['data' => []]]]);
        $this->processor($recording, ['AI_PROVIDER' => 'anthropic', 'AI_MAX_INPUT_CHARS' => '500'])->runOnce(self::NOW);
        $set = $recording->take();
        $this->assertNotNull($set);
        $this->assertTrue($set->truncated);
        $this->assertTrue(mb_strlen($set->text) <= 2000 && mb_strlen($set->text) >= 1600, 'A value set below the range is raised to 2 000.');
    }
}
