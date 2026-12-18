<?php

namespace Tests\Unit;

use App\Search\SearchQuery;
use App\Search\SnippetBuilder;
use App\Search\TextFolder;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SearchQueryTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function queries(): array
    {
        return [
            'single word' => ['smlouva', '+smlouva*'],
            'several words' => ['smlouva o dílo', '+smlouva* +dílo*'],
            'duplicates once' => ['Smlouva smlouva SMLOUVA', '+Smlouva*'],
            'operators stripped' => ['+smlouva -dílo ~x* <a> (b) @3', '+smlouva* +dílo*'],
            'phrase' => ['"žluťoučký kůň" úpěl', '+úpěl* +"žluťoučký kůň"'],
            'phrase punctuation' => ['"kůň, (úpěl)!"', '+"kůň úpěl"'],
            'unbalanced quote is plain words' => ['"kůň úpěl', '+kůň* +úpěl*'],
            'empty phrase ignored' => ['"" smlouva', '+smlouva*'],
            'phrase of short words dropped' => ['"a b" smlouva', '+smlouva*'],
            'phrase with one usable word' => ['"o dílo"', '+"o dílo"'],
            'sql characters' => ["' OR 1=1 --", ''],
            'digits' => ['2026/77 FV-0042', '+2026* +0042*'],
            'unicode letters' => ['Ελληνικά 日本語', '+Ελληνικά* +日本語*'],
            'emoji removed' => ['📄 smlouva', '+smlouva*'],
            'nul byte splits words' => ["abc\0def", '+abc* +def*'],
            'too long word dropped' => [str_repeat('x', 85).' smlouva', '+smlouva*'],
            'stopwords dropped' => ['smlouva the WITH for', '+smlouva*'],
            'only stopwords' => ['the with about', ''],
            'phrase with stopword kept' => ['"smlouva for you"', '+"smlouva for you"'],
            'phrase of stopwords dropped' => ['"the who"', ''],
            'stopword prefix of a word kept' => ['theater', '+theater*'],
            'longest token kept' => [str_repeat('y', 84), '+'.str_repeat('y', 84).'*'],
        ];
    }

    #[DataProvider('queries')]
    public function test_boolean_query_is_built_from_words_only(string $input, string $expected): void
    {
        $query = SearchQuery::parse($input, 3);

        $this->assertSame($expected, $query->boolean());
        $this->assertSame($expected === '', $query->isEmpty());
        $this->assertDoesNotMatchRegularExpression('/[\-<>()~@\']|\*\*|\+\+/', $query->boolean());
    }

    /**
     * @return array<string, array{string, string, list<list<string>>}>
     */
    public static function queriesWithDates(): array
    {
        return [
            'date only' => ['17.10.2026', '', [['2026-10-17']]],
            'Czech date with words' => ['faktura 17. října 2026', '+faktura*', [['2026-10-17']]],
            'English date with words' => ['invoice October 17, 2026', '+invoice*', [['2026-10-17']]],
            'ambiguous date' => ['03/04/2026', '', [['2026-03-04', '2026-04-03']]],
            'two dates' => ['2026-10-17 18.10.2026', '', [['2026-10-17'], ['2026-10-18']]],
            'date in quotes' => ['"17. 10. 2026"', '', [['2026-10-17']]],
            'date with operators' => ['+17.10.2026 -faktura* (Alza)', '+faktura* +Alza*', [['2026-10-17']]],
            'impossible date stays words' => ['31.02.2026', '+2026*', []],
            'numbers only' => ['2026 0042 77', '+2026* +0042*', []],
        ];
    }

    /**
     * @param  list<list<string>>  $dates
     */
    #[DataProvider('queriesWithDates')]
    public function test_dates_are_taken_out_of_the_query_and_kept_by_the_word_forms(string $input, string $boolean, array $dates): void
    {
        $query = SearchQuery::parse($input, 3);

        $this->assertSame($boolean, $query->boolean());
        $this->assertSame($dates, $query->dates);
        $this->assertSame($dates, $query->stemmed()->dates);
        $this->assertFalse($query->isEmpty());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function wordForms(): array
    {
        return [
            'Czech adjective' => ['svářečské', 'svářečsk'],
            'Czech plural' => ['kukly', 'kukl'],
            'Czech long ending' => ['tonerových', 'toner'],
            'no known ending' => ['kazet', 'kazet'],
            'English plural' => ['invoices', 'invoic'],
            'English -ies' => ['companies', 'compan'],
            'English -ing' => ['cleaning', 'clean'],
            'English -ed' => ['delivered', 'deliver'],
            'short word stays' => ['kuky', 'kuky'],
            'capitals kept' => ['Faktury', 'Faktur'],
            'digits stay exact' => ['FV2026s', 'FV2026s'],
        ];
    }

    #[DataProvider('wordForms')]
    public function test_common_endings_are_cut_off_longer_words(string $word, string $stem): void
    {
        $this->assertSame($stem, SearchQuery::stem($word));
    }

    public function test_word_forms_change_words_only_never_phrases(): void
    {
        $query = SearchQuery::parse('svářečské kukly "tonerových kazet"', 3)->stemmed();

        $this->assertSame('+svářečsk* +kukl* +"tonerových kazet"', $query->boolean());
        $this->assertSame(['+"tonerových kazet"', '+svářečsk*', '+kukl*'], $query->tokens());
    }

    public function test_minimum_token_size_comes_from_the_caller(): void
    {
        $this->assertSame('+ab* +abc*', SearchQuery::parse('a ab abc', 2)->boolean());
        $this->assertTrue(SearchQuery::parse('a ab', 3)->isEmpty());
    }

    public function test_needles_put_phrases_first(): void
    {
        $this->assertSame(['kůň úpěl', 'smlouva'], SearchQuery::parse('smlouva "kůň úpěl"', 3)->needles());
    }

    public function test_folding_removes_case_and_czech_diacritics(): void
    {
        $this->assertSame('prilis zlutoucky kun upel dabelske ody', TextFolder::fold('PŘÍLIŠ žluťoučký kůň úpěl ďábelské ódy'));
        $this->assertSame(mb_strlen('Ňůß'), mb_strlen(TextFolder::fold('Ňůß')), 'Folding keeps character positions.');
    }

    public function test_pattern_matches_word_starts_regardless_of_case_and_accents(): void
    {
        $pattern = '/'.str_replace('(?i)', '', TextFolder::pattern(['pribeh', 'zlutoucky kun'])).'/iu';

        $this->assertSame(1, preg_match($pattern, 'Můj PŘÍBĚH'));
        $this->assertSame(1, preg_match($pattern, 'žluťoučký  kůň'));
        $this->assertSame(0, preg_match($pattern, 'nepribeh'));
        $this->assertSame(0, preg_match($pattern, 'kůň žluťoučký'));
        $this->assertStringStartsWith('(?i)(?<![\p{L}\p{N}])(?:', TextFolder::pattern(['a']));
    }

    public function test_snippet_marks_whole_words_starting_with_a_needle(): void
    {
        $fragments = (new SnippetBuilder)->fragments('Smlouvy a SMLOUVA, nesmlouva', ['smlouv']);

        $this->assertSame([
            ['text' => 'Smlouvy', 'match' => true],
            ['text' => ' a ', 'match' => false],
            ['text' => 'SMLOUVA', 'match' => true],
            ['text' => ', nesmlouva', 'match' => false],
        ], $fragments);
    }

    public function test_snippet_marks_phrases_exactly_and_adds_ellipses(): void
    {
        $fragments = (new SnippetBuilder)->fragments('kůň žluťoučký kůň úpěl', ['zlutoucky kun'], true, true);

        $this->assertSame([
            ['text' => '…kůň ', 'match' => false],
            ['text' => 'žluťoučký kůň', 'match' => true],
            ['text' => ' úpěl…', 'match' => false],
        ], $fragments);
    }

    public function test_snippet_of_markup_stays_plain_text(): void
    {
        $fragments = (new SnippetBuilder)->fragments('<script>alert(1)</script>', ['script']);

        $this->assertSame('<script>alert(1)</script>', implode('', array_column($fragments, 'text')));
        $this->assertSame(['script', 'script'], array_values(array_column(array_filter($fragments, fn (array $f) => $f['match']), 'text')));
    }

    public function test_empty_snippet_input(): void
    {
        $this->assertSame([], (new SnippetBuilder)->fragments('', ['abc']));
        $this->assertSame([['text' => 'abc', 'match' => false]], (new SnippetBuilder)->fragments('abc', ['']));
    }
}
