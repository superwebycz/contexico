<?php

namespace App\Documents;

/**
 * The optional summary of a document (milestone 15): one paragraph of plain text, at most 600 characters.
 * A module may suggest it for an incoming item; a person confirms, changes or writes it.
 */
final class Summary
{
    public const MAX = 600;

    /**
     * What counts as a tag in text from a module: an element (<b>, </p>, <br/>, <a href="…">), a comment or a
     * declaration. A comparison sign is no tag ("<5 %", ">3 %", "a<b"), unlike for strip_tags, which deletes everything
     * from "<" to the next ">".
     */
    public const TAGS = '/<[!?][^<>]*>|<\/?[a-z][a-z0-9-]*(?:\s[^<>]*)?\/?>/iu';

    /**
     * Control and bidirectional characters removed, whitespace collapsed; an empty text is no summary.
     * Text from a module also loses its tags.
     */
    public static function clean(?string $text, bool $stripTags = false, int $max = self::MAX): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = $stripTags ? (string) preg_replace(self::TAGS, '', $text) : $text;
        $text = (string) preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
