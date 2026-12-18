<?php

namespace AiSuggest\Tests\Settings;

use AiSuggest\Config\Config;
use AiSuggest\Http\CurlTransport;
use AiSuggest\Provider\AnthropicProvider;
use AiSuggest\Provider\ProviderException;
use AiSuggest\Queue\JobStore;
use AiSuggest\Settings\AdminSettings;
use AiSuggest\Settings\LinkingWords;
use AiSuggest\Settings\SettingsEndpoint;
use AiSuggest\Suggestion\Prompt;
use AiSuggest\Tests\Support\StubServer;
use AiSuggest\Webhook\Receiver;
use AiSuggest\Webhook\Signature;
use PHPUnit\Framework\TestCase;

/**
 * Contexico 0.19, Návrh slov pro typ: POST /linking-words answers proposals of search words and labels for one
 * document type from the type description only, within a shorter limit than Contexico waits, the cost limits and the
 * size Contexico accepts; the call is counted like a call of the worker.
 */
final class LinkingWordsTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private JobStore $store;

    private string $directory;

    protected function setUp(): void
    {
        $this->store = new JobStore(':memory:');
        $this->directory = sys_get_temp_dir().'/ai-suggest-words-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
    }

    /**
     * @param  array<string, string>  $env
     */
    private function words(array $env = [], ?\Closure $transport = null): LinkingWords
    {
        return new LinkingWords(new Config(['AI_PROVIDER' => 'fake', 'AI_ENV' => 'testing', ...$env]), $this->store, $transport);
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array<string, string>
     */
    private function fixture(array $fixture): array
    {
        file_put_contents($this->directory.'/fake.json', (string) json_encode($fixture));

        return ['AI_FAKE_FIXTURE' => $this->directory.'/fake.json'];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function question(array $extra = []): array
    {
        return [
            'document_type' => ['name' => 'Přijatá faktura', 'code' => 'prijata_faktura', 'fields' => [['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text'], ['key' => 'order_number', 'name' => 'Číslo objednávky', 'data_type' => 'text']]],
            'search_words' => ['faktura', 'smlouvy'],
            'own_labels' => ['Číslo faktury'],
            'targets' => [['name' => 'Objednávka', 'code' => 'objednavka', 'labels' => ['Číslo objednávky']]],
            'limits' => ['seconds' => 30, 'bytes' => 65536],
            'settings' => [],
            ...$extra,
        ];
    }

    /**
     * @return array{name: string, code: string, fields: list<array{key: string, name: string, data_type: string}>, search_words: list<string>, own_labels: list<string>, targets: list<array{code: string, name: string, labels: list<string>}>}
     */
    private function asked(): array
    {
        $question = LinkingWords::question(self::question());
        $this->assertNotNull($question);

        return $question;
    }

    public function test_the_fake_provider_proposes_deterministic_words_and_the_call_is_counted_like_the_worker(): void
    {
        $answer = $this->words()->handle(self::question(), self::NOW);

        $this->assertSame(['status' => 'ok', 'search_words' => ['přijatá faktura', 'prijata_faktura'], 'own_labels' => ['Přijatá faktura č.', 'Přijatá faktura No.'], 'targets' => [['code' => 'objednavka', 'labels' => ['Objednávka č.']]]], $answer);
        $this->assertSame($answer, $this->words()->handle(self::question(), self::NOW + 1), 'Deterministic.');
        $usage = $this->store->usageSince('2000-01-01');
        $this->assertSame(['fake', 'fake', 2, 2, 0], [$usage[0]['provider'], $usage[0]['model'], $usage[0]['requests'], $usage[0]['succeeded'], $usage[0]['failed']]);
        $this->assertSame(2, $this->store->usage(self::NOW + 1)['day'], 'The calls count against the cost limits of the worker.');
    }

    public function test_proposals_are_cleaned_lengths_duplicates_todays_values_markup_and_only_the_targets_asked_about(): void
    {
        $output = [
            'search_words' => ['a', str_repeat('x', 41), 'Smlouva', 'smlouva', 'SMLOUVY', '<b>contract</b>', 42, "bi\u{202E}di", '  purchase   order ', 'Faktura'],
            'own_labels' => ['Invoice No.', 'invoice no.', 'ČÍSLO FAKTURY', str_repeat('č', 81), 'č'],
            'targets' => [['code' => 'neznamy', 'labels' => ['Cizí č.']], ['code' => 'objednavka', 'labels' => ['Číslo objednávky', 'PO number']], ['code' => 'objednavka', 'labels' => ['Your PO', 'po number']], 'x', ['code' => 'objednavka']],
            'documents' => ['ignored'],
        ];
        $answer = $this->words($this->fixture(['linking_words' => ['default' => $output]]))->handle(self::question(), self::NOW);

        $this->assertSame(['Smlouva', 'contract', 'bi di', 'purchase order'], $answer['search_words']);
        $this->assertSame(['Invoice No.'], $answer['own_labels']);
        $this->assertSame([['code' => 'objednavka', 'labels' => ['PO number', 'Your PO']]], $answer['targets']);
        $this->assertArrayNotHasKey('documents', $answer);

        $many = $this->words($this->fixture(['linking_words' => ['default' => ['search_words' => array_map(fn (int $i) => 'slovo'.$i, range(1, 60)), 'own_labels' => [], 'targets' => []]]]))->handle(self::question(), self::NOW);
        $this->assertCount(LinkingWords::MAX_WORDS, $many['search_words']);
        $rule = $this->words($this->fixture(['linking_words' => ['rules' => [['contains' => 'prijata_faktura', 'output' => ['search_words' => ['přijatka'], 'own_labels' => [], 'targets' => []]]]]]))->handle(self::question(), self::NOW);
        $this->assertSame(['přijatka'], $rule['search_words'], 'Rules match the type description.');
        $this->assertSame(['search_words' => [], 'own_labels' => [], 'targets' => []], LinkingWords::clean('not an object', $this->asked()));
    }

    public function test_the_schema_is_strict_and_the_model_sees_only_the_type_description(): void
    {
        $schema = LinkingWords::schema(['objednavka']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame(['search_words', 'own_labels', 'targets'], $schema['required']);
        $this->assertFalse($schema['properties']['targets']['items']['additionalProperties']);
        $this->assertSame(['objednavka'], $schema['properties']['targets']['items']['properties']['code']['enum']);
        $this->assertArrayNotHasKey('enum', LinkingWords::schema([])['properties']['targets']['items']['properties']['code']);

        $question = LinkingWords::question(self::question(['settings' => ['anthropic_api_key' => 'sk-tajny'], 'documents' => [['text' => 'Text cizího dokladu']], 'document_type' => ['name' => 'Faktura <i>', 'code' => 'faktura', 'fields' => [['key' => 'x', 'name' => 'X', 'data_type' => 'text', 'value' => 'tajné']], 'text' => 'obsah']]));
        $this->assertNotNull($question);
        $this->assertSame(['name', 'code', 'fields', 'search_words', 'own_labels', 'targets'], array_keys($question));
        $this->assertSame([['key' => 'x', 'name' => 'X', 'data_type' => 'text']], $question['fields']);
        $prompt = LinkingWords::prompt($question, 'n0nce');
        $this->assertSame(Prompt::LINKING_WORDS, $prompt->task);
        $this->assertSame("<type-n0nce>\n".$prompt->text."\n</type-n0nce>", $prompt->user);
        foreach (['sk-tajny', 'cizího dokladu', 'tajné', 'obsah', '<i>'] as $leak) {
            $this->assertStringNotContainsString($leak, $prompt->system.$prompt->user, $leak);
        }
        $this->assertStringNotContainsString('n0nce', LinkingWords::prompt(['name' => 'n0nce', 'code' => 'x', 'fields' => [], 'search_words' => [], 'own_labels' => [], 'targets' => []], 'n0nce')->text, 'The type cannot close its own block.');
        $this->assertNull(LinkingWords::question(['document_type' => ['name' => '', 'code' => 'x']]));
        $this->assertSame(['status' => 'error', 'error' => 'invalid_question', 'message' => 'Otázka nenese typ dokumentu.'], $this->words()->handle(['settings' => []], self::NOW));
    }

    public function test_switch_cost_limits_configuration_and_provider_failures_are_answered_as_errors(): void
    {
        $this->assertSame('disabled', $this->words()->handle(self::question(['settings' => ['linking_words' => false]]), self::NOW)['error']);
        $this->assertSame('disabled', $this->words(['AI_LINKING_WORDS' => '0'])->handle(self::question(['settings' => ['linking_words' => true]]), self::NOW)['error'], 'The module\'s .env wins.');
        $this->assertSame('ok', $this->words()->handle(self::question(['settings' => ['linking_words' => true]]), self::NOW)['status']);

        $this->store->recordCall(self::NOW, 10);
        $limited = $this->words(['AI_MAX_REQUESTS_PER_HOUR' => '2'])->handle(self::question(), self::NOW);
        $this->assertSame(['error', 'limit_reached'], [$limited['status'], $limited['error']]);
        $this->assertSame(2, $this->store->usage(self::NOW)['day'], 'No model call over the limit.');

        $this->assertSame(['status' => 'error', 'error' => 'not_configured', 'message' => 'Vyberte model.'], $this->words(['AI_PROVIDER' => 'ollama'])->handle(self::question(), self::NOW));
        $failed = $this->words($this->fixture(['fail' => 'http_503']))->handle(self::question(), self::NOW);
        $this->assertSame(['error', 'provider_error', 'Poskytovatel má výpadek; zkuste to za chvíli.'], [$failed['status'], $failed['error'], $failed['message']]);
        $this->assertSame(1, array_sum(array_column($this->store->usageSince('2000-01-01'), 'failed')), 'A failed call is counted as failed.');

        foreach (['refusal' => 'Model odpověď odmítl.', 'output_truncated' => 'Odpověď modelu se nevešla do limitu délky.', 'invalid_json' => 'Model vrátil neplatnou odpověď; zkuste to znovu nebo zvolte jiný model.',
            'empty_output' => 'Model vrátil neplatnou odpověď; zkuste to znovu nebo zvolte jiný model.', 'invalid_response' => 'Poskytovatel vrátil neplatnou odpověď.'] as $code => $message) {
            $this->assertSame($message, SettingsEndpoint::explain($code), $code);
        }
        $stub = new StubServer;
        try {
            $stub->respond([['status' => 200, 'body' => ['message' => ['content' => 'not json']]]]);
            $invalid = $this->words(['AI_PROVIDER' => 'ollama', 'AI_BASE_URL' => $stub->url, 'AI_MODEL' => 'm'])->handle(self::question(), self::NOW);
            $this->assertSame(['status' => 'error', 'error' => 'provider_error', 'message' => SettingsEndpoint::explain('invalid_json')], $invalid, 'An invalid answer of the model is not reported as a network problem.');
        } finally {
            $stub->stop();
        }
    }

    public function test_the_provider_comes_from_the_settings_in_the_question_when_the_env_has_none(): void
    {
        $words = new LinkingWords(new Config(['AI_ENV' => 'testing']), $this->store);
        $stub = new StubServer;
        try {
            $stub->respond([['status' => 200, 'body' => ['model' => 'm', 'message' => ['content' => '{"search_words":["faktury"],"own_labels":[],"targets":[]}'], 'prompt_eval_count' => 7, 'eval_count' => 3]]]);
            $answer = $words->handle(self::question(['settings' => ['provider' => 'ollama', 'ollama_base_url' => $stub->url, 'model' => 'm']]), self::NOW);

            $this->assertSame(['status' => 'ok', 'search_words' => ['faktury'], 'own_labels' => [], 'targets' => []], $answer);
            $requests = $stub->requests();
            $this->assertCount(1, $requests);
            $this->assertSame('/api/chat', $requests[0]['path']);
            $this->assertSame('m', json_decode($requests[0]['body'], true)['model'] ?? null);
            $this->assertSame([['ollama', 'm', 1, 7, 3]], array_map(fn (array $row) => [$row['provider'], $row['model'], $row['succeeded'], $row['input_tokens'], $row['output_tokens']], $this->store->usageSince('2000-01-01')));

            $cloud = $words->handle(self::question(['settings' => ['provider' => 'anthropic', 'anthropic_api_key' => 'sk-test', 'model' => 'm']]), self::NOW);
            $this->assertSame(['status' => 'error', 'error' => 'not_configured', 'message' => 'Cloud vyžaduje potvrzení „Rozumím, že text příchozích položek i dokladů jde poskytovateli mimo moji síť“.'], $cloud, 'A cloud provider needs the confirmation from the settings.');
            $this->assertSame(['status' => 'error', 'error' => 'not_configured', 'message' => 'Vyberte model.'], $words->handle(self::question(), self::NOW), 'Without settings nothing is configured.');
            $this->assertCount(1, $stub->requests());
            $this->assertSame(1, $this->store->usage(self::NOW)['day'], 'Only the one call was made.');
        } finally {
            $stub->stop();
        }
    }

    public function test_the_model_gets_less_time_than_contexico_and_running_out_is_an_error(): void
    {
        $this->assertSame(25, LinkingWords::timeout(30, new Config([])));
        $this->assertSame(5, LinkingWords::timeout(10, new Config([])));
        $this->assertSame(1, LinkingWords::timeout(3, new Config([])));
        $this->assertSame(8, LinkingWords::timeout(30, new Config(['AI_TIMEOUT' => '8'])));
        $this->assertSame(15, LinkingWords::timeout(30, new Config([]), 10.4), 'The time spent before the model call counts against the limit.');
        $this->assertSame(14, LinkingWords::timeout(30, new Config([]), 10.6));
        $this->assertSame(1, LinkingWords::timeout(30, new Config([]), 29.0));

        $given = [];
        $record = function (Config $config, int $timeout) use (&$given) {
            $given[] = $timeout;

            return new CurlTransport([$config->baseUrl()], $timeout);
        };
        $this->words([], $record)->handle(self::question(), self::NOW);
        $this->words([], $record)->handle(self::question(['limits' => []]), self::NOW);
        $this->words([], $record)->handle(self::question(), self::NOW, microtime(true) - 10);
        $this->assertSame([25, 25, 15], $given, 'Contexico waits 30 s; without the limit the module assumes it; a request that arrived 10 s ago leaves the model what is left of 25 s.');

        $stub = new StubServer;
        try {
            $stub->respond([['status' => 200, 'body' => ['message' => ['content' => '{}']], 'delay' => 3]]);
            $slow = $this->words(['AI_PROVIDER' => 'ollama', 'AI_BASE_URL' => $stub->url, 'AI_MODEL' => 'm'])->handle(self::question(['limits' => ['seconds' => 7, 'bytes' => 65536]]), self::NOW);
            $this->assertSame(['status' => 'error', 'error' => 'timeout', 'message' => 'Model neodpověděl do 2 s.'], $slow);
            $this->assertSame([['ollama', 'm', 1]], array_values(array_map(fn (array $row) => [$row['provider'], $row['model'], $row['failed']], array_filter($this->store->usageSince('2000-01-01'), fn (array $row) => $row['failed'] > 0))));

            $stub->respond([['status' => 200, 'body' => [], 'delay' => 3]]);
            try {
                (new AnthropicProvider(new CurlTransport([$stub->url], 1), $stub->url, 'k', 'm'))->suggest(LinkingWords::prompt($this->asked()), LinkingWords::schema([]));
                $this->fail('timeout');
            } catch (ProviderException $e) {
                $this->assertSame(['timeout', true], [$e->code_, $e->temporary]);
            }
        } finally {
            $stub->stop();
        }
    }

    public function test_the_answer_fits_into_the_size_contexico_accepts(): void
    {
        $labels = array_map(fn (int $i) => str_repeat('č', 70).$i, range(1, 20));
        $answer = ['status' => 'ok', 'search_words' => ['smlouva', 'smlouvy'], 'own_labels' => $labels, 'targets' => [['code' => 'a', 'labels' => $labels], ['code' => 'b', 'labels' => $labels]]];

        $fitted = LinkingWords::fit($answer, 20000);
        $this->assertLessThanOrEqual(20000, strlen((string) json_encode($fitted)));
        $this->assertSame([['code' => 'a', 'labels' => $labels]], array_slice($fitted['targets'], 0, 1), 'The last proposals go first.');
        $this->assertSame($labels, $fitted['own_labels']);
        $this->assertSame(['status' => 'ok', 'search_words' => [], 'own_labels' => [], 'targets' => []], LinkingWords::fit($answer, 10));
        $this->assertSame($answer, LinkingWords::fit($answer, 65536 * 4));

        $big = $this->words($this->fixture(['linking_words' => ['default' => ['search_words' => [], 'own_labels' => $labels, 'targets' => [['code' => 'objednavka', 'labels' => $labels]]]]]))->handle(self::question(['limits' => ['seconds' => 30, 'bytes' => 5000]]), self::NOW);
        $this->assertLessThanOrEqual(5000, strlen((string) json_encode($big)));
        $this->assertSame('ok', $big['status']);
    }

    public function test_the_receiver_answers_signed_questions_about_words_only_with_a_handler(): void
    {
        $seen = [];
        $receiver = new Receiver($this->store, 'whsec_x', null, function (array $payload, int $now) use (&$seen) {
            $seen[] = [$payload['document_type']['code'] ?? null, $now];

            return ['status' => 'ok'];
        });
        $body = (string) json_encode(self::question());

        $answer = $receiver->handle('POST', '/linking-words', ['x-contexico-signature' => Signature::sign('whsec_x', self::NOW, $body)], $body, self::NOW);
        $this->assertSame([200, '{"status":"ok"}'], [$answer['status'], $answer['body']]);
        $this->assertSame([['prijata_faktura', self::NOW]], $seen);
        $this->assertSame(401, $receiver->handle('POST', '/linking-words', ['x-contexico-signature' => 'nope'], $body, self::NOW)['status']);
        $this->assertSame(401, $receiver->handle('POST', '/linking-words', ['x-contexico-signature' => Signature::sign('whsec_x', self::NOW - 301, $body)], $body, self::NOW)['status']);
        $large = str_repeat('x', Receiver::MAX_BODY + 1);
        $this->assertSame(413, $receiver->handle('POST', '/linking-words', ['x-contexico-signature' => Signature::sign('whsec_x', self::NOW, $large)], $large, self::NOW)['status']);
        $this->assertSame(405, $receiver->handle('GET', '/linking-words', [], '', self::NOW)['status']);
        $this->assertSame(404, $receiver->handle('POST', '/options', ['x-contexico-signature' => Signature::sign('whsec_x', self::NOW, $body)], $body, self::NOW)['status'], 'Only the routes with a handler.');
        $this->assertSame(404, (new Receiver($this->store, 'whsec_x'))->handle('POST', '/linking-words', ['x-contexico-signature' => Signature::sign('whsec_x', self::NOW, $body)], $body, self::NOW)['status']);
        $this->assertCount(1, $seen);
    }

    public function test_the_switch_comes_from_the_administration_and_the_manifest_declares_the_capability(): void
    {
        $this->assertSame('0', AdminSettings::toEnv(['linking_words' => false])['AI_LINKING_WORDS']);
        $this->assertSame('1', AdminSettings::toEnv(['linking_words' => true])['AI_LINKING_WORDS']);
        $this->assertArrayNotHasKey('AI_LINKING_WORDS', AdminSettings::toEnv([]));
        $this->assertSame(['linking_words'], AdminSettings::overridden(new Config(['AI_LINKING_WORDS' => '1'])));

        $manifest = (array) json_decode((string) file_get_contents(dirname(__DIR__, 2).'/manifest.json'), true);
        $this->assertContains(['key' => 'linking_words', 'setting' => 'linking_words'], $manifest['capabilities']);
        $field = array_column((array) $manifest['settings'], null, 'key')['linking_words'];
        $this->assertSame(['boolean', true], [$field['type'], $field['default']], 'On by default: nothing is spent until the administrator clicks.');
    }
}
