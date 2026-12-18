<?php

namespace App\Search;

class TextFolder
{
    private const GROUPS = [
        'a' => 'áàâäãåāăą', 'c' => 'çćĉċč', 'd' => 'ďđ', 'e' => 'éèêëēĕėęě', 'g' => 'ĝğġģ', 'h' => 'ĥħ', 'i' => 'íìîïĩīĭįı',
        'j' => 'ĵ', 'k' => 'ķ', 'l' => 'ĺļľŀł', 'n' => 'ñńņň', 'o' => 'óòôöõøōŏő', 'r' => 'ŕŗř', 's' => 'śŝşšß', 't' => 'ţťŧ',
        'u' => 'úùûüũūŭůűų', 'w' => 'ŵ', 'y' => 'ýŷÿ', 'z' => 'źżž',
    ];

    /**
     * The letters of GROUPS the collation of the full text (utf8mb4_unicode_ci) tells apart from their base letter.
     */
    private const COLLATION_DISTINCT = 'đħıŀłøßŧ';

    /**
     * @var array<string, string>|null
     */
    private static ?array $map = null;

    /**
     * @var array<string, string>|null
     */
    private static ?array $collationMap = null;

    public static function fold(string $text): string
    {
        self::$map ??= self::buildMap();

        return self::foldWith($text, self::$map);
    }

    /**
     * fold() only as far as the collation of the full text goes: the letters it tells apart from their base letter
     * (COLLATION_DISTINCT) stay, so "Łódź" folds to "łodz", which the full text never finds by "Lodz". Two texts this
     * makes the same are the same words for the full text too (milestone 19, part B3: the remembered names).
     */
    public static function foldLikeCollation(string $text): string
    {
        self::$collationMap ??= array_diff_key(self::$map ??= self::buildMap(), array_flip(mb_str_split(self::COLLATION_DISTINCT)));

        return self::foldWith($text, self::$collationMap);
    }

    /**
     * @param  array<string, string>  $map
     */
    private static function foldWith(string $text, array $map): string
    {
        $folded = '';

        foreach (mb_str_split($text) as $char) {
            $lower = mb_strtolower($char);
            $lower = mb_strlen($lower) === 1 ? $lower : $char;
            $folded .= $map[$lower] ?? $lower;
        }

        return $folded;
    }

    /**
     * Case and diacritics insensitive regular expression matching any needle at the start of a word
     * (MariaDB LOCATE compares accents exactly, so the snippet anchor uses REGEXP_INSTR instead).
     *
     * @param  list<string>  $needles
     */
    public static function pattern(array $needles): string
    {
        return '(?i)(?<![\p{L}\p{N}])(?:'.implode('|', array_map(self::regex(...), $needles)).')';
    }

    /**
     * One needle as a diacritics insensitive regular expression, without the word anchor.
     */
    public static function regex(string $needle): string
    {
        return implode('', array_map(self::characterClass(...), mb_str_split(self::fold($needle))));
    }

    private static function characterClass(string $char): string
    {
        if (trim($char) === '') {
            return '\s+';
        }

        $variants = $char.(self::GROUPS[$char] ?? '');

        return mb_strlen($variants) === 1 ? preg_quote($char, '/') : '['.$variants.']';
    }

    /**
     * @return array<string, string>
     */
    private static function buildMap(): array
    {
        $map = [];

        foreach (self::GROUPS as $base => $accented) {
            foreach (mb_str_split($accented) as $char) {
                $map[$char] = $base;
            }
        }

        return $map;
    }
}
