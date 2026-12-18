<?php

namespace AiSuggest\Provider;

use AiSuggest\Suggestion\Prompt;
use AiSuggest\Text\Folding;

/**
 * Deterministic provider for tests, evaluation and scenarios only (no network, no keys). The fixture is a
 * list of rules {"contains": "...", "output": {...}}; the first rule whose text occurs in the document wins,
 * otherwise "default". It answers whatever the fixture says — including deliberately malicious output — so
 * that the validation can be tested. Refuses to run in production (see ProviderFactory).
 *
 * Words for a document type (Contexico 0.19) have their own rules under "linking_words" (matched against the type
 * description); without them the answer is derived from the description: the type name in lower case and its code,
 * "<name> č." and "<name> No." as own labels and "<target name> č." for each target type.
 *
 * @phpstan-type DocumentSection array{rules?: list<array{question_contains?: string, text_contains?: string, output: mixed}>, default?: mixed, delay_ms?: int, fail?: string}
 */
final class FakeProvider implements ModelProvider
{
    /**
     * The longest answer time a fixture may ask for (delay_ms): a slow model for measuring the module, never longer than
     * the core waits for the filter assistant.
     */
    public const MAX_DELAY_MS = 15000;

    /**
     * The longest answer time the sections "document_summary" and "document_question" may ask for (their own delay_ms):
     * Contexico waits up to 60 s for AI u dokladu (0.25), longer than for the other questions.
     */
    public const MAX_DOCUMENT_DELAY_MS = 60000;

    /**
     * @param  array{rules?: list<array{contains: string, output: mixed}>, default?: mixed, fail?: string, delay_ms?: int, linking_words?: array{rules?: list<array{contains: string, output: mixed}>, default?: mixed}, filter_assistant?: array{rules?: list<array{contains: string, output: mixed}>, default?: mixed}, document_summary?: DocumentSection, document_question?: DocumentSection}  $fixture
     * @param  (\Closure(int): void)|null  $sleep  usleep() unless a test replaces it (microseconds)
     */
    public function __construct(private readonly array $fixture, private readonly ?\Closure $sleep = null) {}

    public static function fromFile(string $path): self
    {
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return new self(is_array($decoded) ? $decoded : []);
    }

    public function name(): string
    {
        return 'fake';
    }

    public function isCloud(): bool
    {
        return false;
    }

    public function suggest(Prompt $prompt, array $schema): ProviderResult
    {
        $section = match ($prompt->task) {
            Prompt::DOCUMENT_SUMMARY => $this->fixture['document_summary'] ?? [],
            Prompt::DOCUMENT_QUESTION => $this->fixture['document_question'] ?? [],
            default => null,
        };
        $sleep = $this->sleep ?? usleep(...);
        if ($section !== null && is_int($section['delay_ms'] ?? null) && $section['delay_ms'] > 0) {
            $sleep(min(self::MAX_DOCUMENT_DELAY_MS, $section['delay_ms']) * 1000);
        } elseif (is_int($this->fixture['delay_ms'] ?? null) && $this->fixture['delay_ms'] > 0) {
            $sleep(min(self::MAX_DELAY_MS, $this->fixture['delay_ms']) * 1000);
        }
        if (isset($this->fixture['fail'])) {
            throw ProviderException::temporary($this->fixture['fail']);
        }
        if ($section !== null) {
            if (isset($section['fail'])) {
                throw ProviderException::temporary($section['fail']);
            }

            return new ProviderResult($this->document($section, $prompt), (int) ceil(mb_strlen($prompt->user) / 4), 50, 0, 'fake');
        }
        if ($prompt->task === Prompt::LINKING_WORDS) {
            return new ProviderResult($this->linkingWords($prompt->text), (int) ceil(mb_strlen($prompt->user) / 4), 50, 0, 'fake');
        }
        if ($prompt->task === Prompt::FILTER_ASSISTANT) {
            return new ProviderResult($this->filterAssistant($prompt->text), (int) ceil(mb_strlen($prompt->user) / 4), 50, 0, 'fake');
        }

        $output = $this->fixture['default'] ?? ['document_type_code' => '', 'department' => '', 'fields' => [], 'overall_confidence' => 'low', 'reason' => ''];
        foreach ($this->fixture['rules'] ?? [] as $rule) {
            if (str_contains($prompt->text, $rule['contains'])) {
                $output = $rule['output'];
                break;
            }
        }

        return new ProviderResult($output, (int) ceil(mb_strlen($prompt->user) / 4), 50, 0, 'fake');
    }

    /**
     * Filters for a question (Contexico 0.23): the first rule of "filter_assistant" whose text occurs in the question
     * wins, otherwise its "default", otherwise a proposal without any filter.
     */
    private function filterAssistant(string $question): mixed
    {
        $fixture = $this->fixture['filter_assistant'] ?? [];
        foreach ($fixture['rules'] ?? [] as $rule) {
            if (str_contains($question, $rule['contains'])) {
                return $rule['output'];
            }
        }

        return array_key_exists('default', $fixture) ? $fixture['default'] : ['document_type_id' => 0, 'department_id' => 0, 'status' => '', 'partner' => '', 'without_partner' => false, 'created' => ['period' => '', 'from' => '', 'to' => ''], 'fields' => []];
    }

    /**
     * The summary of a document or the answer to a question about it (Contexico 0.25): the first rule of the section
     * whose conditions all hold wins — "question_contains" occurs in the question, "text_contains" in the data and file
     * texts the model sees (a rule without conditions always holds) — otherwise its "default". Without either, a summary
     * is the beginning of the document and an answer says it is not in the document. The output is returned as written,
     * citations included, also one the core cannot verify.
     *
     * @param  DocumentSection  $section
     */
    private function document(array $section, Prompt $prompt): mixed
    {
        foreach ($section['rules'] ?? [] as $rule) {
            if ((! isset($rule['question_contains']) || str_contains($prompt->text, $rule['question_contains'])) && (! isset($rule['text_contains']) || str_contains($prompt->document, $rule['text_contains']))) {
                return $rule['output'];
            }
        }
        if (array_key_exists('default', $section)) {
            return $section['default'];
        }

        return $prompt->task === Prompt::DOCUMENT_SUMMARY
            ? ['summary' => mb_substr(Folding::collapse($prompt->document), 0, 300)]
            : ['answer' => '', 'found' => false, 'citations' => []];
    }

    private function linkingWords(string $description): mixed
    {
        $fixture = $this->fixture['linking_words'] ?? [];
        foreach ($fixture['rules'] ?? [] as $rule) {
            if (str_contains($description, $rule['contains'])) {
                return $rule['output'];
            }
        }
        if (array_key_exists('default', $fixture)) {
            return $fixture['default'];
        }
        $decoded = json_decode($description, true);
        $type = is_array($decoded) ? $decoded : [];
        $name = is_string($type['name'] ?? null) ? $type['name'] : '';
        $targets = is_array($type['targets'] ?? null) ? $type['targets'] : [];

        return [
            'search_words' => [mb_strtolower($name), is_string($type['code'] ?? null) ? $type['code'] : ''],
            'own_labels' => [$name.' č.', $name.' No.'],
            'targets' => array_map(fn (mixed $target) => ['code' => is_array($target) ? (string) ($target['code'] ?? '') : '', 'labels' => [(is_array($target) ? (string) ($target['name'] ?? '') : '').' č.']], $targets),
        ];
    }
}
