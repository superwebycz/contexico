<?php

namespace AiSuggest\Eval;

use AiSuggest\Catalog\Catalog;
use AiSuggest\Provider\ModelProvider;
use AiSuggest\Provider\ProviderException;
use AiSuggest\Suggestion\OutputSchema;
use AiSuggest\Suggestion\PromptBuilder;
use AiSuggest\Suggestion\ReferenceRules;
use AiSuggest\Suggestion\ValidationResult;
use AiSuggest\Suggestion\Validator;
use AiSuggest\Text\Folding;

/**
 * Measures the configured provider on a set of documents with known answers (bin/ai-suggest eval). The answer
 * that counts is what passes the validator, i.e. what Contexico would receive. No promise about accuracy:
 * the point is to measure on your own documents and compare models.
 *
 * Fixture directory: catalog.json ({"document_types": <GET /catalog/document-types>, "departments":
 * <GET /catalog/departments>}) and one sub-directory per document with document.txt and expected.json
 * ({"document_type_code": "", "department": "", "fields": {"key": value}}; "" = nothing should be suggested;
 * optional "summary_keywords": ["…"] = the summary should mention at least one of them; optional "references":
 * [{"type_code": "…", "number": "…"}] = the numbers of other documents the text cites, Contexico 0.18 — counted as
 * found or wrong by type and canonical number; optional "tolerated" = numbers the text shows as references but
 * Contexico sets aside for data the model never sees (e.g. the IČO field of the document), neither wrong nor missing;
 * the references the validator let through are in the report for the cases with "references"; optional "relations":
 * [{"type_code": "…", "quote": "…"}] = other documents the text mentions without a number, Contexico 0.19 — counted
 * as found, wrong or missing by type and quote when the evaluation asks for them, see sameQuote()).
 */
final class Evaluator
{
    public const UNVERIFIABLE = ['no_evidence', 'evidence_not_in_text', 'evidence_too_long'];

    /**
     * @param  bool  $relations  ask for mentions of other documents without a number, as with Návrhy souvislostí on
     */
    public function __construct(private readonly ModelProvider $provider, private readonly int $maxInputChars, private readonly int $evidenceMax = 200, private readonly bool $relations = false) {}

    /**
     * @return array{catalog: Catalog, cases: list<array{name: string, text: string, expected: array{document_type_code: string, department: string, fields: array<string, mixed>, summary_keywords: list<string>, references: list<array{type_code: string, number: string}>|null, tolerated: list<array{type_code: string, number: string}>, relations: list<array{type_code: string, quote: string}>|null}}>}
     *
     * @throws EvalException
     */
    public static function load(string $directory): array
    {
        $catalogFile = rtrim($directory, '/').'/catalog.json';
        $catalog = is_file($catalogFile) ? json_decode((string) file_get_contents($catalogFile), true) : null;
        if (! is_array($catalog) || ! is_array($catalog['document_types'] ?? null) || ! is_array($catalog['departments'] ?? null)) {
            throw new EvalException("$catalogFile is missing or is not {\"document_types\": …, \"departments\": …}.");
        }

        $cases = [];
        foreach (glob(rtrim($directory, '/').'/*', GLOB_ONLYDIR) ?: [] as $case) {
            $name = basename($case);
            $expected = is_file("$case/expected.json") ? json_decode((string) file_get_contents("$case/expected.json"), true) : null;
            if (! is_file("$case/document.txt") || ! is_array($expected) || ! is_string($expected['document_type_code'] ?? null) || ! is_string($expected['department'] ?? null) || ! is_array($expected['fields'] ?? null)) {
                throw new EvalException("$name: needs document.txt and expected.json with document_type_code, department and fields.");
            }
            $keywords = array_values(array_filter((array) ($expected['summary_keywords'] ?? []), fn (mixed $keyword) => is_string($keyword) && trim($keyword) !== ''));
            $references = is_array($expected['references'] ?? null) ? self::references($expected['references']) : null;
            $tolerated = is_array($expected['tolerated'] ?? null) ? self::references($expected['tolerated']) : [];
            $relations = is_array($expected['relations'] ?? null) ? self::relations($expected['relations']) : null;
            $cases[] = ['name' => $name, 'text' => (string) file_get_contents("$case/document.txt"), 'expected' => ['document_type_code' => $expected['document_type_code'], 'department' => $expected['department'], 'fields' => $expected['fields'], 'summary_keywords' => $keywords, 'references' => $references, 'tolerated' => $tolerated, 'relations' => $relations]];
        }
        if ($cases === []) {
            throw new EvalException("$directory contains no documents.");
        }

        return ['catalog' => Catalog::fromApi($catalog['document_types'], $catalog['departments']), 'cases' => $cases];
    }

    /**
     * @return array{provider: string, model: string, documents: int, type_accuracy: float, department_accuracy: float, field_accuracy: float, unverifiable_share: float, summary_cases: int, summary_keyword_share: float, reference_cases: int, references_expected: int, reference_share: float, references_wrong: int, relation_cases: int, relations_expected: int, relations_found: int, relations_wrong: int, relations_missing: int, average_ms: float, average_tokens: float, errors: list<string>, references: array<string, list<array{type_code: string, number: string, evidence: string}>>}
     *
     * @throws EvalException
     */
    public function run(string $directory): array
    {
        ['catalog' => $catalog, 'cases' => $cases] = self::load($directory);
        $builder = new PromptBuilder($this->maxInputChars);
        $relations = $this->relations && $catalog->hasLinking();
        $validator = new Validator($catalog, $this->evidenceMax, relations: $relations);
        $totals = ['type' => 0, 'department' => 0, 'fields' => 0, 'expected_fields' => 0, 'proposed' => 0, 'unverifiable' => 0, 'summary_cases' => 0, 'summary_ok' => 0, 'reference_cases' => 0, 'references_expected' => 0, 'references_found' => 0, 'references_wrong' => 0,
            'relation_cases' => 0, 'relations_expected' => 0, 'relations_found' => 0, 'relations_wrong' => 0, 'relations_missing' => 0, 'ms' => 0, 'tokens' => 0, 'calls' => 0];
        $errors = [];
        $extracted = [];
        $model = '';

        foreach ($cases as $case) {
            $prompt = $builder->build($catalog, $case['text'], relations: $relations);
            $failed = false;
            try {
                $result = $this->provider->suggest($prompt, OutputSchema::schema($catalog->hasLinking(), $relations));
                $model = $result->model;
                $totals['ms'] += $result->durationMs;
                $totals['tokens'] += $result->inputTokens + $result->outputTokens;
                $totals['calls']++;
                $validated = $validator->validate($result->output, $prompt->text, $prompt->truncated);
                $proposed = is_array($result->output) && is_array($result->output['fields'] ?? null) ? count($result->output['fields']) : 0;
            } catch (ProviderException $e) {
                $errors[] = $case['name'].': '.$e->code_;
                $validated = ValidationResult::skipped('provider_error');
                $proposed = 0;
                $failed = true;
            }

            $expected = $case['expected'];
            $type = $validated->documentTypeCode ?? '';
            $names = array_column($catalog->departments, 'name', 'id');
            $department = $validated->departmentId === null ? '' : ($names[$validated->departmentId] ?? '');
            $totals['type'] += (int) ($type === $expected['document_type_code']);
            $totals['department'] += (int) ($department === $expected['department']);
            if ($type !== $expected['document_type_code']) {
                $errors[] = $case['name'].': type "'.$type.'" instead of "'.$expected['document_type_code'].'"';
            }

            $got = array_column($validated->fields, 'value', 'key');
            $missing = [];
            $wrong = [];
            foreach ($expected['fields'] as $key => $value) {
                $totals['expected_fields']++;
                if (! array_key_exists($key, $got)) {
                    $missing[] = $key;
                } elseif (self::same($value, $got[$key])) {
                    $totals['fields']++;
                } else {
                    $wrong[] = $key;
                }
            }
            if (! $failed && $missing !== []) {
                $errors[] = $case['name'].': missing fields '.implode(', ', $missing);
            }
            if (! $failed && $wrong !== []) {
                $errors[] = $case['name'].': wrong fields '.implode(', ', $wrong);
            }
            if ($expected['summary_keywords'] !== []) {
                $totals['summary_cases']++;
                $summary = Folding::normalize((string) $validated->summary);
                $mentioned = $summary !== '' && array_filter($expected['summary_keywords'], fn (string $keyword) => str_contains($summary, Folding::normalize($keyword))) !== [];
                $totals['summary_ok'] += (int) $mentioned;
                if (! $mentioned) {
                    $errors[] = $case['name'].': the summary mentions none of the expected keywords';
                }
            }
            if ($expected['references'] !== null) {
                $extracted[$case['name']] = $validated->references;
                $key = fn (array $reference) => $reference['type_code'].' '.ReferenceRules::canonical($reference['number']);
                $wanted = array_values(array_unique(array_map($key, $expected['references'])));
                $tolerated = array_map($key, $expected['tolerated']);
                $got = array_values(array_diff(array_map($key, $validated->references), $tolerated));
                $totals['reference_cases']++;
                $totals['references_expected'] += count($wanted);
                $totals['references_found'] += count(array_intersect($wanted, $got));
                $totals['references_wrong'] += count(array_diff($got, $wanted));
                foreach (array_diff($got, $wanted) as $wrong) {
                    $errors[] = $case['name'].': wrong reference '.$wrong;
                }
                foreach (array_diff($wanted, $got) as $missing) {
                    $errors[] = $case['name'].': missing reference '.$missing;
                }
            }
            if ($relations && $expected['relations'] !== null) {
                $totals['relation_cases']++;
                $totals['relations_expected'] += count($expected['relations']);
                $matched = [];
                foreach ($validated->relations as $relation) {
                    $hit = null;
                    foreach ($expected['relations'] as $index => $wanted) {
                        if (! isset($matched[$index]) && $wanted['type_code'] === $relation['type_code'] && self::sameQuote($wanted['quote'], $relation['quote'])) {
                            $hit = $index;
                            break;
                        }
                    }
                    if ($hit === null) {
                        $totals['relations_wrong']++;
                        $errors[] = $case['name'].': wrong relation '.$relation['type_code'].' "'.$relation['quote'].'"';
                    } else {
                        $matched[$hit] = true;
                    }
                }
                $totals['relations_found'] += count($matched);
                foreach ($expected['relations'] as $index => $wanted) {
                    if (! isset($matched[$index])) {
                        $totals['relations_missing']++;
                        $errors[] = $case['name'].': missing relation '.$wanted['type_code'].' "'.$wanted['quote'].'"';
                    }
                }
            }
            $totals['proposed'] += $proposed;
            $totals['unverifiable'] += count(array_filter($validated->dropped, fn (string $reason) => in_array($reason, self::UNVERIFIABLE, true)));
        }

        $count = count($cases);
        $share = fn (int $part, int $whole) => $whole === 0 ? 0.0 : round(100 * $part / $whole, 1);

        return [
            'provider' => $this->provider->name(),
            'model' => $model,
            'documents' => $count,
            'type_accuracy' => $share($totals['type'], $count),
            'department_accuracy' => $share($totals['department'], $count),
            'field_accuracy' => $share($totals['fields'], $totals['expected_fields']),
            'unverifiable_share' => $share($totals['unverifiable'], $totals['proposed']),
            'summary_cases' => $totals['summary_cases'],
            'summary_keyword_share' => $share($totals['summary_ok'], $totals['summary_cases']),
            'reference_cases' => $totals['reference_cases'],
            'references_expected' => $totals['references_expected'],
            'reference_share' => $share($totals['references_found'], $totals['references_expected']),
            'references_wrong' => $totals['references_wrong'],
            'relation_cases' => $totals['relation_cases'],
            'relations_expected' => $totals['relations_expected'],
            'relations_found' => $totals['relations_found'],
            'relations_wrong' => $totals['relations_wrong'],
            'relations_missing' => $totals['relations_missing'],
            'average_ms' => $totals['calls'] === 0 ? 0.0 : round($totals['ms'] / $totals['calls'], 1),
            'average_tokens' => $totals['calls'] === 0 ? 0.0 : round($totals['tokens'] / $totals['calls'], 1),
            'errors' => $errors,
            'references' => $extracted,
        ];
    }

    /**
     * @param  array<mixed>  $given
     * @return list<array{type_code: string, number: string}>
     */
    private static function references(array $given): array
    {
        $references = [];
        foreach ($given as $reference) {
            if (is_array($reference) && is_string($reference['type_code'] ?? null) && is_string($reference['number'] ?? null)) {
                $references[] = ['type_code' => $reference['type_code'], 'number' => $reference['number']];
            }
        }

        return $references;
    }

    /**
     * @param  array<mixed>  $given
     * @return list<array{type_code: string, quote: string}>
     */
    private static function relations(array $given): array
    {
        $relations = [];
        foreach ($given as $relation) {
            if (is_array($relation) && is_string($relation['type_code'] ?? null) && is_string($relation['quote'] ?? null)) {
                $relations[] = ['type_code' => $relation['type_code'], 'quote' => $relation['quote']];
            }
        }

        return $relations;
    }

    /**
     * The quote of a relation names the expected passage, compared as words and numbers (case, diacritics, punctuation
     * and leading zeros aside, so "15. 6. 2026" is "15.6.2026"): it contains the expected quote, or it is a part of it
     * that keeps every number of it and at least half of its letters ("smlouvy ze dne 15.6.2026" for "dle smlouvy ze
     * dne 15. 6. 2026"; never a lone word, a lone date or another passage with the same date).
     */
    public static function sameQuote(string $expected, string $actual): bool
    {
        $tokens = fn (string $text) => array_map(fn (string $token) => ctype_digit($token) ? (ltrim($token, '0') ?: '0') : $token,
            preg_match_all('/\p{L}+|\d+/u', Folding::fold($text), $found) > 0 ? $found[0] : []);
        [$wanted, $got] = [$tokens($expected), $tokens($actual)];
        if ($wanted === [] || $got === []) {
            return false;
        }
        $line = fn (array $list) => ' '.implode(' ', $list).' ';
        if (str_contains($line($got), $line($wanted))) {
            return true;
        }
        $numbers = fn (array $list) => array_values(array_filter($list, 'ctype_digit'));
        $letters = fn (array $list) => mb_strlen(implode('', array_diff($list, $numbers($list))));

        return str_contains($line($wanted), $line($got)) && $numbers($got) === $numbers($wanted) && 2 * $letters($got) >= $letters($wanted);
    }

    /**
     * Exact match after normalization: case, diacritics and whitespace for text, numeric value and currency
     * for amounts, numeric value for numbers.
     */
    public static function same(mixed $expected, mixed $actual): bool
    {
        if (is_array($expected)) {
            return is_array($actual) && self::same($expected['value'] ?? null, $actual['value'] ?? null) && ($expected['currency'] ?? null) === ($actual['currency'] ?? null);
        }
        if (is_int($expected) || is_float($expected)) {
            return (is_int($actual) || is_float($actual)) && abs($expected - $actual) < 0.0001;
        }

        return is_scalar($expected) && is_scalar($actual) && Folding::normalize((string) $expected) === Folding::normalize((string) $actual);
    }

    /**
     * @param  array{provider: string, model: string, documents: int, type_accuracy: float, department_accuracy: float, field_accuracy: float, unverifiable_share: float, summary_cases: int, summary_keyword_share: float, reference_cases: int, references_expected: int, reference_share: float, references_wrong: int, relation_cases: int, relations_expected: int, relations_found: int, relations_wrong: int, relations_missing: int, average_ms: float, average_tokens: float, errors: list<string>, references: array<string, list<array{type_code: string, number: string, evidence: string}>>}  $report
     */
    public static function format(array $report): string
    {
        $lines = [
            sprintf('Provider: %s, model: %s, documents: %d', $report['provider'], $report['model'] !== '' ? $report['model'] : '-', $report['documents']),
            sprintf('Document type correct:   %5.1f %%', $report['type_accuracy']),
            sprintf('Department correct:      %5.1f %%', $report['department_accuracy']),
            sprintf('Field values correct:    %5.1f %%', $report['field_accuracy']),
            sprintf('Unverifiable (dropped):  %5.1f %% of proposed fields', $report['unverifiable_share']),
            ...($report['summary_cases'] > 0 ? [sprintf('Summary with a keyword:  %5.1f %% of %d documents with keywords', $report['summary_keyword_share'], $report['summary_cases'])] : []),
            ...($report['reference_cases'] > 0 ? [sprintf('References found:        %5.1f %% of %d expected, wrong: %d', $report['reference_share'], $report['references_expected'], $report['references_wrong'])] : []),
            ...($report['relation_cases'] > 0 ? [sprintf('Relations found:         %d of %d expected, wrong: %d, missing: %d', $report['relations_found'], $report['relations_expected'], $report['relations_wrong'], $report['relations_missing'])] : []),
            sprintf('Average time: %.0f ms, average tokens: %.0f', $report['average_ms'], $report['average_tokens']),
        ];
        if ($report['errors'] !== []) {
            $lines[] = 'Mistakes and errors:';
            foreach ($report['errors'] as $error) {
                $lines[] = '  - '.$error;
            }
        }

        return implode("\n", $lines)."\n";
    }
}
