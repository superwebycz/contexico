<?php

namespace Tests\Unit;

use App\Documents\RelationHints;
use App\Search\DateTokens;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Milestone 19, part B2: how the core reads the quote of a mention of another document without a number — cleaned like
 * a reason of a module (no tags, control, zero-width or bidi characters), and its subject words without the dates, the
 * words of the types, the words a query reads itself, the stopwords, the connecting words and the short words.
 */
class RelationHintsTest extends TestCase
{
    /**
     * @var array<int, list<string>>
     */
    private const VOCABULARY = [
        1 => ['Faktura', 'faktura', 'faktury', 'invoice'],
        2 => ['Smlouva', 'smlouva', 'smlouvy', 'smlouvě', 'smlouvu', 'contract', 'agreement', 'agreements'],
        3 => ['Objednávka', 'objednávka', 'PO'],
    ];

    /**
     * @return array<string, array{0: string, 1: list<string>, 2: list<string>}>
     */
    public static function quotes(): array
    {
        return [
            'an amendment, Czech' => ['k rámcové smlouvě ze dne 3. 2. 2026', ['rámcové'], ['2026-02-03']],
            'an invoice without subject' => ['dle smlouvy ze dne 15. 6. 2026', [], ['2026-06-15']],
            'subject words' => ['smlouvy o servisu tiskáren ze dne 12. 5. 2026', ['servisu', 'tiskáren'], ['2026-05-12']],
            'English' => ['under the framework agreement dated 10 March 2026', ['framework'], ['2026-03-10']],
            'English, two words' => ['under the cleaning services agreement dated 12 May 2026', ['cleaning', 'services'], ['2026-05-12']],
            'na základě, podle' => ['na základě Smlouvy podle zadání', ['zadání'], []],
            'a type word in capitals and quotes' => ['"PO" k objednávce kancelářských židlí', ['objednávce', 'kancelářských', 'židlí'], []],
            'only connecting and type words' => ['dle smlouvy ze dne', [], []],
            'each word once, as written' => ['Servis servis SERVIS', ['Servis'], []],
        ];
    }

    /**
     * @param  list<string>  $words
     * @param  list<string>  $dates
     */
    #[DataProvider('quotes')]
    public function test_the_subject_words_and_dates_of_a_quote(string $quote, array $words, array $dates): void
    {
        $this->assertSame($words, RelationHints::words($quote, self::VOCABULARY, 3));
        $this->assertSame($dates, DateTokens::find($quote));
    }

    public function test_words_shorter_than_the_full_text_knows_are_no_subject(): void
    {
        $this->assertSame(['dodávky', 'nábytku'], RelationHints::words('smlouvy o dodávky nábytku', self::VOCABULARY, 3));
        $this->assertSame(['dodávkách'], RelationHints::words('smlouvy o dodávkách nábytku', self::VOCABULARY, 8), 'innodb_ft_min_token_size of the server decides.');
        $this->assertSame(['ab'], RelationHints::words('smlouvy ab', self::VOCABULARY, 2));
    }

    public function test_a_quote_is_kept_without_tags_control_zero_width_and_bidi_characters(): void
    {
        $this->assertSame('k rámcové smlouvě ze dne 3. 2. 2026', RelationHints::clean("k\u{202E} rámcové\t smlouvě <b>ze</b> dne\u{200B}\n 3. 2. 2026\u{2066}"));
        $this->assertSame('', RelationHints::clean("\u{202E}\u{2069}\u{FEFF}"));
        $this->assertSame('a < b > c', RelationHints::flatten("a\u{202A} <\u{0007} b > c"), 'The text keeps what looks like a tag; only the invisible characters go.');
    }
}
