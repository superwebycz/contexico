<?php

namespace Tests\Unit;

use App\Documents\ReferenceNumbers;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ComparesLongLists;
use Tests\TestCase;

/**
 * Milestone 18, part D: document numbers as the linking reads them — tokens, the canonical form, the numbers that are
 * never document numbers, own numbers in names (also the real shapes of names in the user's archive) and the number
 * after a label.
 */
class ReferenceNumbersTest extends TestCase
{
    use ComparesLongLists;

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function canonicalForms(): array
    {
        return [
            'hyphens' => ['FV-2026-0042', 'FV-2026-42'],
            'slashes' => ['FV/2026/42', 'FV-2026-42'],
            'spaces and lower case' => ['fv 2026 0042', 'FV-2026-42'],
            'prefix glued to digits' => ['FV2026-0042', 'FV-2026-42'],
            'one block of digits stays one group' => ['FV20260042', 'FV-20260042'],
            'space after the prefix' => ['PO 4183', 'PO-4183'],
            'leading zeros of a group' => ['OBJ-2026-01101', 'OBJ-2026-1101'],
            'only zeros' => ['DB-000', 'DB-0'],
            'dots and underscores' => ['SML.2026_107', 'SML-2026-107'],
            'letters between groups' => ['OBJ-DEMO-0101', 'OBJ-DEMO-101'],
            'diacritics' => ['Č-2026-1', 'C-2026-1'],
            'mixed segment' => ['SI000064', 'SI-64'],
        ];
    }

    #[DataProvider('canonicalForms')]
    public function test_the_canonical_form(string $token, string $canonical): void
    {
        $this->assertSame($canonical, ReferenceNumbers::canonical($token));
    }

    public function test_different_prefixes_and_digit_blocks_stay_different(): void
    {
        $this->assertNotSame(ReferenceNumbers::canonical('FV-2026-1042'), ReferenceNumbers::canonical('INV-2026-1042'));
        $this->assertNotSame(ReferenceNumbers::canonical('FV20260042'), ReferenceNumbers::canonical('FV-2026-0042'));
        $this->assertNotSame(ReferenceNumbers::canonical('20261101'), ReferenceNumbers::canonical('OBJ-2026-1101'), 'Never digits only.');
        $this->assertNotSame(ReferenceNumbers::canonical('PO-41831'), ReferenceNumbers::canonical('PO-4183'));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function acceptableTokens(): array
    {
        return [
            'invoice number' => ['FV-2026-1042', true],
            'eight digits' => ['20261101', true],
            'prefix and space' => ['PO 4183', true],
            'a year' => ['2026', false],
            'short number' => ['555', false],
            'four digits' => ['4083', false],
            'three characters' => ['A12', false],
            'no digit' => ['OBJEDNAVKA', false],
            'date with dots' => ['12.10.2026', false],
            'date with slashes' => ['10/12/2026', false],
            'iso date' => ['2026-10-12', false],
            'amount with a dot' => ['400.00', false],
            'amount with a comma' => ['1200,50', false],
            'start of an IBAN' => ['CZ00', false],
            'Czech VAT number' => ['CZ12345678', false],
            'too long' => [str_repeat('A1', 31), false],
            'date with hyphens' => ['12-10-2026', false],
            'two-digit year' => ['12.10.26', false],
            'two-digit year with slashes' => ['12/10/26', false],
            'date with underscores' => ['2026_10_12', false],
            'month and year' => ['10.2026', false],
            'year and month' => ['2026-12', false],
            'thousands' => ['145.200', false],
            'year and a number' => ['2026-1042', true],
            'year and a short number' => ['2026/77', true],
            'an EIN with its label as the prefix' => ['EIN 123456789', false],
            'an ABN with its label as the prefix' => ['ABN 51824753556', false],
            'the German word ein is no label' => ['ein 12345', true],
        ];
    }

    #[DataProvider('acceptableTokens')]
    public function test_numbers_that_are_never_document_numbers(string $token, bool $acceptable): void
    {
        $this->assertSame($acceptable, ReferenceNumbers::acceptable($token));
    }

    public function test_tokens_of_a_text_keep_a_capital_prefix_with_a_space_and_stop_at_punctuation(): void
    {
        $tokens = array_column(ReferenceNumbers::tokens("Purchase Order No. PO 4183.\nFaktura FV 2026 1042, dne 12. 10. 2026; SOD/2026/932)"), 'token');

        $this->assertSame(['PO 4183', 'FV 2026 1042', '12', '10', '2026', 'SOD/2026/932'], $tokens);
        $this->assertSame(['dne 12'], array_column(ReferenceNumbers::tokens('dne 12', anyCase: true), 'token'), 'A query accepts a lower case prefix.');
        $this->assertSame(['12'], array_column(ReferenceNumbers::tokens('dne 12'), 'token'), 'A text needs a capital prefix.');
        $this->assertSame(['FV 2026 1042', '145'], array_column(ReferenceNumbers::tokens('FV 2026 1042 145'), 'token'), 'At most one more digit group after a prefix.');
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function names(): array
    {
        return [
            'file name of an order in the archive' => ['101-order-po-2026-6555-stonebridge', ['po-2026-6555']],
            'name with the number' => ['Faktura FV-2026-0001 (koncept)', ['FV-2026-0001']],
            'name without a number' => ['Rámcová smlouva Kancelář Alfa', []],
            'amendment number is too short' => ['Dodatek č. 1 k rámcové smlouvě', []],
            'slashes' => ['Smlouva o dílo SOD/2026/932', ['SOD/2026/932']],
            'a date is not a number' => ['Faktura 12.10.2026 Alfa', []],
            'mixed segment' => ['Faktura SI000064 Alfa', ['SI000064']],
            'digits only' => ['Smlouva 2026/77', ['2026/77']],
            'the order number of the measurement set' => ['102-order-po-2026-1103-brightline', ['po-2026-1103']],
            'a date after the number' => ['Faktura FV-2026-1042 12.10.2026', ['FV-2026-1042']],
            'an iso date after the number' => ['FV-2026-1042 2026-10-12', ['FV-2026-1042']],
            'a quantity after the number' => ['Objednávka PO-2026-1102 2 ks', ['PO-2026-1102']],
            'digits after a word' => ['Smlouva o dílo 2026/932', ['dílo 2026/932', '2026/932']],
            'prefix and space' => ['FV 2026-1042', ['FV 2026-1042']],
            'the number the name cites' => ['Dobropis k faktuře FV-2026-1042', ['FV-2026-1042']],
        ];
    }

    /**
     * @param  list<string>  $numbers
     */
    #[DataProvider('names')]
    public function test_own_numbers_in_a_document_name(string $name, array $numbers): void
    {
        $this->assertSame($numbers, ReferenceNumbers::fromName($name));
    }

    public function test_the_number_after_a_label_on_the_same_or_the_next_line(): void
    {
        $text = "Číslo objednávky: OBJ-2026-01101\nDle smlouvy č. SOD/2026/932\nYour PO number:\nPO-2026-1102\nVaše objednávka č.: 2026\nČíslo smlouvy: 555\nPlnění podle smlouvy č. SML/2026/107, za říjen 2026.\nČíslo objednávky: IČO 12345678";
        $found = array_map(fn (array $match) => ['label' => $match['label'], 'token' => $match['token']], ReferenceNumbers::afterLabels($text, ['Číslo objednávky', 'smlouvy č.', 'Your PO number', 'Vaše objednávka č.', 'Číslo smlouvy']));

        $this->assertSame([
            ['label' => 'Číslo objednávky', 'token' => 'OBJ-2026-01101'],
            ['label' => 'smlouvy č.', 'token' => 'SOD/2026/932'],
            ['label' => 'smlouvy č.', 'token' => 'SML/2026/107'],
            ['label' => 'Your PO number', 'token' => 'PO-2026-1102'],
        ], $found, 'A year, a short number and an IČO after a label give nothing.');
        $this->assertSame([], ReferenceNumbers::afterLabels("Číslo objednávky: neuvedeno, viz příloha s textem 2026-1234\n", ['Číslo objednávky']), 'Too many words between the label and a number.');
        $this->assertSame(['OBJ-1234'], array_column(ReferenceNumbers::afterLabels('ČÍSLO OBJEDNÁVKY OBJ-1234', ['cislo objednavky']), 'token'), 'Labels ignore case and diacritics.');
        $this->assertSame([0, 16], [ReferenceNumbers::afterLabels('ČÍSLO OBJEDNÁVKY OBJ-1234', ['cislo objednavky'])[0]['start'], ReferenceNumbers::afterLabels('ČÍSLO OBJEDNÁVKY OBJ-1234', ['cislo objednavky'])[0]['end']], 'The span of the label.');
    }

    /**
     * Milestone 22, part A1: a number right after an identifier label the reader of identifiers knows (also of other
     * countries) is never a document number; EIN, FEIN and ABN only in capitals, so the German "ein" is no label.
     */
    public function test_a_number_after_an_identifier_label_of_other_countries_is_no_document_number(): void
    {
        foreach (['EIN: ', 'Supplier FEIN ', 'Employer ID: ', 'Employer Identification Number: ', 'ABN ', 'Australian Business Number: ', 'Company Number: ', 'Company Registration No: ', 'Company Registration Number: ',
            'VAT Number: ', 'VAT ID No.: ', 'VAT Registration No: ', 'EU VAT No: ', 'Federal Tax ID: ', 'USt-IdNr.: ', 'USt-ID: ', 'Umsatzsteuer-ID: ', 'UID-Nr.: ', 'IČO:                              '] as $before) {
            $this->assertTrue(ReferenceNumbers::afterIdentifierLabel($before), $before);
        }
        foreach (['Bitte geben Sie Ihre Kundennummer ein: ', 'Ein: ', 'fein ', 'abn ', 'Order: ', 'Číslo objednávky: '] as $before) {
            $this->assertFalse(ReferenceNumbers::afterIdentifierLabel($before), $before);
        }
        $this->assertSame([], ReferenceNumbers::afterLabels("Invoice Number      EIN: 12-3456789\nINV-2026-001", ['Invoice Number']), 'The EIN beside the label is no invoice number.');
        $this->assertSame([], ReferenceNumbers::afterLabels('Invoice Number      Company Number: 12345678', ['Invoice Number']));
        $this->assertSame(['INV-2026-001'], array_column(ReferenceNumbers::afterLabels("Invoice Number\nINV-2026-001", ['Invoice Number']), 'token'));
    }

    public function test_in_a_text_with_columns_the_number_comes_from_the_cell_under_the_label(): void
    {
        $headers = "Číslo smlouvy:\tČíslo objednávky:\nSML-2026-107\tOBJ-2026-1101";
        $this->assertSame(['Číslo objednávky' => 'OBJ-2026-1101', 'Číslo smlouvy' => 'SML-2026-107'], array_column(ReferenceNumbers::afterLabels($headers, ['Číslo objednávky', 'Číslo smlouvy']), 'token', 'label'));
        $this->assertSame(['PO-2026-1102'], array_column(ReferenceNumbers::afterLabels("Invoice number\tOrder number\nINV-2026-1042\tPO-2026-1102", ['Order number']), 'token'));
        $this->assertSame([], ReferenceNumbers::afterLabels("Dodavatel:\tČíslo objednávky:\nAlfa s.r.o.", ['Číslo objednávky']), 'A next line with other cells gives nothing.');
        $this->assertSame([], ReferenceNumbers::afterLabels("Číslo smlouvy:\tČíslo objednávky: OBJ-2026-2", ['Číslo smlouvy']), 'Never across a column gap into another label.');
        $this->assertSame(['OBJ-2026-1101'], array_column(ReferenceNumbers::afterLabels("Číslo objednávky:\tOBJ-2026-1101\nDalší řádek 2026-5555", ['Číslo objednávky']), 'token'), 'The value in the cell beside the label.');
    }

    /**
     * Every occurrence of the labels with the number and the character span; the expected results are those of the
     * reading before milestone 27 (refinement 22: the faster reading gives exactly the same result).
     *
     * @return array<string, array{string, list<array{string, string|null, int, int}>}>
     */
    public static function labelledTexts(): array
    {
        return [
            'label on every line and a value after empty lines' => ["Číslo objednávky: OBJ-2026-1\nČíslo objednávky: OBJ-2026-2\nČíslo objednávky:\n\n  \nOBJ-2026-3", [['Číslo objednávky', 'OBJ-2026-1', 0, 16], ['Číslo objednávky', 'OBJ-2026-2', 29, 45], ['Číslo objednávky', 'OBJ-2026-3', 58, 74], ['objednávk*', 'OBJ-2026-1', 6, 15], ['objednávk*', 'OBJ-2026-2', 35, 44], ['objednávk*', null, 64, 73]]],
            'characters of four bytes before the label' => ["😀😀 Číslo objednávky: OBJ-2026-4\n€ Číslo objednávky:\tOBJ-2026-5", [['Číslo objednávky', 'OBJ-2026-4', 3, 19], ['Číslo objednávky', 'OBJ-2026-5', 34, 50], ['objednávk*', 'OBJ-2026-4', 9, 18], ['objednávk*', 'OBJ-2026-5', 40, 49]]],
            'CRLF lines' => ["Číslo objednávky:\r\nOBJ-2026-6\r\nYour PO number: PO-2026-7\r\n", [['Číslo objednávky', 'OBJ-2026-6', 0, 16], ['objednávk*', null, 6, 15], ['Your PO number', 'PO-2026-7', 31, 45]]],
            'Office row in the stored text (cells divided by tabs)' => ["Položka\tČíslo objednávky:\tMnožství\n1\tOBJ-2026-1101\t5\nČíslo smlouvy:\tSML-2026-107\tČíslo objednávky:", [['Číslo objednávky', 'OBJ-2026-1101', 8, 24], ['Číslo objednávky', null, 81, 97], ['objednávk*', null, 14, 23], ['objednávk*', null, 87, 96], ['Číslo smlouvy', 'SML-2026-107', 53, 66]]],
            'cells divided by tabs' => ["Dodavatel\tČíslo objednávky\nAlfa\tOBJ-2026-8\nDodavatel\tČíslo objednávky\nAlfa\tBeta\tOBJ-2026-9", [['Číslo objednávky', 'OBJ-2026-8', 10, 26], ['Číslo objednávky', null, 53, 69], ['objednávk*', null, 16, 25], ['objednávk*', null, 59, 68]]],
            'label across a line break' => ["Číslo\nobjednávky OBJ-2026-10", [['Číslo objednávky', 'OBJ-2026-10', 0, 16], ['objednávk*', 'OBJ-2026-10', 6, 15]]],
            'label at the end of the text' => ["Faktura\nČíslo objednávky", [['Číslo objednávky', null, 8, 24], ['objednávk*', null, 14, 23]]],
            'ß and İ before the label' => ["Straße İ Číslo objednávky: OBJ-2026-11\nİİ ČÍSLO OBJEDNÁVKY\n\t\nOBJ-2026-12", [['Číslo objednávky', 'OBJ-2026-11', 9, 25], ['Číslo objednávky', 'OBJ-2026-12', 42, 58], ['objednávk*', 'OBJ-2026-11', 15, 24], ['objednávk*', null, 48, 57]]],
            'label followed only by empty lines' => ["Číslo objednávky:\n\n\t\n   \n", [['Číslo objednávky', null, 0, 16], ['objednávk*', null, 6, 15]]],
        ];
    }

    /**
     * @param  list<array{string, string|null, int, int}>  $expected
     */
    #[DataProvider('labelledTexts')]
    public function test_label_matches_give_the_same_result_as_before(string $text, array $expected): void
    {
        $found = array_map(fn (array $match) => [$match['label'], $match['token'], $match['start'], $match['end']], ReferenceNumbers::labelMatches($text, ['Číslo objednávky', 'objednávk*', 'Your PO number', 'Číslo smlouvy']));

        $this->assertSame($expected, $found);
    }

    /**
     * Milestone 27, refinement 22: 2 MB of stored text with the label on every line (the value beside it, on the
     * next line and in the cell under it) reads in seconds; before, every label read the whole text before and after
     * it again.
     */
    public function test_a_label_on_every_line_of_two_megabytes_reads_in_seconds(): void
    {
        $text = '';
        $expected = [];
        for ($i = 0; strlen($text) < 2 * 1024 * 1024; $i++) {
            $number = 'OBJ-2026-'.(10000 + $i);
            $expected[] = $number;
            $text .= match ($i % 10) {
                3 => "Číslo objednávky:\n$number\tPoložka $i\n",
                7 => "Dodavatel\tČíslo objednávky\nAlfa s.r.o.\t$number\n",
                default => "Číslo objednávky:\t$number\tPoložka $i\t".($i * 3).",50 Kč\n",
            };
        }

        $start = microtime(true);
        $found = ReferenceNumbers::labelMatches($text, ['Číslo objednávky']);
        $elapsed = microtime(true) - $start;

        $this->assertSameLongList($expected, array_column($found, 'token'));
        $last = (int) mb_strrpos($text, 'Číslo objednávky');
        $starts = array_column($found, 'start');
        $ends = array_column($found, 'end');
        $this->assertSame([$last, $last + 16], [end($starts), end($ends)], 'The span of the last label counts characters, not bytes.');
        $this->assertLessThan(15.0, $elapsed, 'Every label must read only the lines around it.');
    }
}
