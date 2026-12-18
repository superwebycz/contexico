<?php

namespace App\Classification;

use App\Search\TextFolder;

/**
 * Text as the rules see it. Normalization keeps one character for every character of the original
 * (lower case, no diacritics, every white space except the line break and the column gap (tab) as a
 * space), so positions found in the normalized text point to the same characters of the original and lines
 * and columns stay.
 */
final class RuleText
{
    public readonly string $normalized;

    public readonly string $spaced;

    public function __construct(public readonly string $original)
    {
        $this->spaced = (string) preg_replace('/[^\S\n\t]/u', ' ', $original);
        $this->normalized = TextFolder::fold($this->spaced);
    }

    public static function limited(?string $text): ?self
    {
        return $text === null ? null : new self(mb_substr($text, 0, max(0, (int) config('contexico.classification.text_limit'))));
    }

    public static function normalize(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', TextFolder::fold($value)));
    }

    /**
     * Whole-word pattern of one expression ("daňový doklad", "faktur*") over the normalized text.
     */
    public static function expressionPattern(string $expression): ?string
    {
        static $patterns = [];

        return $patterns[$expression] ??= self::buildPattern($expression);
    }

    private static function buildPattern(string $expression): ?string
    {
        $expression = self::normalize($expression);
        $prefix = str_ends_with($expression, '*');
        $expression = rtrim($expression, '* ');

        if ($expression === '') {
            return null;
        }

        $words = array_map(fn (string $word) => preg_quote($word, '/'), explode(' ', $expression));

        return '/(?<![\p{L}\p{N}])'.implode('\s+', $words).($prefix ? '' : '(?![\p{L}\p{N}])').'/u';
    }

    /**
     * @return list<string> one expression per non-empty line
     */
    public static function expressions(string $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $value) ?: []), fn (string $line) => $line !== '' && rtrim($line, '* ') !== ''));
    }

    public function contains(string $expression): bool
    {
        $pattern = self::expressionPattern($expression);

        return $pattern !== null && preg_match($pattern, $this->normalized) === 1;
    }

    /**
     * Whether an expression with "@" is found in this text as in an email address (milestone 30, refinement 8): a whole
     * address ("invoices@acme.example") only as the whole address, a domain ("@acme.example") only as the domain of an
     * address, never a subdomain ("a@x.acme.example") or a longer domain ("acme.example.evil.test").
     */
    public function containsAddress(string $expression): bool
    {
        $pattern = self::addressPattern($expression);

        return $pattern !== null && preg_match($pattern, $this->normalized) === 1;
    }

    /**
     * Pattern of one expression with "@" over a normalized address (T12): before an expression that does not start
     * with "@" no letter, digit, ".", "-", "_" or "+"; after it no letter, digit, "." or "-". A trailing asterisk means
     * a beginning, as with words.
     */
    public static function addressPattern(string $expression): ?string
    {
        static $patterns = [];

        return $patterns[$expression] ??= self::buildAddressPattern($expression);
    }

    /**
     * The pattern of addressPattern(), or null for an expression without anything to look for. Angle brackets around
     * the expression ("<invoices@acme.example>") are left out, as they are not part of the address.
     */
    private static function buildAddressPattern(string $expression): ?string
    {
        $expression = trim(self::normalize($expression), '<> ');
        $prefix = str_ends_with($expression, '*');
        $expression = rtrim($expression, '* ');

        if (trim($expression, '@ ') === '') {
            return null;
        }

        $words = array_map(fn (string $word) => preg_quote($word, '/'), explode(' ', $expression));

        return '/'.(str_starts_with($expression, '@') ? '' : '(?<![\p{L}\p{N}._+\-])').implode('\s+', $words).self::addressEnd($prefix).'/u';
    }

    /**
     * What may follow an expression with "@" in an address (milestone 30, refinement 8). The domain of an address is
     * the part after its last "@", so an expression ends the address, and an expression with a trailing asterisk is
     * followed by no other "@". A trusted address or domain in a quoted local part ('"invoices@acme.example"@evil.test',
     * or 'invoices@acme.example@evil.test' as an ENVELOPE joins it) is therefore no address of that domain.
     */
    private static function addressEnd(bool $prefix): string
    {
        return $prefix ? '(?=[^@]*\z)' : '\z';
    }

    /**
     * Character offset (not byte) of a byte offset in the normalized text.
     */
    public function characterOffset(int $byteOffset): int
    {
        return mb_strlen(substr($this->normalized, 0, $byteOffset));
    }

    /**
     * The part of the text between two character offsets (end null = to the end).
     */
    public function slice(int $start, ?int $end = null): self
    {
        return new self(mb_substr($this->original, $start, $end === null ? null : max(0, $end - $start)));
    }

    /**
     * At most $length characters of the original around the given character range.
     */
    public function excerpt(int $start, int $length, int $limit = 80): string
    {
        $before = max(0, intdiv($limit - min($length, $limit), 2));
        $from = max(0, $start - $before);

        return trim((string) preg_replace('/\s+/u', ' ', mb_substr($this->spaced, $from, $limit)));
    }
}
