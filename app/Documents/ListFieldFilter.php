<?php

namespace App\Documents;

use App\Enums\FieldType;
use App\Models\Currency;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentTypeField;
use App\Reports\TimeBuckets;
use App\Search\DocumentSearch;
use App\Search\SearchQuery;
use App\Search\TextFolder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * A filter of the Dokumenty list by the value of one field of the type (milestone 23, part A4): fields[key][operator].
 * The key must be in the current version of the type, which also gives the data type and its operators; the condition
 * holds only for documents of the versions in which the key has the same data type (2A, P-11). A wrong stored value (an
 * impossible date, an empty string, a number as text, an amount without a currency) does not match and the list does
 * not fail. The JSON path is built from the key of the definition and goes to SQL only as a binding, like every value;
 * a regular expression comes only from TextFolder. The shape of the conditions was measured (CP-148): scalar values
 * through JSON_VALUE, the cheap range of a date before the check of its format, the currency of an amount before the
 * number.
 */
final class ListFieldFilter
{
    /**
     * The operators of each data type, in the order of the canonical form.
     */
    public const OPERATORS = [
        'date' => ['period', 'from', 'to'],
        'number' => ['min', 'max'],
        'amount' => ['currency', 'min', 'max'],
        'select' => ['value'],
        'text' => ['contains', 'equals'],
    ];

    public const MAX_FIELDS = 10;

    public const MAX_VALUE = 1000;

    public const MAX_WORDS = 8;

    public const MAX_WORD = 64;

    private const VALUE = 'JSON_VALUE(documents.metadata, ?)';

    private const NUMBER = "CASE WHEN JSON_TYPE(JSON_EXTRACT(documents.metadata, ?)) IN ('INTEGER','DOUBLE') THEN CAST(JSON_EXTRACT(documents.metadata, ?) AS DECIMAL(19,4)) END";

    private const DATE_FORMAT = '^[0-9]{4}-[0-9]{2}-[0-9]{2}$';

    /**
     * @param  array<string, string>  $values  operator => value, in the order of OPERATORS
     * @param  list<int>  $versions  the versions of the type in which the key has this data type
     * @param  array{match: string, patterns: list<string>}|null  $words  of contains: the FULLTEXT expression and the patterns
     */
    private function __construct(
        public readonly string $key,
        private readonly FieldType $type,
        public readonly array $values,
        private readonly array $versions,
        private readonly ?array $words,
    ) {}

    /**
     * The shape of the parameter fields, without the type: a map key → map operator → string, at most MAX_FIELDS keys,
     * each value at most MAX_VALUE characters. Empty values are left out, a key without a value too.
     *
     * @return array<string, array<string, string>>
     *
     * @throws ValidationException
     */
    public static function shape(mixed $fields): array
    {
        if ($fields === null || $fields === '') {
            return [];
        }
        if (! is_array($fields)) {
            throw ValidationException::withMessages(['fields' => __('dms.documents.filters.errors.field_shape')]);
        }
        $shaped = [];
        $errors = [];
        if (! self::utf8($fields)) {
            throw ValidationException::withMessages(['fields' => __('dms.documents.filters.errors.field_shape')]);
        }
        foreach ($fields as $key => $operators) {
            if (! is_string($key) || ! is_array($operators)) {
                $errors['fields.'.$key] = __('dms.documents.filters.errors.field_shape');

                continue;
            }
            foreach ($operators as $operator => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                if (! is_string($operator) || ! is_string($value)) {
                    $errors["fields.$key.$operator"] = __('dms.documents.filters.errors.field_shape');
                } elseif (mb_strlen($value) > self::MAX_VALUE) {
                    $errors["fields.$key.$operator"] = __('dms.documents.filters.errors.value_too_long', ['max' => self::MAX_VALUE]);
                } else {
                    $shaped[$key][$operator] = $value;
                }
            }
        }
        if (count($shaped) > self::MAX_FIELDS) {
            $errors['fields'] = __('dms.documents.filters.errors.fields_too_many', ['max' => self::MAX_FIELDS]);
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $shaped;
    }

    /**
     * The filters of the fields of the type, in the order of its current definition; every error of every field at once.
     *
     * @param  array<string, array<string, string>>  $fields  from shape()
     * @return list<self>
     *
     * @throws ValidationException
     */
    public static function forType(DocumentType $type, array $fields, string $zone): array
    {
        $current = $type->fieldsAtVersion($type->version)->orderBy('position')->get();
        $errors = [];
        foreach (array_keys($fields) as $key) {
            if (! $current->contains(fn (DocumentTypeField $field) => $field->key === $key)) {
                $errors["fields.$key"] = __('dms.documents.filters.errors.unknown_field', ['type' => $type->name, 'key' => $key]);
            }
        }

        $filters = [];
        foreach ($current as $field) {
            if (! array_key_exists($field->key, $fields)) {
                continue;
            }
            $operators = self::OPERATORS[$field->data_type->value] ?? null;
            if ($operators === null) {
                $errors["fields.$field->key"] = __('dms.documents.filters.errors.unsupported_field');

                continue;
            }
            $given = $fields[$field->key];
            foreach (array_keys($given) as $operator) {
                if (! in_array($operator, $operators, true)) {
                    $errors["fields.$field->key.$operator"] = __('dms.documents.filters.errors.unknown_operator', ['field' => $field->name]);
                }
            }
            $values = [];
            foreach ($operators as $operator) {
                if (isset($given[$operator])) {
                    $values[$operator] = $given[$operator];
                }
            }
            if ($values === []) {
                continue;
            }
            $versions = array_values(array_map('intval', DocumentTypeField::query()->where('document_type_id', $type->id)->where('key', $field->key)
                ->where('data_type', $field->data_type->value)->orderBy('version')->pluck('version')->all()));
            $fieldErrors = self::check($type, $field, $values, $zone);
            $words = null;
            if ($field->data_type === FieldType::Text && isset($values['contains'])) {
                $words = self::words($values['contains']);
                if (is_string($words)) {
                    $fieldErrors["fields.$field->key.contains"] = $words;
                    $words = null;
                }
            }
            if ($fieldErrors !== []) {
                $errors = [...$errors, ...$fieldErrors];

                continue;
            }
            $filters[] = new self($field->key, $field->data_type, $values, $versions, $words);
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $filters;
    }

    /**
     * Adds the condition of the field to a query of the list; the days of a date are local days of the zone.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function apply(Builder $query, string $zone): Builder
    {
        $path = '$.'.$this->key;
        $query->whereIn('documents.type_version', $this->versions);

        return match ($this->type) {
            FieldType::Date => $this->date($query, $path, $zone),
            FieldType::Number => $this->number($query, $path),
            FieldType::Amount => $this->number(isset($this->values['currency']) ? $query->whereRaw(self::VALUE.' = ?', [$path.'.currency', $this->values['currency']]) : $query, $path.'.value'),
            FieldType::Select => $query->whereRaw(self::VALUE.' = ?', [$path, $this->values['value']]),
            FieldType::Text => $this->text($query, $path),
            default => $query,
        };
    }

    /**
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    private function date(Builder $query, string $path, string $zone): Builder
    {
        ['from' => $from, 'to' => $to] = isset($this->values['period']) ? ListPeriod::dates($this->values['period'], $zone)
            : ['from' => $this->values['from'] ?? null, 'to' => $this->values['to'] ?? null];

        return $query
            ->when($from !== null, fn (Builder $q) => $q->whereRaw(self::VALUE.' >= ?', [$path, $from]))
            ->when($to !== null, fn (Builder $q) => $q->whereRaw(self::VALUE.' <= ?', [$path, $to]))
            ->whereRaw(self::VALUE.' REGEXP ?', [$path, self::DATE_FORMAT])
            ->whereRaw('CAST('.self::VALUE.' AS DATE) IS NOT NULL', [$path]);
    }

    /**
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    private function number(Builder $query, string $path): Builder
    {
        return $query
            ->when(isset($this->values['min']), fn (Builder $q) => $q->whereRaw(self::NUMBER.' >= ?', [$path, $path, $this->values['min']]))
            ->when(isset($this->values['max']), fn (Builder $q) => $q->whereRaw(self::NUMBER.' <= ?', [$path, $path, $this->values['max']]));
    }

    /**
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    private function text(Builder $query, string $path): Builder
    {
        if (isset($this->values['equals'])) {
            $query->whereRaw(self::VALUE.' REGEXP ?', [$path, '(?i)^\s*'.TextFolder::regex(self::squeeze($this->values['equals'])).'\s*$']);
        }
        if ($this->words !== null) {
            $query->whereRaw('MATCH(documents.name, documents.search_text) AGAINST (? IN BOOLEAN MODE)', [$this->words['match']]);
            foreach ($this->words['patterns'] as $pattern) {
                $query->whereRaw(self::VALUE.' REGEXP ?', [$path, $pattern]);
            }
        }

        return $query;
    }

    /**
     * The words of contains (U2): every word must start a word of the field. A word FULLTEXT accepts counts as its stem
     * (as in Hledání) and also narrows through MATCH; the others (short ones, stopwords, parts of a date) count as
     * written, so nothing is dropped silently. The error text when the value has no usable word or too many or too long
     * words.
     *
     * @return array{match: string, patterns: list<string>}|string
     */
    public static function words(string $value): array|string
    {
        $clean = str_replace('"', ' ', $value);
        $words = SearchQuery::words($clean);
        if (count($words) > self::MAX_WORDS || array_filter($words, fn (string $word) => mb_strlen($word) > self::MAX_WORD) !== []) {
            return __('dms.documents.filters.errors.too_many_words', ['words' => self::MAX_WORDS, 'chars' => self::MAX_WORD]);
        }
        $parsed = SearchQuery::parse($clean, DocumentSearch::minTokenSize());
        if ($parsed->terms === []) {
            return __('dms.documents.filters.errors.no_words', ['min' => DocumentSearch::minTokenSize()]);
        }
        $terms = array_map('mb_strtolower', $parsed->terms);
        $needles = [];
        foreach ($words as $word) {
            $needle = in_array(mb_strtolower($word), $terms, true) ? SearchQuery::stem($word) : $word;
            $needles[mb_strtolower($needle)] ??= $needle;
        }

        return [
            'match' => implode(' ', array_map(fn (string $term) => '+'.$term.'*', $parsed->stemmed()->terms)),
            'patterns' => array_values(array_map(fn (string $needle) => self::wordStart($needle), $needles)),
        ];
    }

    /**
     * The values of the operators of one field by its data type.
     *
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private static function check(DocumentType $type, DocumentTypeField $field, array $values, string $zone): array
    {
        $errors = [];
        $at = fn (string $operator) => "fields.$field->key.$operator";
        switch ($field->data_type) {
            case FieldType::Date:
                if (isset($values['period']) && ! in_array($values['period'], ListPeriod::PERIODS, true)) {
                    $errors[$at('period')] = __('dms.documents.filters.errors.invalid_period');
                }
                if (isset($values['period']) && (isset($values['from']) || isset($values['to']))) {
                    $errors[$at('period')] = __('dms.documents.filters.errors.period_with_range');
                }
                foreach (['from', 'to'] as $end) {
                    if (isset($values[$end]) && ! TimeBuckets::validDate($values[$end])) {
                        $errors[$at($end)] = __('dms.documents.filters.errors.invalid_date');
                    }
                }
                if (! isset($errors[$at('from')]) && ! isset($errors[$at('to')]) && isset($values['from'], $values['to']) && $values['from'] > $values['to']) {
                    $errors[$at('to')] = __('dms.documents.filters.errors.from_after_to');
                }
                break;
            case FieldType::Number:
            case FieldType::Amount:
                foreach (['min', 'max'] as $end) {
                    if (isset($values[$end]) && ! self::decimal($values[$end])) {
                        $errors[$at($end)] = __('dms.documents.filters.errors.invalid_number', ['limit' => number_format(MetadataSchema::NUMBER_LIMIT, 0, '', ' ')]);
                    }
                }
                if (! isset($errors[$at('min')]) && ! isset($errors[$at('max')]) && isset($values['min'], $values['max']) && self::compare($values['min'], $values['max']) > 0) {
                    $errors[$at('max')] = __('dms.documents.filters.errors.min_above_max');
                }
                if ($field->data_type === FieldType::Amount) {
                    if (isset($values['currency']) && ! in_array($values['currency'], array_map('strval', Currency::query()->where('active', true)->pluck('code')->all()), true)) {
                        $errors[$at('currency')] = __('dms.documents.filters.errors.invalid_currency');
                    }
                    if (! isset($values['currency']) && (isset($values['min']) || isset($values['max']))) {
                        $errors[$at('currency')] = __('dms.documents.filters.errors.currency_required');
                    }
                }
                break;
            case FieldType::Select:
                $options = DocumentTypeField::query()->where('document_type_id', $type->id)->where('key', $field->key)->where('data_type', FieldType::Select->value)->get()
                    ->flatMap(fn (DocumentTypeField $version) => $version->options ?? [])->all();
                if (isset($values['value']) && ! in_array($values['value'], $options, true)) {
                    $errors[$at('value')] = __('dms.documents.filters.errors.invalid_choice', ['field' => $field->name]);
                }
                break;
            case FieldType::Text:
                if (isset($values['contains'], $values['equals'])) {
                    $errors[$at('equals')] = __('dms.documents.filters.errors.contains_with_equals');
                }
                if (isset($values['equals']) && trim($values['equals']) === '') {
                    $errors[$at('equals')] = __('dms.documents.filters.errors.empty_value');
                }
                break;
            default:
                break;
        }

        return $errors;
    }

    /**
     * The start of a word of the field as FULLTEXT sees it: letters, digits and the underscore make a word (InnoDB), so
     * the check never accepts a document MATCH has already left out (CP-150: "FV_2026_001" is one word).
     */
    public static function wordStart(string $needle): string
    {
        return '(?i)(?<![\p{L}\p{N}_])(?:'.TextFolder::regex($needle).')';
    }

    /**
     * Whether every key and every text of the parameter is valid UTF-8 (a 422 must never quote broken bytes).
     *
     * @param  array<array-key, mixed>  $values
     */
    private static function utf8(array $values): bool
    {
        foreach ($values as $key => $value) {
            if ((is_string($key) && ! mb_check_encoding($key, 'UTF-8')) || (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) || (is_array($value) && ! self::utf8($value))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The value of Je přesně without its outer spaces and with every run of spaces as one (each becomes one \s+).
     */
    private static function squeeze(string $value): string
    {
        return (string) preg_replace('/\s+/u', ' ', trim($value));
    }

    /**
     * A decimal number with a dot and at most four decimal places within ± MetadataSchema::NUMBER_LIMIT.
     */
    private static function decimal(string $value): bool
    {
        if (preg_match('/^-?\d{1,15}(?:\.\d{1,4})?$/D', $value) !== 1) {
            return false;
        }

        return self::compare(ltrim($value, '-'), (string) MetadataSchema::NUMBER_LIMIT) <= 0;
    }

    /**
     * Compares two decimal() numbers without floats: the whole part and the four decimal places apart.
     */
    private static function compare(string $a, string $b): int
    {
        $parts = function (string $number): array {
            $sign = str_starts_with($number, '-') ? -1 : 1;
            [$whole, $fraction] = array_pad(explode('.', ltrim($number, '-')), 2, '');

            return [$sign * (int) $whole, $sign * (int) str_pad($fraction, 4, '0')];
        };

        return $parts($a) <=> $parts($b);
    }
}
