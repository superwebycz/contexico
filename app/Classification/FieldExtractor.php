<?php

namespace App\Classification;

use App\Enums\FieldRuleMethod;
use App\Enums\FieldRuleRead;
use App\Enums\FieldType;
use App\Models\DocumentType;
use App\Models\DocumentTypeField;
use App\Models\FieldExtractionRule;
use Illuminate\Support\Carbon;

/**
 * Finds values of the fields of the current type version in a text. Rules of one field are tried in
 * priority order and the first one that yields a valid value wins; a rule whose field disappeared from
 * the current version is ignored.
 */
class FieldExtractor
{
    public const EVIDENCE_LENGTH = 80;

    public function __construct(private readonly ValueConverter $converter) {}

    /**
     * @return array<string, array{value: mixed, rule_id: int, evidence: string, label: string|null, occurrence: int, scope: bool}>
     */
    public function extract(DocumentType $type, ?string $text, bool $record = false): array
    {
        $body = RuleText::limited($text);

        if ($body === null) {
            return [];
        }

        $fields = $type->fieldsAtVersion($type->version)->get()->keyBy('key');
        $rules = FieldExtractionRule::query()->where('document_type_id', $type->id)->orderBy('priority')->orderBy('id')->get();
        $found = [];

        foreach ($rules as $rule) {
            $field = $fields->get($rule->field_key);

            if (! $field instanceof DocumentTypeField || isset($found[$rule->field_key])) {
                continue;
            }

            $scoped = $this->scope($rule, $body);

            if ($scoped === null) {
                continue;
            }

            $value = $rule->method === FieldRuleMethod::Anchor ? $this->anchor($rule, $field, $scoped) : $this->regex($rule, $field, $scoped, $record);

            if ($value !== null) {
                $found[$rule->field_key] = ['rule_id' => $rule->id, ...$value, 'scope' => $scoped !== $body];
            }
        }

        return $found;
    }

    /**
     * The part of the text the rule searches: after the first occurrence of any "scope after" label and
     * before the first following occurrence of any "scope before" label. Null when the start is missing.
     */
    private function scope(FieldExtractionRule $rule, RuleText $body): ?RuleText
    {
        $after = self::patterns($rule->scope_after ?? []);
        $before = self::patterns($rule->scope_before ?? []);

        if ($after === [] && $before === []) {
            return $body;
        }

        $start = 0;

        if ($after !== []) {
            $ends = array_merge(...array_map(fn (string $pattern) => self::occurrences($pattern, $body, 0, true), $after));

            if ($ends === []) {
                return null;
            }

            $start = min($ends);
        }

        $starts = array_merge(...array_map(fn (string $pattern) => self::occurrences($pattern, $body, $start, false), $before));
        $from = $body->characterOffset($start);

        return $body->slice($from, $starts === [] ? null : $body->characterOffset(min($starts)));
    }

    /**
     * @return array{value: mixed, evidence: string, label: string, occurrence: int}|null
     */
    private function anchor(FieldExtractionRule $rule, DocumentTypeField $field, RuleText $body): ?array
    {
        $whole = in_array($field->data_type, [FieldType::Number, FieldType::Amount, FieldType::Date], true);

        foreach ($rule->labels ?? [] as $label) {
            $pattern = self::labelPattern($label);
            $ends = $pattern === null ? [] : self::occurrences($pattern, $body, 0, true);

            foreach (self::candidates(count($ends), $rule->occurrence) as $index) {
                $start = $body->characterOffset($ends[$index]);
                $line = (string) strstr(mb_substr($body->spaced, $start)."\n", "\n", true);
                $cell = trim((string) strstr($line."\t", "\t", true));
                $raw = match (true) {
                    $rule->read === FieldRuleRead::LineFull => trim(strtr($line, "\t", ' ')),
                    $rule->read === FieldRuleRead::Line, $whole => $cell,
                    default => (string) preg_replace('/[.,;:!?)\]]+$/u', '', (string) preg_replace('/^(\S*).*$/su', '$1', $cell)),
                };

                if ($raw === '') {
                    continue;
                }

                $converted = $this->converter->convert($field, $raw);

                if ($converted !== null && ($rule->read !== FieldRuleRead::Token || ! $whole || $converted['start'] === 0)) {
                    return [
                        'value' => $converted['value'],
                        'evidence' => $body->excerpt($start + $converted['start'], $converted['length'], self::EVIDENCE_LENGTH),
                        'label' => $label,
                        'occurrence' => $index + 1,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @return array{value: mixed, evidence: string, label: null, occurrence: int}|null
     */
    private function regex(FieldExtractionRule $rule, DocumentTypeField $field, RuleText $body, bool $record): ?array
    {
        $result = SafeRegex::matchAll((string) $rule->pattern, $body->spaced);

        if ($result['error']) {
            if ($record) {
                $rule->forceFill(['last_error' => 'regex_error', 'last_error_at' => Carbon::now()])->save();
            }

            return null;
        }

        foreach (self::candidates(count($result['matches']), $rule->occurrence) as $index) {
            $group = $result['matches'][$index][1] ?? null;

            if ($group === null || $group[1] < 0) {
                continue;
            }

            [$raw, $byteOffset] = $group;
            $converted = $this->converter->convert($field, $raw);

            if ($converted !== null) {
                $start = mb_strlen(substr($body->spaced, 0, $byteOffset)) + $converted['start'];

                return ['value' => $converted['value'], 'evidence' => $body->excerpt($start, $converted['length'], self::EVIDENCE_LENGTH), 'label' => null, 'occurrence' => $index + 1];
            }
        }

        return null;
    }

    /**
     * Indexes of the occurrences to try: from the n-th onwards (1 = first), or from the last backwards
     * (-1); the first one whose value converts wins.
     *
     * @return list<int>
     */
    private static function candidates(int $count, int $occurrence): array
    {
        if ($count === 0) {
            return [];
        }

        if ($occurrence < 0) {
            return range($count - 1, 0);
        }

        return $occurrence > $count ? [] : range(max(1, $occurrence) - 1, $count - 1);
    }

    /**
     * Byte offsets (in the normalized text, at or after $from) of the ends or starts of all matches.
     *
     * @return list<int>
     */
    private static function occurrences(string $pattern, RuleText $body, int $from, bool $ends): array
    {
        if (preg_match_all($pattern, $body->normalized, $matches, PREG_OFFSET_CAPTURE, $from) === 0) {
            return [];
        }

        return array_map(fn (array $match) => $ends ? $match[1] + strlen($match[0]) : $match[1], $matches[0]);
    }

    /**
     * @param  list<string>  $labels
     * @return list<string>
     */
    private static function patterns(array $labels): array
    {
        return array_values(array_filter(array_map(self::labelPattern(...), $labels)));
    }

    private static function labelPattern(string $label): ?string
    {
        $label = rtrim(RuleText::normalize($label), ': ');

        if ($label === '') {
            return null;
        }

        $words = array_map(fn (string $word) => preg_quote($word, '/'), explode(' ', $label));

        return '/(?<![\p{L}\p{N}])'.implode('\s+', $words).'(?![\p{L}\p{N}])[ \t]*:?[ \t]*/u';
    }
}
