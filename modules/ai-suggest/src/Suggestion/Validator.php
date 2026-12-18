<?php

namespace AiSuggest\Suggestion;

use AiSuggest\Catalog\Catalog;
use AiSuggest\Text\Folding;

/**
 * The deciding layer between the model and Contexico. Whatever the model returned (including the result of a
 * prompt injection), only this survives: a document type from the catalogue, a department from the catalogue,
 * and field values of that type that convert by their data type and are quoted literally from the text the
 * model was given; numbers of other documents only as described in references(), and mentions of other documents
 * without a number only as described in relations(). Everything else is dropped; nothing is invented.
 */
final class Validator
{
    public const REASON_MAX = 200;

    public const SUMMARY_MAX = 600;

    public const SUMMARY_MIN = 10;

    public const MAX_REFERENCES = 10;

    public const MAX_RELATIONS = 5;

    /**
     * What counts as a tag in a summary or an answer of the model: an element (<b>, </p>, <br/>, <a href="…">), a
     * comment or a declaration; the same as Summary::TAGS of Contexico. A comparison sign is no tag ("<5 %", ">3 %"),
     * unlike for strip_tags, which deletes everything from "<" to the next ">".
     */
    public const TAGS = '/<[!?][^<>]*>|<\/?[a-z][a-z0-9-]*(?:\s[^<>]*)?\/?>/iu';

    /**
     * @param  bool  $relations  whether the administrator switched Návrhy souvislostí on (otherwise relations are never sent)
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly int $evidenceMax = 200,
        private readonly float $requiredRatio = 0.5,
        private readonly bool $relations = false,
    ) {}

    /**
     * @param  mixed  $output  decoded JSON from the provider
     * @param  string  $text  exactly the document text the model saw (after shortening)
     */
    public function validate(mixed $output, string $text, bool $truncated): ValidationResult
    {
        if (! is_array($output)) {
            return ValidationResult::skipped('invalid_output');
        }

        $type = $this->catalog->type(is_string($output['document_type_code'] ?? null) ? trim($output['document_type_code']) : '');
        if ($type === null) {
            return ValidationResult::skipped('no_valid_type');
        }

        $dropped = [];
        $department = null;
        $departmentName = is_string($output['department'] ?? null) ? trim($output['department']) : '';
        if ($departmentName !== '') {
            $department = $this->catalog->department($departmentName);
            if ($department === null) {
                $dropped['department'] = 'unknown_department';
            }
        }

        $haystack = implode("\n", array_map(Folding::collapse(...), $truncated ? explode(PromptBuilder::GAP, $text) : [$text]));
        $rules = new ValueRules($this->catalog);
        $byKey = array_column($type['fields'], null, 'key');
        $fields = [];

        foreach (is_array($output['fields'] ?? null) ? $output['fields'] : [] as $field) {
            $key = is_array($field) && is_string($field['key'] ?? null) ? $field['key'] : '';
            $problem = match (true) {
                $key === '' => 'invalid_field',
                isset($fields[$key]) => 'duplicate_key',
                ! isset($byKey[$key]) => 'not_a_field_of_type',
                default => null,
            };
            if ($problem === null) {
                $evidence = is_string($field['evidence'] ?? null) ? Folding::collapse($field['evidence']) : '';
                $value = is_scalar($field['value'] ?? null) ? $rules->convert($byKey[$key], (string) $field['value']) : null;
                if ($value === null && $byKey[$key]['data_type'] === 'amount' && is_scalar($field['value'] ?? null) && $rules->knownCurrency((string) $field['value']) === null) {
                    $currency = $rules->knownCurrency($evidence);
                    $value = $currency === null ? null : $rules->convert($byKey[$key], $field['value'].' '.$currency);
                }
                $problem = match (true) {
                    $evidence === '' => 'no_evidence',
                    mb_strlen($evidence) > $this->evidenceMax => 'evidence_too_long',
                    ! str_contains($haystack, $evidence) => 'evidence_not_in_text',
                    $value === null => 'invalid_value',
                    default => null,
                };
            }
            if ($problem !== null) {
                $dropped[isset($byKey[$key]) ? $key : '#'.count($dropped)] = $problem;

                continue;
            }
            $confidence = in_array($field['confidence'] ?? null, OutputSchema::CONFIDENCE, true) ? $field['confidence'] : 'low';
            $fields[$key] = ['key' => $key, 'value' => $value, 'evidence' => $evidence, 'confidence' => $confidence];
        }

        [$references, $droppedReferences] = $this->references($output['references'] ?? null, $type, $haystack, $text, $truncated);
        [$relations, $droppedRelations] = $this->relations ? $this->relations($output['relations'] ?? null, $type, $haystack) : [[], []];

        return new ValidationResult(
            status: 'suggest',
            reason: null,
            documentTypeId: $type['id'],
            documentTypeCode: $type['code'],
            departmentId: $department['id'] ?? null,
            fields: array_values($fields),
            dropped: $dropped,
            confidence: $this->confidence($output['overall_confidence'] ?? null, $type, $fields),
            explanation: self::cleanReason($output['reason'] ?? null),
            truncated: $truncated,
            summary: self::cleanSummary($output['summary'] ?? null),
            references: $references,
            droppedReferences: $droppedReferences,
            relations: $relations,
            droppedRelations: $droppedRelations,
        );
    }

    /**
     * Numbers of other documents the text cites: only types the chosen type links to, an evidence quoted literally from
     * the text, the number as a whole token of the text inside that quote (on its line, as Contexico reads it), a number
     * by the rules of Contexico's linking, no duplicates, at most MAX_REFERENCES. The number is sent as the text writes
     * it. Whether it is the document's own number decides Contexico by the settings of the type.
     *
     * @param  array{linking: list<string>}  $type
     * @return array{0: list<array{type_code: string, number: string, evidence: string}>, 1: list<string>}
     */
    private function references(mixed $given, array $type, string $haystack, string $text, bool $truncated): array
    {
        $kept = [];
        $dropped = [];
        $parts = $truncated ? explode(PromptBuilder::GAP, $text) : [$text];
        foreach (is_array($given) ? $given : [] as $reference) {
            $code = is_array($reference) && is_string($reference['type_code'] ?? null) ? trim($reference['type_code']) : '';
            $number = is_array($reference) && is_string($reference['number'] ?? null) ? trim($reference['number']) : '';
            $evidence = is_array($reference) && is_string($reference['evidence'] ?? null) ? Folding::collapse($reference['evidence']) : '';
            $problem = match (true) {
                ! in_array($code, $type['linking'], true) => 'not_a_link_target',
                $evidence === '' => 'no_evidence',
                mb_strlen($evidence) > $this->evidenceMax => 'evidence_too_long',
                ! str_contains($haystack, $evidence) => 'evidence_not_in_text',
                ! ReferenceRules::acceptable($number) => 'not_a_number',
                default => null,
            };
            $found = null;
            foreach ($problem === null ? $parts : [] as $part) {
                $found ??= ReferenceRules::inText($number, $evidence, $part);
            }
            if ($found === null) {
                $dropped[] = $problem ?? 'number_not_in_evidence';

                continue;
            }
            if (isset($kept[$code.'|'.ReferenceRules::canonical($found)]) || count($kept) >= self::MAX_REFERENCES) {
                $dropped[] = isset($kept[$code.'|'.ReferenceRules::canonical($found)]) ? 'duplicate' : 'too_many';

                continue;
            }
            $kept[$code.'|'.ReferenceRules::canonical($found)] = ['type_code' => $code, 'number' => $found, 'evidence' => $evidence];
        }

        return [array_values($kept), $dropped];
    }

    /**
     * Other documents the text mentions without a number (Contexico 0.19, Návrhy souvislostí): only types the chosen type
     * links to, a quote found literally in the text (whitespace collapsed), no duplicates, at most MAX_RELATIONS. Whether
     * the quote names the document by a date or a subject, and which documents may be meant, decides Contexico; the module
     * never looks for them.
     *
     * @param  array{linking: list<string>}  $type
     * @return array{0: list<array{type_code: string, quote: string}>, 1: list<string>}
     */
    private function relations(mixed $given, array $type, string $haystack): array
    {
        $kept = [];
        $dropped = [];
        foreach (is_array($given) ? $given : [] as $relation) {
            $code = is_array($relation) && is_string($relation['type_code'] ?? null) ? trim($relation['type_code']) : '';
            $quote = is_array($relation) && is_string($relation['quote'] ?? null) ? Folding::collapse($relation['quote']) : '';
            $problem = match (true) {
                ! in_array($code, $type['linking'], true) => 'not_a_link_target',
                $quote === '' => 'no_quote',
                mb_strlen($quote) > $this->evidenceMax => 'quote_too_long',
                ! str_contains($haystack, $quote) => 'quote_not_in_text',
                isset($kept[$code.'|'.$quote]) => 'duplicate',
                count($kept) >= self::MAX_RELATIONS => 'too_many',
                default => null,
            };
            if ($problem !== null) {
                $dropped[] = $problem;

                continue;
            }
            $kept[$code.'|'.$quote] = ['type_code' => $code, 'quote' => $quote];
        }

        return [array_values($kept), $dropped];
    }

    /**
     * The model's own confidence is not taken blindly: it drops to "low" when fewer than the configured share
     * (default half) of the type's required fields are verified, or when no field is backed by the text at all.
     *
     * @param  array{fields: list<array{key: string, required: bool}>}  $type
     * @param  array<string, array<string, mixed>>  $fields
     */
    private function confidence(mixed $claimed, array $type, array $fields): string
    {
        $confidence = in_array($claimed, OutputSchema::CONFIDENCE, true) ? $claimed : 'low';
        $required = array_column(array_filter($type['fields'], fn (array $field) => $field['required']), 'key');
        $verifiedRequired = count(array_intersect($required, array_keys($fields)));

        if ($fields === [] || ($required !== [] && $verifiedRequired < count($required) * $this->requiredRatio)) {
            return 'low';
        }

        return $confidence;
    }

    /**
     * Plain text only: tags and control characters removed, whitespace collapsed, at most 200 characters.
     */
    /**
     * The summary is a paraphrase, so it needs no quote from the text; it is only cleaned like the reason and kept
     * to whole sentences of at most 600 characters. It never decides the type, the department or a field value.
     * Shorter than 10 characters (or nothing) = no summary.
     */
    public static function cleanSummary(mixed $summary): ?string
    {
        if (! is_string($summary)) {
            return null;
        }

        $plain = (string) preg_replace(self::TAGS, '', $summary);
        $plain = (string) preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', ' ', $plain);
        $plain = Folding::collapse($plain);

        if (mb_strlen($plain) > self::SUMMARY_MAX) {
            $cut = mb_substr($plain, 0, self::SUMMARY_MAX);
            $plain = preg_match('/^.*[.!?…](?=\s|$)/us', $cut, $sentences) === 1 && mb_strlen($sentences[0]) >= self::SUMMARY_MIN
                ? $sentences[0]
                : rtrim(mb_substr($cut, 0, self::SUMMARY_MAX - 1)).'…';
        }

        return mb_strlen($plain) < self::SUMMARY_MIN ? null : $plain;
    }

    public static function cleanReason(mixed $reason): string
    {
        if (! is_string($reason)) {
            return '';
        }
        $plain = strip_tags($reason);
        $plain = (string) preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', ' ', $plain);
        $plain = str_replace(['<', '>'], '', $plain);

        return mb_substr(Folding::collapse($plain), 0, self::REASON_MAX);
    }
}
