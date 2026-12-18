<?php

namespace AiSuggest\Text;

/**
 * Case- and diacritics-insensitive comparison (the same folding the core uses for rules), and whitespace
 * normalization for checking that an evidence quote really occurs in the document text.
 */
final class Folding
{
    private const GROUPS = [
        'a' => 'áàâäãåāăą', 'c' => 'çćĉċč', 'd' => 'ďđ', 'e' => 'éèêëēĕėęě', 'g' => 'ĝğġģ', 'h' => 'ĥħ', 'i' => 'íìîïĩīĭįı',
        'j' => 'ĵ', 'k' => 'ķ', 'l' => 'ĺļľŀł', 'n' => 'ñńņň', 'o' => 'óòôöõøōŏő', 'r' => 'ŕŗř', 's' => 'śŝşšß', 't' => 'ţťŧ',
        'u' => 'úùûüũūŭůűų', 'w' => 'ŵ', 'y' => 'ýŷÿ', 'z' => 'źżž',
    ];

    /**
     * @var array<string, string>|null
     */
    private static ?array $map = null;

    public static function fold(string $text): string
    {
        if (self::$map === null) {
            self::$map = [];
            foreach (self::GROUPS as $plain => $accented) {
                foreach (mb_str_split($accented) as $char) {
                    self::$map[$char] = $plain;
                }
            }
        }

        $folded = '';
        foreach (mb_str_split(mb_strtolower($text)) as $char) {
            $folded .= self::$map[$char] ?? $char;
        }

        return $folded;
    }

    /**
     * Folded, with every run of whitespace (spaces, tabs, line breaks) collapsed to one space.
     */
    public static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', self::fold($text)));
    }

    /**
     * Whitespace collapsed but letters kept as they are: an evidence quote must match literally.
     */
    public static function collapse(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
