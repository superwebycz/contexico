<?php

namespace Tests\Unit;

use App\Documents\DocumentFilterLibrary;
use App\Models\Role;
use PHPUnit\Framework\TestCase;

/**
 * Milestone 26, part 0, assumption 5: what Role::key (the key of the unique names of roles and groups) makes of names
 * in other scripts today. Cyrillic, Greek, ß and æ are transliterated and the key may be longer than the name (Щ → shh,
 * ß → ss; at most five characters for one character, U+104C). A name of only emoji or of a script without
 * transliteration (Chinese, Japanese) has an empty key, and an emoji between words leaves its spaces behind, so names
 * that differ only by their emoji share a key.
 */
final class RoleKeyScriptsTest extends TestCase
{
    /**
     * What a failure after an update of the transliteration tables means.
     */
    private const RECHECK = ' Failing after an update of voku/portable-ascii (Str::ascii): measure assumption 5 again.';

    public function test_the_key_of_names_in_other_scripts(): void
    {
        $names = ['Счета-фактуры поставщиков', 'Τιμολόγια προμηθευτών', 'Straße', 'STRASSE', 'Læger', 'Æble', 'Faktury přijaté', '🧾📄', '発注書', 'Faktury 🧾', 'Faktury 📄', 'Faktury 🧾 2026'];

        $this->assertSame([
            'Счета-фактуры поставщиков' => ['sceta-faktury postavshhikov', 27, 25],
            'Τιμολόγια προμηθευτών' => ['timologhia promitheftwn', 23, 21],
            'Straße' => ['strasse', 7, 6],
            'STRASSE' => ['strasse', 7, 7],
            'Læger' => ['laeger', 6, 5],
            'Æble' => ['aeble', 5, 4],
            'Faktury přijaté' => ['faktury prijate', 15, 15],
            '🧾📄' => ['', 0, 2],
            '発注書' => ['', 0, 3],
            'Faktury 🧾' => ['faktury ', 8, 9],
            'Faktury 📄' => ['faktury ', 8, 9],
            'Faktury 🧾 2026' => ['faktury  2026', 13, 14],
        ], array_combine($names, array_map(fn (string $name) => [Role::key($name), strlen(Role::key($name)), mb_strlen($name)], $names)),
            'The key, its length in bytes (all ASCII) and the length of the name.'.self::RECHECK);
    }

    public function test_the_key_of_a_personal_filter_keeps_the_characters_role_key_drops(): void
    {
        $whole = ['Faktury přijaté', 'Счета-фактуры поставщиков', 'Τιμολόγια προμηθευτών', 'Straße', 'Læger', '  Faktury   2026 ', "e\u{0301}clair", str_repeat("\u{104C}", 60)];
        $this->assertSame(array_map(fn (string $name) => trim(Role::key($name)), $whole), array_map(fn (string $name) => DocumentFilterLibrary::nameKey($name), $whole),
            'A name Role::key keeps whole has the key of Role::key.'.self::RECHECK);

        $names = ['🧾📄', '発注書', 'Faktury 🧾', 'Faktury 📄', 'Faktury 🧾 2026', '請求書 2026', '領収書 2026', 'Rechnung ✓ A', 'RECHNUNG ✓ á', 'Ǆemal', 'ǅemal', 'Προμηθευτών 🧾', "👩\u{200D}💻 Tým"];
        $this->assertSame([
            '🧾📄' => '🧾📄',
            '発注書' => '発注書',
            'Faktury 🧾' => 'faktury 🧾',
            'Faktury 📄' => 'faktury 📄',
            'Faktury 🧾 2026' => 'faktury 🧾 2026',
            '請求書 2026' => '請求書 2026',
            '領収書 2026' => '領収書 2026',
            'Rechnung ✓ A' => 'rechnung ✓ a',
            'RECHNUNG ✓ á' => 'rechnung ✓ a',
            'Ǆemal' => 'ǆemal',
            'ǅemal' => 'ǆemal',
            'Προμηθευτών 🧾' => 'promitheftwn 🧾',
            "👩\u{200D}💻 Tým" => "👩\u{200D}💻 tym",
        ], array_combine($names, array_map(fn (string $name) => DocumentFilterLibrary::nameKey($name), $names)), 'A character without an ASCII form stays in lower case.'.self::RECHECK);
        $this->assertSame(60, mb_strlen(DocumentFilterLibrary::nameKey(str_repeat('🧾', 60))));
    }

    public function test_a_name_of_sixty_characters_may_give_a_key_of_up_to_three_hundred(): void
    {
        $this->assertSame([180, 120, 0, 300], array_map(fn (string $character) => strlen(Role::key(str_repeat($character, 60))), ['Щ', 'ß', '🧾', "\u{104C}"]), 'The keys of sixty characters.'.self::RECHECK);
        $this->assertSame('hnaik', Role::key("\u{104C}"), 'The longest transliteration of one character.'.self::RECHECK);
    }
}
