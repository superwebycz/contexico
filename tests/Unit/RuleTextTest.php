<?php

namespace Tests\Unit;

use App\Classification\RuleText;
use App\Classification\SafeRegex;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RuleTextTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function expressions(): array
    {
        return [
            'whole word' => ['Faktura za služby', 'faktura', true],
            'not a part of a word' => ['Faktura za služby', 'faktur', false],
            'prefix with asterisk' => ['Fakturace služeb', 'faktur*', true],
            'prefix finds plural' => ['Dvě faktury', 'faktur*', true],
            'case and diacritics' => ['DAŇOVÝ DOKLAD', 'danovy doklad', true],
            'expression without diacritics in text with them' => ['daňový doklad', 'DAŇOVÝ doklad', true],
            'multiple words across white space' => ["daňový\n   doklad", 'daňový doklad', true],
            'words in wrong order' => ['doklad daňový', 'daňový doklad', false],
            'word followed by digits is not the word' => ['faktura2026', 'faktura', false],
            'punctuation is a boundary' => ['(faktura)', 'faktura', true],
            'empty expression never matches' => ['faktura', '*', false],
        ];
    }

    #[DataProvider('expressions')]
    public function test_contains_matches_whole_words_after_normalization(string $text, string $expression, bool $expected): void
    {
        $this->assertSame($expected, (new RuleText($text))->contains($expression));
    }

    public function test_one_expression_per_line_and_blank_lines_are_ignored(): void
    {
        $this->assertSame(['faktura', 'daňový doklad', 'dobropis*'], RuleText::expressions("faktura\n\n  daňový doklad  \r\ndobropis*\n*\n"));
    }

    public function test_normalization_keeps_one_character_per_character_line_breaks_and_column_gaps(): void
    {
        $text = new RuleText("Žluťoučký\tkůň\u{00A0}x\nÚPĚL");

        $this->assertSame(mb_strlen($text->original), mb_strlen($text->normalized));
        $this->assertSame("zlutoucky\tkun x\nupel", $text->normalized, 'The tab is the column boundary of the stored text.');
        $this->assertSame("Žluťoučký\tkůň x\nÚPĚL", $text->spaced);
        $this->assertTrue($text->contains('žluťoučký kůň'), 'Conditions take the column gap as white space.');
    }

    public function test_text_is_limited_to_the_configured_number_of_characters(): void
    {
        config(['contexico.classification.text_limit' => 10]);

        $this->assertSame('0123456789', RuleText::limited('0123456789faktura')?->original);
        $this->assertFalse(RuleText::limited('0123456789faktura')->contains('faktura'));
        $this->assertNull(RuleText::limited(null));
    }

    public function test_excerpt_is_at_most_eighty_characters_around_the_value(): void
    {
        $text = new RuleText(str_repeat('a', 200).'HODNOTA'.str_repeat('b', 200));

        $excerpt = $text->excerpt(200, 7);

        $this->assertLessThanOrEqual(80, mb_strlen($excerpt));
        $this->assertStringContainsString('HODNOTA', $excerpt);
    }

    public function test_invalid_regular_expressions_are_rejected_when_saved(): void
    {
        $this->assertNull(SafeRegex::compileError('FV-\d{4}'));
        $this->assertNotNull(SafeRegex::compileError('(unclosed'));
        $this->assertNotNull(SafeRegex::compileError('[a-'));
        $this->assertNotNull(SafeRegex::compileError("a\x01b"));
        $this->assertNull(SafeRegex::compileError('VS:\s*(\d+)', 1));
        $this->assertSame('groups', SafeRegex::compileError('VS:\s*\d+', 1));
        $this->assertSame('groups', SafeRegex::compileError('(a)(b)', 1));
        $this->assertNull(SafeRegex::compileError('(?:a)(b)', 1));
    }

    public function test_regular_expressions_are_unicode_and_case_insensitive_but_keep_diacritics(): void
    {
        $this->assertTrue(SafeRegex::match('daňový\s+doklad', 'DAŇOVÝ DOKLAD')['matched']);
        $this->assertFalse(SafeRegex::match('danovy doklad', 'DAŇOVÝ DOKLAD')['matched']);
        $this->assertSame('42', SafeRegex::match('FV-\d+-0*(\d+)', 'číslo FV-2026-0042')['groups'][1][0]);
    }

    public function test_pathological_expression_over_fifty_thousand_characters_ends_quickly_as_an_error(): void
    {
        $start = microtime(true);

        $result = SafeRegex::match('(a+)+$', str_repeat('a', 50000).'!');

        $this->assertTrue($result['error']);
        $this->assertFalse($result['matched']);
        $this->assertLessThan(5.0, microtime(true) - $start, 'The backtracking limit bounds the time.');
        $this->assertSame(1, preg_match('/a/', 'a'), 'PCRE settings are restored afterwards.');
    }
}
