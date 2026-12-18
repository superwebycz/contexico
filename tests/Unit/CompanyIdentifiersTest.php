<?php

namespace Tests\Unit;

use App\Documents\CompanyIdentifiers;
use App\Settings\AppSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Milestone 19, part A3: the reader of company and tax identifiers — the value right after a label on the same line,
 * glued columns, the labels and the normalization of the brief's table, the fields that count, and the one rule of
 * comparison (company with company, VAT with VAT, a company identifier with a Czech VAT number through its digits).
 */
class CompanyIdentifiersTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function texts(): array
    {
        return [
            'IČO and DIČ after a supplier' => ['Dodavatel: Kancelář Alfa s.r.o., IČO: 12345678, DIČ: CZ12345678', ['company 12345678', 'vat CZ12345678']],
            'glued columns of pdftotext' => ["IČO: 87654321IČO: 61835297\nDIČ: CZ87654321DIČ: CZ61835297", ['company 87654321', 'company 61835297', 'vat CZ87654321', 'vat CZ61835297']],
            'glued with another label' => ['DIČ: CZ52019374VAT ID: DE123456789', ['vat CZ52019374', 'vat DE123456789']],
            'English labels in the middle of a line' => ['Supplier: Riverside Logistics Ltd, Company ID: 70412583, VAT ID: CZ70412583', ['company 70412583', 'vat CZ70412583']],
            'Company No and VAT No with dots' => ['Hollow Oak Consulting Ltd, Company No.: 09417256, VAT No.: GB294173658', ['company 09417256', 'vat GB294173658']],
            'Reg No with seven digits is padded' => ['(1) Crestline Consulting Ltd, Reg. No. 2032579, with its registered office', ['company 02032579']],
            'short IČ is padded to 8' => ['IČ: 64582', ['company 00064582']],
            'Tax ID and VAT' => ['Tax ID: NL123456789B01 VAT: ATU12345678', ['vat NL123456789B01', 'vat ATU12345678']],
            'groups separated by spaces' => ['IČO: 123 45 678, DIČ: CZ 123 45 678', ['company 12345678', 'vat CZ12345678']],
            'without diacritics and in lower case' => ['ico: 12345678 dic: CZ12345678', ['company 12345678', 'vat CZ12345678']],
            'UK company number with letters' => ['Company No.: SC123456', ['company SC123456']],
            'a value is read once' => ["IČO: 12345678\nIČO: 12345678", ['company 12345678']],
            'value on the next line' => ["IČO:\n24681357", []],
            'no IBAN' => ['IBAN: CZ00 1234 5678 9012 3456 7890', []],
            'no SWIFT or BIC' => ['SWIFT: KOMBCZPP BIC: GIBACZPX', []],
            'a VAT rate is not a VAT number' => ['VAT 21 %: 4 200,00 Kč', []],
            'a VAT amount with a currency' => ['VAT: EUR 21.00, VAT: CZK 4 200,00', []],
            'a sentence with VAT' => ['Prices exclude VAT. Please confirm the order.', []],
            'all zeros are a placeholder' => ['Company No. 00000000 (fictional)Reg. No. 2992712', ['company 02992712']],
            'Slovak IČ DPH is not an IČO' => ['IČ DPH: SK2045812903DIČ: CZ52019374', ['vat CZ52019374']],
            'VAT Reg No is a VAT label, not a company number' => ['VAT Reg No: GB 294 1736 58', ['vat GB294173658']],
            'VAT Reg. No. glued with a company number' => ['VAT Reg. No.: GB123456789 Company No.: 01234567', ['vat GB123456789', 'company 01234567']],
            'VAT number and VAT registration number' => ["VAT number: CZ12345678\nVAT registration number: GB123456789", ['vat CZ12345678', 'vat GB123456789']],
            'VAT ID No' => ['VAT ID No.: DE123456789', ['vat DE123456789']],
            'a currency amount glued under a VAT label' => ['VAT: EUR1500, VAT: CZK2100', []],
            'IČ/DIČ with both values' => ['IČ/DIČ: 25596642/CZ25596642', ['company 25596642', 'vat CZ25596642']],
            'IČO / DIČ with spaces and groups' => ['IČO / DIČ: 123 45 678 / CZ 123 45 678', ['company 12345678', 'vat CZ12345678']],
            'IČ/DIČ with the DIČ only' => ['IČ/DIČ: CZ25596642', ['vat CZ25596642']],
            'groups end at 8 digits before a quantity' => ['IČO: 123 45 678 2 ks', ['company 12345678']],
            'groups end at 8 digits before an amount' => ['DIČ: CZ 123 45 678 1 500,00', ['vat CZ12345678']],
            'a capital word glued after the digits' => ["IČO: 12345678TEL: 777\nDIČ: CZ12345678FAKTURA", ['company 12345678', 'vat CZ12345678']],
            'IČ inside DIČ is not a label' => ['DIČ: CZ12345678', ['vat CZ12345678']],
            'a following word ends the value' => ['DIČ: CZ52019374Podpis', ['vat CZ52019374']],
            'a Czech DIČ under an IČO label is not an IČO' => ['IČO: CZ12345678', []],
            'CZ and seven digits is not an IČO' => ['IČO: CZ1234567', []],
            'too few digits' => ['IČO: 1234', []],
            'no check digit is tested' => ['IČO: 12345671', ['company 12345671']],
            'a Tax ID in the EIN form is a company' => ['Tax ID: 12-3456789', ['company 123456789']],
        ];
    }

    /**
     * Milestone 22, part A1: the labels of the set tests/Fixtures/counterparties and the brief's table — a company label
     * takes today's company rule, EIN and ABN their fixed length, Tax ID and Federal Tax ID only the form 12-3456789,
     * the German and Austrian VAT labels today's VAT rule; generic registration labels, the SSN form and abbreviations
     * in small letters are never read.
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function labelsOfOtherCountries(): array
    {
        return [
            'Company Registration No' => ['Contractor: Harrowgate Joinery Ltd, Company Registration No: 07294613', ['company 07294613']],
            'Company Registration Number' => ['Company Registration Number: 7294613', ['company 07294613']],
            'Company Number of a Scottish company' => ['Glenmorrow Print Ltd, Company Number: SC123456', ['company SC123456']],
            'EIN with the hyphen' => ['EIN: 12-3456789', ['company 123456789']],
            'EIN without the hyphen' => ['EIN 123456789', ['company 123456789']],
            'FEIN with nine bare digits' => ['Vendor: Cedar Ridge Supply LLC, FEIN: 123456789', ['company 123456789']],
            'Employer ID, Employer ID Number and Employer Identification Number' => ["Employer ID: 12-3456789\nEmployer ID Number: 987654321\nEmployer Identification Number: 11-2233445", ['company 123456789', 'company 987654321', 'company 112233445']],
            'Federal Tax ID in the EIN form' => ['Federal Tax ID: 12-3456789', ['company 123456789']],
            'a Tax ID VAT number stays a VAT number' => ['Tax ID: NL123456789B01', ['vat NL123456789B01']],
            'a Federal Tax ID VAT number is a VAT number too' => ["Federal Tax ID: NL123456789B01\nFederal Tax ID DE123456789", ['vat NL123456789B01', 'vat DE123456789']],
            'an EIN label never merges into VAT' => ['VAT EIN: 12-3456789', ['company 123456789']],
            'an ABN label never merges into VAT' => ['VAT ABN 63 418 270 935', ['company 63418270935']],
            'an EIN label never joins a VAT label by a slash' => ['EIN/VAT: 12-3456789/DE123456789', []],
            'a Tax ID label never joins an EIN label by a slash' => ['Tax ID/EIN: NL123456789B01/12-3456789', []],
            'ABN of 11 digits in groups' => ['ABN 63 418 270 935', ['company 63418270935']],
            'ABN with the brief\'s value is not cut at 8 digits' => ['ABN: 51 824 753 556', ['company 51824753556']],
            'Australian Business Number' => ['Australian Business Number: 51824753556', ['company 51824753556']],
            'ABN groups end at 11 digits before a quantity' => ['ABN 63 418 270 935 12 units', ['company 63418270935']],
            'USt-IdNr. with spaces' => ['USt-IdNr.: DE 274 961 538', ['vat DE274961538']],
            'USt-ID and Umsatzsteuer-ID' => ['USt-ID: DE123456789, Umsatzsteuer-ID: DE987654321', ['vat DE123456789', 'vat DE987654321']],
            'UID-Nr. of Austria' => ['UID-Nr.: ATU61938275', ['vat ATU61938275']],
            'EU VAT No and EU VAT ID' => ["EU VAT No: FR 41 503 918 274\nEU VAT ID: NL123456789B01", ['vat FR41503918274', 'vat NL123456789B01']],
            'glued columns of EIN labels' => ['EIN: 12-3456789EIN: 98-7654321', ['company 123456789', 'company 987654321']],
            'a Czech IČO still ends at 8 digits' => ['IČO: 123 45 678 2 ks, DIČ: CZ12345678', ['company 12345678', 'vat CZ12345678']],
            'the SSN form under Tax ID' => ['Tax ID: 123-45-6789', []],
            'the SSN form under EIN' => ['EIN: 123-45-6789', []],
            'nine bare digits under Tax ID' => ['Tax ID: 123456789', []],
            'nine bare digits under Federal Tax ID' => ['Federal Tax ID: 123456789', []],
            'an EIN of the wrong length' => ['EIN: 12-345678, FEIN: 1234567890', []],
            'an EIN followed by more digits' => ['EIN: 12-3456789-1', []],
            'an ABN of 10 or 12 digits' => ["ABN 63 418 270 93\nABN 63 418 270 9351", []],
            'Handelsregister HRB' => ['Handelsregister: HRB 12345', []],
            'a phone number in the EIN form' => ['Tel: 12-3456789', []],
            'Charity Registration No' => ['Charity Registration No: 1123456', []],
            'Customer Registration No' => ['Customer Registration No: 2345678', []],
            'Registration No without Company' => ['Registration No: 07294613', []],
            'CRN with a letter' => ['CRN: 123 456 789A', []],
            'CRN with 8 digits' => ['CRN: 12345678', []],
            'the German word ein' => ['Bitte geben Sie bei der Zahlung Ihre Kundennummer ein: 401927365', []],
            'abbreviations in small letters' => ["ein: 123456789\nEin: 123456789\nfein: 123456789\nabn 63 418 270 935", []],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('labelsOfOtherCountries')]
    public function test_the_reader_takes_the_labels_of_other_countries_by_the_shape_of_their_value(string $text, array $expected): void
    {
        $this->assertSame($expected, array_map(fn (array $identifier) => $identifier['kind'].' '.$identifier['value'], CompanyIdentifiers::inText($text)));
    }

    /**
     * Milestone 22, part A1: the short label Reg No of milestone 19 reads as before, also right after a legal form or a
     * wide gap (the new labels never change it).
     */
    public function test_reg_no_reads_as_in_milestone_19(): void
    {
        $read = fn (string $text) => array_map(fn (array $identifier) => $identifier['kind'].' '.$identifier['value'], CompanyIdentifiers::inText($text));

        $this->assertSame(['company 02032579'], $read('(1) Crestline Consulting Ltd, Reg. No. 2032579, with its registered office'));
        $this->assertSame(['company 12345678', 'company 23456789', 'company 34567890', 'company 01234567', 'company 02345678', 'company 03456789', 'company 04567890'], $read("Alfa s.r.o. Reg. No. 12345678\nAlfa a.s. Reg. No.: 23456789\nAlfa GmbH Reg No 34567890\nAcme Inc. Reg. No. 1234567\nAcme LLC Reg No 2345678\nAcme Corp Reg No 3456789\nSupplier    Reg. No.: 4567890"));
        $this->assertSame(['vat GB294173658'], $read('VAT Reg No: GB 294 1736 58'), 'After VAT it is still the VAT label.');
    }

    /**
     * Milestone 22, part A1: every quote and field value the set tests/Fixtures/counterparties declares as not read
     * gives nothing on its own.
     */
    public function test_nothing_the_counterparties_set_declares_as_not_read_is_read(): void
    {
        /** @var array{types: array<string, array{fields: list<array{key: string, name: string}>}>, documents: array<string, array{type: string}>, not_read: array<string, list<array{quote?: string, field?: string, value?: string, why: string}>>} $set */
        $set = json_decode((string) file_get_contents(base_path('tests/Fixtures/counterparties/expected.json')), true, 512, JSON_THROW_ON_ERROR);
        $checked = 0;
        foreach ($set['not_read'] as $document => $entries) {
            $names = array_column($set['types'][$set['documents'][$document]['type']]['fields'], 'name', 'key');
            foreach ($entries as $entry) {
                if (isset($entry['quote'])) {
                    $this->assertSame([], CompanyIdentifiers::inText($entry['quote']), "$document: {$entry['quote']} ({$entry['why']})");
                } else {
                    $this->assertNull(CompanyIdentifiers::inField((string) ($entry['field'] ?? ''), $names[$entry['field'] ?? ''] ?? '', (string) ($entry['value'] ?? '')), "$document: field {$entry['why']}");
                }
                $checked++;
            }
        }
        $this->assertSame(15, $checked);
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('texts')]
    public function test_the_reader_takes_the_value_right_after_a_label(string $text, array $expected): void
    {
        $this->assertSame($expected, array_map(fn (array $identifier) => $identifier['kind'].' '.$identifier['value'], CompanyIdentifiers::inText($text)));
    }

    public function test_the_normalization_is_one_function_for_the_reader_and_the_setting(): void
    {
        $this->assertSame('01234567', CompanyIdentifiers::normalize(CompanyIdentifiers::COMPANY, '1234567'));
        $this->assertSame('12345678', CompanyIdentifiers::normalize(CompanyIdentifiers::COMPANY, ' 123 45 678 '));
        $this->assertSame('123456789012', CompanyIdentifiers::normalize(CompanyIdentifiers::COMPANY, '123456789012'));
        $this->assertSame('SC123456', CompanyIdentifiers::normalize(CompanyIdentifiers::COMPANY, 'sc123456'));
        $this->assertSame('CZ12345678', CompanyIdentifiers::normalize(CompanyIdentifiers::VAT, 'cz 1234 5678'));
        $this->assertSame('GB294173658', CompanyIdentifiers::normalize(CompanyIdentifiers::VAT, "GB\u{00A0}294 1736 58"));
        $this->assertSame('CHE123456789', CompanyIdentifiers::normalize(CompanyIdentifiers::VAT, 'CHE 123456789'), 'A Swiss VAT number, not an amount in Swiss francs.');
        foreach (['', '1234', '00000000', 'CZ12345678', 'CZ1234567', 'SK1234', 'SK2045812903', 'CZK12345', 'abc', '12-345678', '1234567890123'] as $value) {
            $this->assertNull(CompanyIdentifiers::normalize(CompanyIdentifiers::COMPANY, $value), "company $value");
        }
        foreach (['', '12345678', 'CZ', 'CZ00000000', 'EUR21', 'EUR1500', 'CZK 2100', 'USD12345678', 'CZ1234567', 'CZ12345678TEL', 'INCLUDED', 'C12345678', 'CZ-12345678'] as $value) {
            $this->assertNull(CompanyIdentifiers::normalize(CompanyIdentifiers::VAT, $value), "vat $value");
        }
        $this->assertNull(CompanyIdentifiers::normalize('iban', 'CZ0012345678'));
    }

    /**
     * Milestone 22, part A1: a hyphen only in a whole company identifier of the EIN form, the same for a text, a field
     * and Naše firma; never the SSN form.
     */
    public function test_a_hyphen_is_kept_only_in_the_ein_form_of_a_company_identifier(): void
    {
        $this->assertSame('123456789', CompanyIdentifiers::normalize(CompanyIdentifiers::COMPANY, '12-3456789'));
        $this->assertSame('123456789', CompanyIdentifiers::normalize(CompanyIdentifiers::COMPANY, " 12-3456789\u{00A0}"));
        $this->assertSame('123456789', CompanyIdentifiers::normalize(CompanyIdentifiers::COMPANY, '123456789'));
        foreach (['123-45-6789', '12-345678', '1-23456789', '12-34567890', '12 - 3456789', '00-0000000', 'CZ-12345678'] as $value) {
            $this->assertNull(CompanyIdentifiers::normalize(CompanyIdentifiers::COMPANY, $value), "company $value");
        }
        foreach (['12-3456789', '123-45-6789', 'CZ-12345678'] as $value) {
            $this->assertNull(CompanyIdentifiers::normalize(CompanyIdentifiers::VAT, $value), "vat $value");
        }

        $this->assertSame([['ico' => '123456789', 'dic' => null]], AppSettings::ourCompanyRows([['ico' => '12-3456789', 'dic' => null]]), 'Naše firma takes an EIN like the reader.');
        $this->assertSame([], AppSettings::ourCompanyRows([['ico' => '123-45-6789', 'dic' => null]]), 'The SSN form is never our company either.');
    }

    public function test_text_fields_count_by_a_segment_of_the_key_or_a_whole_word_of_the_name(): void
    {
        $this->assertSame([CompanyIdentifiers::COMPANY], CompanyIdentifiers::fieldKinds('supplier_ico', 'Dodavatel'));
        $this->assertSame([CompanyIdentifiers::COMPANY], CompanyIdentifiers::fieldKinds('counterparty_ico', 'Protistrana'));
        $this->assertSame([CompanyIdentifiers::VAT], CompanyIdentifiers::fieldKinds('supplier_vat_id', 'Supplier'));
        $this->assertSame([CompanyIdentifiers::VAT], CompanyIdentifiers::fieldKinds('dic', 'Číslo'));
        $this->assertSame([CompanyIdentifiers::COMPANY], CompanyIdentifiers::fieldKinds('supplier', 'IČO dodavatele'));
        $this->assertSame([CompanyIdentifiers::COMPANY], CompanyIdentifiers::fieldKinds('party', 'Company ID'));
        $this->assertSame([CompanyIdentifiers::VAT], CompanyIdentifiers::fieldKinds('party', 'Tax ID of the customer'));
        $this->assertSame([CompanyIdentifiers::COMPANY, CompanyIdentifiers::VAT], CompanyIdentifiers::fieldKinds('party', 'IČ/DIČ'));
        foreach ([['icon', 'Ikona'], ['basic', 'Základ'], ['invoice_number', 'Číslo faktury'], ['vatrate', 'Sazba'], ['company', 'Company name'], ['supplier', 'Dodavatel (VATICAN)']] as [$key, $name]) {
            $this->assertSame([], CompanyIdentifiers::fieldKinds($key, $name), "$key / $name");
        }

        $this->assertSame(['kind' => CompanyIdentifiers::COMPANY, 'value' => '05201937'], CompanyIdentifiers::inField('supplier_ico', 'IČO dodavatele', '5201937'), 'A seven-digit IČO in a field is padded like in a text.');
        $this->assertSame(['kind' => CompanyIdentifiers::VAT, 'value' => 'CZ12345678'], CompanyIdentifiers::inField('party', 'IČ/DIČ', 'CZ12345678'));
        $this->assertNull(CompanyIdentifiers::inField('supplier_ico', 'IČO dodavatele', 'IČO: 12345678'), 'The whole value must be the identifier.');
        $this->assertNull(CompanyIdentifiers::inField('vat_rate', 'Sazba DPH', '21'));
        $this->assertNull(CompanyIdentifiers::inField('vat_amount', 'Částka DPH', 'CZK 2100'), 'An amount in a text field is not a VAT number.');
        $this->assertNull(CompanyIdentifiers::inField('vat_total', 'VAT total', 'EUR 1500'));
        $this->assertNull(CompanyIdentifiers::inField('supplier_ico', 'IČO dodavatele', 'CZ1234567'));
    }

    /**
     * Milestone 22, part A1: EIN and ABN fields by a segment of the key or a whole word of the name, Company No and
     * USt-IdNr by the name; a field named Tax ID tries a VAT number first and then only the whole EIN form.
     */
    public function test_ein_abn_and_tax_id_fields(): void
    {
        $this->assertSame([CompanyIdentifiers::COMPANY], CompanyIdentifiers::fieldKinds('supplier_ein', 'Supplier'));
        $this->assertSame([CompanyIdentifiers::COMPANY], CompanyIdentifiers::fieldKinds('supplier_abn', 'Supplier'));
        $this->assertSame([CompanyIdentifiers::COMPANY], CompanyIdentifiers::fieldKinds('party', 'EIN dodavatele'));
        $this->assertSame([CompanyIdentifiers::COMPANY], CompanyIdentifiers::fieldKinds('party', 'ABN of the supplier'));
        $this->assertSame([CompanyIdentifiers::COMPANY], CompanyIdentifiers::fieldKinds('party', 'Company No.'));
        $this->assertSame([CompanyIdentifiers::COMPANY], CompanyIdentifiers::fieldKinds('party', 'Company Number'));
        $this->assertSame([CompanyIdentifiers::VAT], CompanyIdentifiers::fieldKinds('party', 'USt-IdNr.'));
        $this->assertSame([CompanyIdentifiers::VAT], CompanyIdentifiers::fieldKinds('tax_id', 'Federal Tax ID'));
        foreach ([['weinberg', 'Weinberg'], ['cabnet', 'Cabinet'], ['einheit', 'Einheit'], ['company_name', 'Company name'], ['entry', 'Ein-/Ausgangsnummer'], ['direction', 'Ein- und Ausgang'], ['party', 'Kundennummer ein'], ['party', 'abn']] as [$key, $name]) {
            $this->assertSame([], CompanyIdentifiers::fieldKinds($key, $name), "$key / $name");
        }
        $this->assertNull(CompanyIdentifiers::inField('entry', 'Ein-/Ausgang', '20241105'), 'The German word ein in a field name is no EIN.');

        $company = fn (string $value) => ['kind' => CompanyIdentifiers::COMPANY, 'value' => $value];
        $this->assertSame($company('123456789'), CompanyIdentifiers::inField('supplier_ein', 'EIN dodavatele', '12-3456789'));
        $this->assertSame($company('123456789'), CompanyIdentifiers::inField('supplier_ein', 'Supplier', '123456789'));
        $this->assertSame($company('63418270935'), CompanyIdentifiers::inField('supplier_abn', 'Supplier', '63 418 270 935'));
        $this->assertSame($company('07294613'), CompanyIdentifiers::inField('party', 'Company No.', '7294613'));
        $this->assertSame(['kind' => CompanyIdentifiers::VAT, 'value' => 'DE274961538'], CompanyIdentifiers::inField('party', 'USt-IdNr.', 'DE 274 961 538'));
        $this->assertNull(CompanyIdentifiers::inField('supplier_ein', 'EIN dodavatele', '123-45-6789'), 'The SSN form in an EIN field is never read.');

        $this->assertSame(['kind' => CompanyIdentifiers::VAT, 'value' => 'NL123456789B01'], CompanyIdentifiers::inField('tax_id', 'Tax ID', 'NL123456789B01'));
        $this->assertSame($company('123456789'), CompanyIdentifiers::inField('tax_id', 'Tax ID', '12-3456789'));
        $this->assertSame($company('123456789'), CompanyIdentifiers::inField('party', 'Federal Tax ID', ' 12-3456789 '));
        $this->assertNull(CompanyIdentifiers::inField('tax_id', 'Tax ID', '123456789'), 'Nine bare digits under Tax ID are never read.');
        $this->assertNull(CompanyIdentifiers::inField('party', 'Federal Tax ID', '123456789'));
        $this->assertNull(CompanyIdentifiers::inField('tax_id', 'Tax ID', '123-45-6789'));
        $this->assertNull(CompanyIdentifiers::inField('tax_id', 'Tax', '12-3456789'), 'Only a field named Tax ID.');
    }

    /**
     * @return array<string, array{0: array{kind: string, value: string}, 1: array{kind: string, value: string}, 2: bool, 3: bool}>
     */
    public static function pairs(): array
    {
        $company = fn (string $value) => ['kind' => CompanyIdentifiers::COMPANY, 'value' => $value];
        $vat = fn (string $value) => ['kind' => CompanyIdentifiers::VAT, 'value' => $value];

        return [
            'company and company, same' => [$company('12345678'), $company('12345678'), true, true],
            'company and company, different' => [$company('12345678'), $company('87654321'), true, false],
            'VAT and VAT, same' => [$vat('CZ12345678'), $vat('CZ12345678'), true, true],
            'VAT and VAT, different countries' => [$vat('CZ12345678'), $vat('SK12345678'), true, false],
            'IČO and the Czech DIČ of the same company' => [$company('61835297'), $vat('CZ61835297'), true, true],
            'the Czech DIČ and the IČO in the other order' => [$vat('CZ61835297'), $company('61835297'), true, true],
            'IČO and the Czech DIČ of another company' => [$company('83057264'), $vat('CZ12345678'), true, false],
            'Company No and a foreign VAT No' => [$company('09417256'), $vat('GB294173658'), false, false],
            'IČO and a Czech DIČ of ten digits (a person)' => [$company('12345678'), $vat('CZ1234567890'), false, false],
            'IČO and a Slovak DIČ' => [$company('12345678'), $vat('SK12345678'), false, false],
        ];
    }

    /**
     * @param  array{kind: string, value: string}  $a
     * @param  array{kind: string, value: string}  $b
     */
    #[DataProvider('pairs')]
    public function test_comparability_and_a_match(array $a, array $b, bool $comparable, bool $same): void
    {
        $this->assertSame([$comparable, $same], [CompanyIdentifiers::comparable($a, $b), CompanyIdentifiers::same($a, $b)]);
    }

    public function test_the_counterparty_is_the_identifiers_without_our_company(): void
    {
        $identifiers = [
            ['kind' => CompanyIdentifiers::COMPANY, 'value' => '87654321'],
            ['kind' => CompanyIdentifiers::COMPANY, 'value' => '61835297'],
            ['kind' => CompanyIdentifiers::VAT, 'value' => 'CZ87654321'],
            ['kind' => CompanyIdentifiers::VAT, 'value' => 'CZ61835297'],
        ];

        $this->assertSame([$identifiers[1], $identifiers[3]], CompanyIdentifiers::without($identifiers, [['kind' => CompanyIdentifiers::COMPANY, 'value' => '87654321']]), 'Our IČO also takes out our Czech DIČ.');
        $this->assertSame([$identifiers[1], $identifiers[3]], CompanyIdentifiers::without($identifiers, [['kind' => CompanyIdentifiers::VAT, 'value' => 'CZ87654321']]), 'Our DIČ also takes out our IČO.');
        $this->assertSame($identifiers, CompanyIdentifiers::without($identifiers, []));
        $this->assertSame([], CompanyIdentifiers::without($identifiers, [['kind' => CompanyIdentifiers::COMPANY, 'value' => '87654321'], ['kind' => CompanyIdentifiers::COMPANY, 'value' => '61835297']]), 'A group of companies.');
    }

    public function test_a_remembered_name_is_found_as_whole_words_folded_and_must_be_long_enough(): void
    {
        $this->assertSame('uklid zeta s.r.o.', CompanyIdentifiers::nameKey("  Úklid\n ZETA   s.r.o. "));
        $keys = [7 => CompanyIdentifiers::nameKey('Úklid Zeta'), 8 => CompanyIdentifiers::nameKey('Lambda Facility s.r.o.'), 9 => CompanyIdentifiers::nameKey('Zeta')];
        $this->assertSame([7, 9], CompanyIdentifiers::namesIn("Dodavatel: UKLID zeta s.r.o.\nIČO: 87654321", $keys), 'Without diacritics and case.');
        $this->assertSame([8], CompanyIdentifiers::namesIn("Dodavatel: Lambda\nFacility s.r.o., IČ: 49261735", $keys), 'A line break counts as a space; punctuation of the name as written.');
        $this->assertSame([], CompanyIdentifiers::namesIn('Úklid Zetaservis, Lambda Facility sro, Zetka', $keys), 'Whole words only.');
        $this->assertSame([], CompanyIdentifiers::namesIn('Úklid Zeta', []));

        $this->assertSame('łodz trans ørsted straße', CompanyIdentifiers::nameKey('ŁÓDŹ Trans Ørsted Straße'), 'Only the diacritics the full text ignores too.');
        $keys = [1 => CompanyIdentifiers::nameKey('Łodz Trans'), 2 => CompanyIdentifiers::nameKey('Lodz Trans'), 3 => CompanyIdentifiers::nameKey('Orsted Service')];
        $this->assertSame([1], CompanyIdentifiers::namesIn('Dodavatel: ŁÓDŹ TRANS sp. z o.o.', $keys), 'ó and ź as the full text, ł never as l.');
        $this->assertSame([2], CompanyIdentifiers::namesIn('Dodavatel: Lódz Trans sp. z o.o.', $keys));
        $this->assertSame([], CompanyIdentifiers::namesIn('Supplier: Ørsted Service A/S', $keys), 'ø never as o.');

        foreach (['Lambda Facility', 'Brightline', 'Úklid Zeta', 'AB CD', 'Lambda', 'Abc D'] as $name) {
            $this->assertTrue(CompanyIdentifiers::nameLongEnough($name), $name);
        }
        foreach (['Zeta', 'Alfa.', 'Beta ', ' - ', 'Lambd', ' Lambd '] as $name) {
            $this->assertFalse(CompanyIdentifiers::nameLongEnough($name), $name);
        }
    }
}
