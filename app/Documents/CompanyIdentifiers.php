<?php

namespace App\Documents;

use App\Search\TextFolder;
use Illuminate\Support\Str;

/**
 * The company and tax identifiers of the parties of a document (milestone 19, part A3), pure: no database, no network.
 * One normalization for the reader and the setting Naše firma, and one rule of comparison for the counterparty check
 * and the suggestions. The reader takes the value right after a label on the same line, also when pdftotext glued two
 * columns ("IČO: 52019374IČO: 21932421" gives both); a value it cannot read is left out, never guessed. No check digit
 * (the measurement set has wrong ones on purpose), no IBAN, SWIFT or BIC. Part B3: how a remembered name of a counterparty
 * is compared and found in a text (whole words, folded).
 */
class CompanyIdentifiers
{
    public const COMPANY = 'company';

    public const VAT = 'vat';

    /**
     * The labels in a text by kind (any case, also without diacritics, a dot after an abbreviation); where two start at
     * the same place the longer one wins.
     */
    public const LABELS = [
        self::COMPANY => ['IČO', 'IČ', 'Company ID', 'Company No', 'Company Number', 'Company Registration No', 'Company Registration Number', 'Reg No'],
        self::VAT => ['DIČ', 'VAT', 'VAT ID', 'VAT No', 'VAT ID No', 'VAT Number', 'VAT Registration No', 'VAT Registration Number', self::TAX_ID, self::FEDERAL_TAX_ID, 'USt-IdNr', 'USt-ID', 'Umsatzsteuer-ID', 'UID-Nr', 'EU VAT No', 'EU VAT ID'],
    ];

    /**
     * Company labels whose value has a fixed shape by the label (milestone 22, part A1): an EIN of exactly 9 digits
     * (12-3456789 or 123456789), an ABN of exactly 11 digits in groups. No generic label (Registration No, CRN): it
     * would read a customer or charity number as a company.
     */
    private const SHAPED_LABELS = [
        self::EIN => ['EIN', 'FEIN', 'Employer ID', 'Employer ID Number', 'Employer Identification Number'],
        self::ABN => ['ABN', 'Australian Business Number'],
    ];

    /**
     * Abbreviations compared with case, so the German "ein" or "fein" is never a label.
     */
    private const CASED_LABELS = ['EIN', 'FEIN', 'ABN'];

    /**
     * The VAT labels (Tax ID, Federal Tax ID) whose value, when it is no VAT number, may still be a company identifier of
     * the shape TAX (an EIN 12-3456789), in a text and in a field.
     */
    private const TAX_ID = 'Tax ID';

    private const FEDERAL_TAX_ID = 'Federal Tax ID';

    private const EIN = 'ein';

    private const TAX = 'tax';

    private const ABN = 'abn';

    private const TAX_ID_GROUP = 'taxid';

    /**
     * Whole words of a field name (folded to ASCII) and segments of a field key (between underscores) by kind.
     */
    private const FIELD_WORDS = [
        self::COMPANY => ['ico', 'ic', 'company id', 'company no', 'company number'],
        self::VAT => ['dic', 'vat', 'vat id', 'tax id', 'ust idnr'],
    ];

    /**
     * Whole words of a field name compared with case (without diacritics) that make it a company field, so a German
     * field "Ein-/Ausgang" is never an EIN field.
     */
    private const CASED_FIELD_WORDS = ['EIN', 'ABN'];

    private const FIELD_SEGMENTS = [
        self::COMPANY => ['ico', 'ic', 'ein', 'abn'],
        self::VAT => ['dic', 'vat'],
    ];

    /**
     * The first three letters of an amount ("CZK 2100", "EUR1500"), never an identifier.
     */
    private const CURRENCIES = ['AUD', 'BGN', 'BRL', 'CAD', 'CHF', 'CNY', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'INR', 'JPY', 'KRW', 'MXN', 'NOK', 'NZD', 'PLN', 'RON', 'SEK', 'SGD', 'TWD', 'USD', 'ZAR'];

    private const SPACE = '[ \t\x{00A0}\x{202F}]';

    /**
     * A remembered name (milestone 19, part B3) of one word has at least this many characters.
     */
    public const MIN_NAME = 6;

    /**
     * The pattern of the labels (labelPattern()), built once.
     */
    private static ?string $pattern = null;

    /**
     * Upper case without spaces; a company identifier of digits only with at most 8 of them is padded with zeros to 8.
     * Null when the value is not an identifier of the kind: a company identifier is 8–12 digits (after the padding,
     * at least 5 written) or 1–3 letters and 4–10 digits, never CZ or SK and digits (a DIČ); a VAT number is a
     * two-letter country prefix and 2–13 letters or digits with at least 4 digits, a Czech or Slovak one 8–10 digits;
     * neither is all zeros or starts with a currency code (an amount). A hyphen only in a whole company identifier of
     * the EIN form 12-3456789, which gives its 9 digits; any other value with a hyphen is null (123-45-6789, 12-345678).
     */
    public static function normalize(string $kind, string $value): ?string
    {
        $compact = mb_strtoupper((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $value));
        if ($kind === self::COMPANY && self::einForm($value)) {
            $compact = str_replace('-', '', $compact);
        }
        if ($kind === self::COMPANY && preg_match('/^\d{5,8}$/', $compact) === 1) {
            $compact = str_pad($compact, 8, '0', STR_PAD_LEFT);
        }

        $valid = match ($kind) {
            self::COMPANY => preg_match('/^(?:\d{8,12}|[A-Z]{1,3}\d{4,10})$/', $compact) === 1 && preg_match('/^(?:CZ|SK)\d/', $compact) !== 1,
            self::VAT => preg_match('/^[A-Z]{2}[0-9A-Z]{2,13}$/', $compact) === 1 && preg_match_all('/\d/', $compact) >= 4
                && (preg_match('/^(?:CZ|SK)/', $compact) !== 1 || preg_match('/^(?:CZ|SK)\d{8,10}$/', $compact) === 1),
            default => false,
        };

        return $valid && preg_match('/[1-9]/', $compact) === 1 && ! in_array(substr($compact, 0, 3), self::CURRENCIES, true) ? $compact : null;
    }

    /**
     * The identifiers a text gives, in the order they appear, each once. The value of a label ends where the next
     * label starts (glued columns) and is read from the start only: a two-letter prefix and groups of digits may be
     * separated by a space ("CZ 123 45 678"), a letter followed by a small letter ends it. A company label right after
     * "VAT" ("VAT Reg No") is part of the VAT label; a company and a VAT label joined by a slash ("IČ/DIČ:") take the
     * values joined by a slash in their order ("25596642/CZ25596642"). A label with a fixed shape (EIN, ABN) takes only
     * a value of its shape; after Tax ID or Federal Tax ID a value that is no VAT number may be an EIN 12-3456789.
     *
     * @return list<array{kind: string, value: string}>
     */
    public static function inText(string $text): array
    {
        $found = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $labels = self::labelsIn($line);
            foreach ($labels as $i => $label) {
                $region = substr($line, $label['end'], ($labels[$i + 1]['start'] ?? strlen($line)) - $label['end']);
                $region = (string) preg_replace('/^'.self::SPACE.'*(?:[.:#\-–]'.self::SPACE.'*)*/u', '', $region);
                if ($label['shape'] !== null) {
                    $read = self::shaped($label['shape'], $region);
                    if ($read !== null) {
                        $found[self::COMPANY.'|'.$read] ??= ['kind' => self::COMPANY, 'value' => $read];
                    }

                    continue;
                }
                foreach ($label['kinds'] as $n => $kind) {
                    if ($n > 0) {
                        if (preg_match('/^'.self::SPACE.'*\/'.self::SPACE.'*/u', $region, $slash) !== 1) {
                            break;
                        }
                        $region = substr($region, strlen($slash[0]));
                    }
                    if (preg_match('/^(?:[A-Z]{1,2}'.self::SPACE.'(?=\d))?(?:\d{1,4}'.self::SPACE.'(?=\d))*(?:\d|[A-Z](?!\p{Ll}))+/u', $region, $value) !== 1) {
                        break;
                    }
                    $start = $region;
                    $region = substr($region, strlen($value[0]));
                    $read = null;
                    foreach (array_unique([$kind, ...$label['kinds']]) as $as) {
                        $read = self::read($as, $value[0]);
                        if ($read !== null) {
                            $found[$as.'|'.$read] ??= ['kind' => $as, 'value' => $read];
                            break;
                        }
                    }
                    $shaped = $read === null && $label['or'] !== null ? self::shaped($label['or'], $start) : null;
                    if ($shaped !== null) {
                        $found[self::COMPANY.'|'.$shaped] ??= ['kind' => self::COMPANY, 'value' => $shaped];
                    }
                }
            }
        }

        return array_values($found);
    }

    /**
     * The field rule of fieldKinds() as data for the type form (milestone 22, part A4: the form pre-checks Protistrany when
     * a new field version adds such a text field): key segments, lower case words and words compared with case.
     *
     * @return array{segments: list<string>, words: list<string>, cased: list<string>}
     */
    public static function fieldRule(): array
    {
        return [
            'segments' => array_values(array_unique(array_merge(...array_values(self::FIELD_SEGMENTS)))),
            'words' => array_values(array_unique(array_merge(...array_values(self::FIELD_WORDS)))),
            'cased' => self::CASED_FIELD_WORDS,
        ];
    }

    /**
     * The kinds a field holds by its key (a segment ico, ic, ein, abn, dic or vat between underscores) or its name (the
     * whole word IČO, IČ, EIN, ABN, Company ID, Company No, Company Number, DIČ, VAT, VAT ID, Tax ID or USt-IdNr; EIN and
     * ABN only in capitals); the caller reads only text fields, so amount_vat and vat_rate never count.
     *
     * @return list<string>
     */
    public static function fieldKinds(string $key, string $name): array
    {
        $segments = explode('_', Str::lower($key));
        $words = self::fieldWords($name);
        $casedWords = self::fieldWords($name, true);
        $kinds = [];
        foreach ([self::COMPANY, self::VAT] as $kind) {
            $byWord = array_filter(self::FIELD_WORDS[$kind], fn (string $word) => str_contains($words, ' '.$word.' '));
            $byCasedWord = $kind === self::COMPANY && array_filter(self::CASED_FIELD_WORDS, fn (string $word) => str_contains($casedWords, ' '.$word.' ')) !== [];
            if (array_intersect($segments, self::FIELD_SEGMENTS[$kind]) !== [] || $byWord !== [] || $byCasedWord) {
                $kinds[] = $kind;
            }
        }

        return $kinds;
    }

    /**
     * The identifier in the value of a text field: the first of its kinds the whole value normalizes to. A field named
     * Tax ID whose value is no VAT number is a company identifier only in the whole EIN form 12-3456789 (never 9 bare
     * digits, the form is checked before the normalization).
     *
     * @return array{kind: string, value: string}|null
     */
    public static function inField(string $key, string $name, string $value): ?array
    {
        foreach (self::fieldKinds($key, $name) as $kind) {
            $normalized = self::normalize($kind, $value);
            if ($normalized !== null) {
                return ['kind' => $kind, 'value' => $normalized];
            }
        }
        $company = str_contains(self::fieldWords($name), ' '.Str::lower(self::TAX_ID).' ') && self::einForm($value) ? self::normalize(self::COMPANY, $value) : null;

        return $company === null ? null : ['kind' => self::COMPANY, 'value' => $company];
    }

    /**
     * Whether two identifiers can be compared: of the same kind always; a company identifier and a VAT number only
     * when the VAT number is Czech, CZ and 8 digits (its digits are compared with the IČO).
     *
     * @param  array{kind: string, value: string}  $a
     * @param  array{kind: string, value: string}  $b
     */
    public static function comparable(array $a, array $b): bool
    {
        return self::compared($a, $b) !== null;
    }

    /**
     * A match: a comparable pair with the same value.
     *
     * @param  array{kind: string, value: string}  $a
     * @param  array{kind: string, value: string}  $b
     */
    public static function same(array $a, array $b): bool
    {
        $pair = self::compared($a, $b);

        return $pair !== null && $pair[0] === $pair[1];
    }

    /**
     * The identifiers without those that match one of ours (the counterparty of a document).
     *
     * @param  list<array{kind: string, value: string}>  $identifiers
     * @param  list<array{kind: string, value: string}>  $ours
     * @return list<array{kind: string, value: string}>
     */
    public static function without(array $identifiers, array $ours): array
    {
        return array_values(array_filter($identifiers, function (array $identifier) use ($ours) {
            foreach ($ours as $our) {
                if (self::same($identifier, $our)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * A remembered name (milestone 19, part B3) as it is compared: folded to lower case without the diacritics the
     * full text ignores too (TextFolder::foldLikeCollation, so the phrase in the full text finds every document the
     * reader gives the name: "Łódź" stays "łodz", never "Lodz"), whitespace collapsed. Two names with the same key are
     * one name.
     */
    public static function nameKey(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', TextFolder::foldLikeCollation($name)));
    }

    /**
     * Whether a name may be remembered: at least two words (each with a letter or a digit) or MIN_NAME characters, so
     * that a short word found everywhere never names a counterparty.
     */
    public static function nameLongEnough(string $name): bool
    {
        $key = self::nameKey($name);
        $words = array_filter(explode(' ', $key), fn (string $word) => preg_match('/[\p{L}\p{N}]/u', $word) === 1);

        return count($words) >= 2 || mb_strlen($key) >= self::MIN_NAME;
    }

    /**
     * The remembered names a text contains as whole words, both compared folded (nameKey; a line break counts as a
     * space): the ids of those found, in the order given.
     *
     * @param  array<int, string>  $keys  id => the key of the name
     * @return list<int>
     */
    public static function namesIn(string $text, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $folded = self::nameKey($text);
        $found = [];
        foreach ($keys as $id => $key) {
            if ($key !== '' && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($key, '/').'(?![\p{L}\p{N}])/u', $folded) === 1) {
                $found[] = $id;
            }
        }

        return $found;
    }

    /**
     * @param  array{kind: string, value: string}  $a
     * @param  array{kind: string, value: string}  $b
     * @return array{0: string, 1: string}|null
     */
    private static function compared(array $a, array $b): ?array
    {
        if ($a['kind'] === $b['kind']) {
            return [$a['value'], $b['value']];
        }
        [$company, $vat] = $a['kind'] === self::COMPANY ? [$a, $b] : [$b, $a];

        return $company['kind'] === self::COMPANY && $vat['kind'] === self::VAT && preg_match('/^CZ(\d{8})$/', $vat['value'], $digits) === 1 ? [$company['value'], $digits[1]] : null;
    }

    /**
     * The labels of a line, where each starts and ends, with the kinds of the values it takes in their order, the
     * shape of a label with a fixed shape and the shape a Tax ID value may have when it is no VAT number. A label with
     * a fixed shape is never joined with another one.
     *
     * @return list<array{kinds: list<string>, start: int, end: int, text: string, shape: string|null, or: string|null}>
     */
    private static function labelsIn(string $line): array
    {
        if (preg_match_all(self::labelPattern(), $line, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }

        $labels = [];
        $names = array_keys(self::labelGroups());
        foreach ($matches as $match) {
            $group = self::COMPANY;
            foreach ($names as $name) {
                if (($match[$name][1] ?? -1) >= 0) {
                    $group = $name;
                    break;
                }
            }
            $kind = in_array($group, [self::VAT, self::TAX_ID_GROUP], true) ? self::VAT : self::COMPANY;
            $shape = in_array($group, [self::EIN, self::ABN], true) ? $group : null;
            $start = $match[0][1];
            $end = $start + strlen($match[0][0]);
            $last = array_key_last($labels);
            $between = $last === null ? null : substr($line, $labels[$last]['end'], $start - $labels[$last]['end']);
            if ($last !== null && $kind === self::COMPANY && $shape === null && $labels[$last]['kinds'] === [self::VAT] && preg_match('/vat$/i', $labels[$last]['text']) === 1 && preg_match('/^[.\s]*$/u', (string) $between) === 1) {
                $labels[$last]['end'] = $end;
            } elseif ($last !== null && $shape === null && $labels[$last]['shape'] === null && count($labels[$last]['kinds']) === 1 && $labels[$last]['kinds'][0] !== $kind && preg_match('/^'.self::SPACE.'*\/'.self::SPACE.'*$/u', (string) $between) === 1) {
                $labels[$last]['kinds'][] = $kind;
                $labels[$last]['end'] = $end;
            } else {
                $labels[] = ['kinds' => [$kind], 'start' => $start, 'end' => $end, 'text' => $match[0][0], 'shape' => $shape, 'or' => $group === self::TAX_ID_GROUP ? self::TAX : null];
            }
        }

        return $labels;
    }

    /**
     * The labels of the pattern by group: the kinds, Tax ID and Federal Tax ID on their own and the labels with a fixed
     * shape.
     *
     * @return array<string, list<string>>
     */
    private static function labelGroups(): array
    {
        return [
            self::COMPANY => self::LABELS[self::COMPANY],
            self::VAT => array_values(array_diff(self::LABELS[self::VAT], [self::TAX_ID, self::FEDERAL_TAX_ID])),
            self::TAX_ID_GROUP => [self::TAX_ID, self::FEDERAL_TAX_ID],
            ...self::SHAPED_LABELS,
        ];
    }

    /**
     * The company identifier at the start of the value after a label with a fixed shape: an EIN of 9 digits
     * (12-3456789 or 123456789), after Federal Tax ID or Tax ID only 12-3456789, never followed by another digit or a
     * hyphen and a digit (the form 123-45-6789 of a personal number is never read); an ABN of groups of digits separated
     * by a space up to exactly 11 digits (the fixed length, not the 8 digits of read()).
     */
    private static function shaped(string $shape, string $region): ?string
    {
        if ($shape === self::ABN) {
            if (preg_match('/^\d+(?:'.self::SPACE.'\d+)*/u', $region, $groups) !== 1) {
                return null;
            }
            $read = '';
            foreach (preg_split('/'.self::SPACE.'/u', $groups[0]) ?: [] as $group) {
                $read .= $group;
                if (strlen($read) >= 11) {
                    break;
                }
            }

            return strlen($read) === 11 ? self::normalize(self::COMPANY, $read) : null;
        }
        $form = $shape === self::EIN ? '\d{2}-\d{7}|\d{9}' : '\d{2}-\d{7}';

        return preg_match('/^(?:'.$form.')(?!\d|-\d)/', $region, $value) === 1 ? self::normalize(self::COMPANY, $value[0]) : null;
    }

    /**
     * Whether the whole value (without the spaces around it) is an EIN in the form 12-3456789.
     */
    private static function einForm(string $value): bool
    {
        return preg_match('/^[\s\x{00A0}\x{202F}]*\d{2}-\d{7}[\s\x{00A0}\x{202F}]*$/u', $value) === 1;
    }

    /**
     * The name of a field folded to lower case ASCII words (or ASCII words in their case), with a space at both ends.
     */
    private static function fieldWords(string $name, bool $cased = false): string
    {
        return ' '.trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', $cased ? Str::ascii($name) : Str::lower(Str::ascii($name)))).' ';
    }

    /**
     * The value after a label normalized as the kind: groups of digits end once a company identifier or a Czech or
     * Slovak VAT number has 8 digits ("IČO: 123 45 678 2 ks"), and capital letters glued after the last digit go when
     * the whole is not an identifier ("12345678TEL").
     */
    private static function read(string $kind, string $value): ?string
    {
        $read = '';
        foreach (preg_split('/'.self::SPACE.'/u', $value) ?: [] as $group) {
            $read .= $group;
            if (($kind === self::COMPANY || preg_match('/^(?:CZ|SK)/', $read) === 1) && preg_match_all('/\d/', $read) >= 8) {
                break;
            }
        }

        return self::normalize($kind, $read) ?? self::normalize($kind, (string) preg_replace('/(?<=\d)[A-Z]+$/', '', $read));
    }

    private static function labelPattern(): string
    {
        if (self::$pattern !== null) {
            return self::$pattern;
        }
        $groups = [];
        foreach (self::labelGroups() as $group => $labels) {
            usort($labels, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
            $alternatives = array_map(fn (string $label) => in_array($label, self::CASED_LABELS, true) ? '(?-i:'.preg_quote($label, '/').')'
                : implode('\.?'.self::SPACE.'*', array_map(fn (string $word) => str_replace('Č', '[ČC]', preg_quote($word, '/')), explode(' ', $label))), $labels);
            $groups[] = '(?<'.$group.'>'.implode('|', $alternatives).')';
        }

        return self::$pattern = '/(?<!\p{L})(?:'.implode('|', $groups).')(?!\p{L})/iu';
    }
}
