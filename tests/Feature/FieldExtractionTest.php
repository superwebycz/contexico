<?php

namespace Tests\Feature;

use App\Classification\FieldExtractor;
use App\Classification\ValueConverter;
use App\Enums\FieldType;
use App\Models\Department;
use App\Models\DocumentType;
use App\Models\DocumentTypeField;
use App\Models\FieldExtractionRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FieldExtractionTest extends TestCase
{
    use RefreshDatabase;

    private const INVOICE = "Faktura – daňový doklad\nČíslo faktury: FV-2026-0042\nVariabilní symbol: 20260042\nDatum splatnosti: 15. 10. 2026\nCelkem k úhradě: 12 345,50 Kč\n";

    private function type(): DocumentType
    {
        $type = DocumentType::factory()->create();
        $type->defineFields([
            ['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'variable_symbol', 'name' => 'VS', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'due_date', 'name' => 'Splatnost', 'data_type' => 'date', 'required' => false, 'options' => null],
            ['key' => 'total', 'name' => 'Celkem', 'data_type' => 'amount', 'required' => false, 'options' => null],
            ['key' => 'quantity', 'name' => 'Množství', 'data_type' => 'number', 'required' => false, 'options' => null],
            ['key' => 'kind', 'name' => 'Druh', 'data_type' => 'select', 'required' => false, 'options' => ['Přijatá', 'Vydaná']],
            ['key' => 'department', 'name' => 'Oddělení', 'data_type' => 'department_ref', 'required' => false, 'options' => null],
            ['key' => 'owner', 'name' => 'Vlastník', 'data_type' => 'user_ref', 'required' => false, 'options' => null],
        ]);

        return $type;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function rule(DocumentType $type, string $key, int $priority, array $attributes): FieldExtractionRule
    {
        $rule = new FieldExtractionRule;
        $rule->forceFill(['document_type_id' => $type->id, 'field_key' => $key, 'priority' => $priority, ...$attributes])->save();

        return $rule;
    }

    /**
     * @return array<string, array{value: mixed, rule_id: int, evidence: string, label: string|null, occurrence: int, scope: bool}>
     */
    private function extract(DocumentType $type, ?string $text): array
    {
        return app(FieldExtractor::class)->extract($type->refresh(), $text);
    }

    public function test_anchor_reads_a_token_or_the_rest_of_the_line(): void
    {
        $type = $this->type();
        $number = $this->rule($type, 'invoice_number', 1, ['method' => 'anchor', 'labels' => ['Číslo faktury'], 'read' => 'token']);
        $this->rule($type, 'due_date', 2, ['method' => 'anchor', 'labels' => ['Datum splatnosti'], 'read' => 'line']);
        $this->rule($type, 'total', 3, ['method' => 'anchor', 'labels' => ['Celkem k úhradě'], 'read' => 'line']);
        $this->rule($type, 'variable_symbol', 4, ['method' => 'anchor', 'labels' => ['VS', 'Variabilní symbol:'], 'read' => 'token']);

        $found = $this->extract($type, self::INVOICE);

        $this->assertSame('FV-2026-0042', $found['invoice_number']['value']);
        $this->assertSame($number->id, $found['invoice_number']['rule_id']);
        $this->assertSame('2026-10-15', $found['due_date']['value']);
        $this->assertSame(['value' => 12345.5, 'currency' => 'CZK'], $found['total']['value']);
        $this->assertSame('20260042', $found['variable_symbol']['value']);
        foreach ($found as $field) {
            $this->assertLessThanOrEqual(80, mb_strlen($field['evidence']));
        }
        $this->assertStringContainsString('FV-2026-0042', $found['invoice_number']['evidence']);
    }

    public function test_anchor_handles_colons_spaces_trailing_punctuation_and_case(): void
    {
        $type = $this->type();
        $this->rule($type, 'variable_symbol', 1, ['method' => 'anchor', 'labels' => ['variabilni SYMBOL'], 'read' => 'token']);

        $this->assertSame('123456', $this->extract($type, "VARIABILNÍ SYMBOL  :   123456.\n")['variable_symbol']['value']);
        $this->assertSame('987', $this->extract($type, 'Variabilní symbol 987, děkujeme')['variable_symbol']['value']);
    }

    public function test_reading_a_token_takes_whole_dates_amounts_and_numbers_that_contain_spaces(): void
    {
        $type = $this->type();
        $this->rule($type, 'due_date', 1, ['method' => 'anchor', 'labels' => ['Datum splatnosti'], 'read' => 'token']);
        $this->rule($type, 'total', 2, ['method' => 'anchor', 'labels' => ['Celkem k úhradě'], 'read' => 'token']);
        $this->rule($type, 'quantity', 3, ['method' => 'anchor', 'labels' => ['Množství'], 'read' => 'token']);
        $text = "Datum splatnosti: 29. 9. 2026 Variabilní symbol: 202601754\nCELKEM K ÚHRADĚ: 15 947,80 Kč\nMnožství: 1 200 ks";

        $found = $this->extract($type, $text);

        $this->assertSame('2026-09-29', $found['due_date']['value']);
        $this->assertSame(['value' => 15947.8, 'currency' => 'CZK'], $found['total']['value'], 'Never just the first part (15).');
        $this->assertSame(1200, $found['quantity']['value']);
    }

    public function test_a_token_value_must_start_right_after_the_label_on_the_same_line(): void
    {
        $type = $this->type();
        $this->rule($type, 'due_date', 1, ['method' => 'anchor', 'labels' => ['Datum vystavení'], 'read' => 'token']);
        $this->rule($type, 'total', 2, ['method' => 'anchor', 'labels' => ['Celkem'], 'read' => 'token']);

        $found = $this->extract($type, "Datum vystavení:\nOdběratel s.r.o. 8. 9. 2026\nPopis Množství Celkem\nkrabice 120 ks 6 534,00 Kč\nCelkem: 15 947,80 Kč");

        $this->assertArrayNotHasKey('due_date', $found, 'A value on another line is not guessed.');
        $this->assertSame(['value' => 15947.8, 'currency' => 'CZK'], $found['total']['value'], 'A column header without a value is skipped.');
    }

    public function test_reading_the_rest_of_the_line_finds_a_date_after_other_words(): void
    {
        $type = $this->type();
        $this->rule($type, 'due_date', 1, ['method' => 'anchor', 'labels' => ['Datum vystavení'], 'read' => 'line']);

        $this->assertSame('2026-09-08', $this->extract($type, 'Datum vystavení: dne 8. 9. 2026 Bankovní účet: 1151802512/0300')['due_date']['value']);
    }

    private const TWO_COLUMNS = "Dodavatel:\tOdběratel:\nKancelář Plus a.s.\tTestovací s.r.o.\nIČO: 12345678\tIČO: 87654321\nČíslo faktury: FV-2026-0042\tDatum splatnosti: 15. 10. 2026\nCelkem\t1 000,00 Kč\nCelkem k úhradě:\t12 345,50 Kč\tZaokrouhlení: 0,50 Kč\n";

    public function test_labels_are_tried_in_their_order_not_by_their_position_in_the_text(): void
    {
        $type = $this->type();
        $text = "Splatnost: viz smlouva\nDatum splatnosti: 1. 2. 2027\nSplatnost: 3. 4. 2028";
        $rule = $this->rule($type, 'due_date', 1, ['method' => 'anchor', 'labels' => ['Datum splatnosti', 'Splatnost'], 'read' => 'line']);

        $this->assertSame('2027-02-01', $this->extract($type, $text)['due_date']['value']);

        $rule->forceFill(['labels' => ['Splatnost', 'Datum splatnosti']])->save();
        $found = $this->extract($type, $text);
        $this->assertSame('2028-04-03', $found['due_date']['value'], 'The first label wins even when the second one is earlier in the text.');
        $this->assertSame('Splatnost', $found['due_date']['label']);
        $this->assertSame(2, $found['due_date']['occurrence'], 'The first occurrence did not convert, the second did.');
    }

    public function test_total_due_listed_first_wins_over_an_earlier_total(): void
    {
        $type = $this->type();
        $this->rule($type, 'total', 1, ['method' => 'anchor', 'labels' => ['Celkem k úhradě', 'Celkem'], 'read' => 'line']);

        $found = $this->extract($type, self::TWO_COLUMNS);

        $this->assertSame(['value' => 12345.5, 'currency' => 'CZK'], $found['total']['value']);
        $this->assertSame('Celkem k úhradě', $found['total']['label']);
    }

    public function test_two_column_invoice_line_stays_in_its_column_and_line_full_reads_all_columns(): void
    {
        $type = $this->type();
        $this->rule($type, 'invoice_number', 1, ['method' => 'anchor', 'labels' => ['Číslo faktury'], 'read' => 'line']);
        $this->rule($type, 'variable_symbol', 2, ['method' => 'anchor', 'labels' => ['Číslo faktury'], 'read' => 'line_full']);
        $this->rule($type, 'due_date', 3, ['method' => 'anchor', 'labels' => ['Datum splatnosti'], 'read' => 'line']);

        $found = $this->extract($type, self::TWO_COLUMNS);

        $this->assertSame('FV-2026-0042', $found['invoice_number']['value'], 'Nothing from the right column.');
        $this->assertSame('FV-2026-0042 Datum splatnosti: 15. 10. 2026', $found['variable_symbol']['value'], 'line_full reads the other columns too (the previous "line").');
        $this->assertSame('2026-10-15', $found['due_date']['value']);
    }

    public function test_a_column_gap_right_after_the_label_is_skipped(): void
    {
        $type = $this->type();
        $this->rule($type, 'total', 1, ['method' => 'anchor', 'labels' => ['Celkem k úhradě'], 'read' => 'token']);

        $this->assertSame(['value' => 12345.5, 'currency' => 'CZK'], $this->extract($type, self::TWO_COLUMNS)['total']['value'], 'Values aligned to the right are read; the next gap ends them.');
    }

    public function test_occurrence_first_nth_and_last(): void
    {
        $type = $this->type();
        $rule = $this->rule($type, 'quantity', 1, ['method' => 'anchor', 'labels' => ['IČO'], 'read' => 'token']);
        $text = "IČO: 12345678\nIČO: 87654321\nIČO: 11223344\nIČO: viz výše";
        $value = fn () => $this->extract($type, $text)['quantity']['value'] ?? null;

        $this->assertSame(12345678, $value());
        foreach ([2 => 87654321, 3 => 11223344, -1 => 11223344] as $occurrence => $expected) {
            $rule->forceFill(['occurrence' => $occurrence])->save();
            $this->assertSame($expected, $value(), "occurrence $occurrence");
        }

        $rule->forceFill(['occurrence' => 4])->save();
        $this->assertNull($value(), 'The 4th occurrence does not convert and nothing follows.');
        $rule->forceFill(['occurrence' => 5])->save();
        $this->assertNull($value(), 'There is no 5th occurrence.');
    }

    public function test_regex_occurrence_takes_the_nth_or_the_last_match(): void
    {
        $type = $this->type();
        $rule = $this->rule($type, 'variable_symbol', 1, ['method' => 'regex', 'pattern' => 'IČO:\s*(\d{8})']);
        $text = "IČO: 12345678\nIČO: 87654321\nIČO: 11223344";
        $value = fn () => $this->extract($type, $text)['variable_symbol'] ?? null;

        $this->assertSame(['12345678', 1], [$value()['value'] ?? null, $value()['occurrence'] ?? null]);
        $rule->forceFill(['occurrence' => 2])->save();
        $this->assertSame('87654321', $value()['value'] ?? null);
        $rule->forceFill(['occurrence' => -1])->save();
        $this->assertSame(['11223344', 3], [$value()['value'] ?? null, $value()['occurrence'] ?? null]);
        $this->assertNull($value()['label'] ?? null);
        $rule->forceFill(['occurrence' => 4])->save();
        $this->assertNull($value());
    }

    public function test_scope_tells_the_supplier_and_the_customer_apart(): void
    {
        $type = $this->type();
        $text = "Dodavatel: Kancelář Plus a.s.\nIČO: 12345678\nOdběratel: Testovací s.r.o.\nIČO: 87654321\nPlatba převodem";
        $supplier = $this->rule($type, 'variable_symbol', 1, ['method' => 'anchor', 'labels' => ['IČO'], 'read' => 'token', 'scope_after' => ['Dodavatel'], 'scope_before' => ['Odběratel']]);
        $customer = $this->rule($type, 'invoice_number', 2, ['method' => 'anchor', 'labels' => ['IČO'], 'read' => 'token', 'scope_after' => ['Odběratel', 'Kupující']]);

        $found = $this->extract($type, $text);
        $this->assertSame('12345678', $found['variable_symbol']['value']);
        $this->assertTrue($found['variable_symbol']['scope']);
        $this->assertSame('87654321', $found['invoice_number']['value']);

        $supplier->forceFill(['scope_after' => null, 'scope_before' => ['Odběratel']])->save();
        $customer->forceFill(['scope_after' => ['Prodávající']])->save();
        $found = $this->extract($type, $text);
        $this->assertSame('12345678', $found['variable_symbol']['value'], 'Before only.');
        $this->assertArrayNotHasKey('invoice_number', $found, 'A missing start of the scope means no suggestion, never a guess from the whole text.');

        $supplier->forceFill(['scope_before' => [':']])->save();
        $this->assertFalse($this->extract($type, $text)['variable_symbol']['scope'], 'A label that normalizes to nothing is no scope.');
    }

    public function test_scope_applies_to_regex_too(): void
    {
        $type = $this->type();
        $this->rule($type, 'variable_symbol', 1, ['method' => 'regex', 'pattern' => 'IČO:\s*(\d{8})', 'scope_after' => ['Odběratel']]);

        $this->assertSame('87654321', $this->extract($type, "Dodavatel\nIČO: 12345678\nOdběratel\nIČO: 87654321")['variable_symbol']['value']);
    }

    public function test_ten_labels_are_tried(): void
    {
        $type = $this->type();
        $labels = array_map(fn (int $i) => "Štítek $i", range(1, 9));
        $this->rule($type, 'variable_symbol', 1, ['method' => 'anchor', 'labels' => [...$labels, 'VS'], 'read' => 'token']);

        $this->assertSame('VS', $this->extract($type, 'VS: 777')['variable_symbol']['label']);
    }

    public function test_regex_takes_the_first_capture_and_rules_of_one_field_run_by_priority(): void
    {
        $type = $this->type();
        $this->rule($type, 'invoice_number', 1, ['method' => 'regex', 'pattern' => 'Objednávka:\s*(\S+)']);
        $second = $this->rule($type, 'invoice_number', 2, ['method' => 'regex', 'pattern' => 'faktury:\s*(FV-\d{4}-\d+)']);
        $this->rule($type, 'invoice_number', 3, ['method' => 'anchor', 'labels' => ['Faktura'], 'read' => 'token']);

        $found = $this->extract($type, self::INVOICE);

        $this->assertSame('FV-2026-0042', $found['invoice_number']['value']);
        $this->assertSame($second->id, $found['invoice_number']['rule_id']);
    }

    public function test_rule_of_a_field_missing_in_the_current_version_is_ignored(): void
    {
        $type = $this->type();
        $this->rule($type, 'invoice_number', 1, ['method' => 'anchor', 'labels' => ['Číslo faktury'], 'read' => 'token']);
        $this->rule($type, 'removed_field', 2, ['method' => 'anchor', 'labels' => ['Variabilní symbol'], 'read' => 'token']);
        $type->replaceFields([['key' => 'invoice_number', 'name' => 'Číslo', 'data_type' => 'text', 'required' => true, 'options' => null]]);

        $this->assertSame(['invoice_number'], array_keys($this->extract($type, self::INVOICE)));
    }

    public function test_pathological_regex_does_not_block_and_other_fields_continue(): void
    {
        config(['contexico.classification.text_limit' => 60000]);
        $type = $this->type();
        $this->rule($type, 'variable_symbol', 1, ['method' => 'regex', 'pattern' => '(a+)+$']);
        $this->rule($type, 'invoice_number', 2, ['method' => 'anchor', 'labels' => ['Číslo faktury'], 'read' => 'token']);
        $start = microtime(true);

        $found = app(FieldExtractor::class)->extract($type->refresh(), self::INVOICE.str_repeat('a', 50000).'!', record: true);

        $this->assertLessThan(5.0, microtime(true) - $start);
        $this->assertSame(['invoice_number'], array_keys($found));
        $this->assertSame('regex_error', FieldExtractionRule::query()->where('field_key', 'variable_symbol')->value('last_error'));
    }

    public function test_no_text_means_no_suggestion(): void
    {
        $type = $this->type();
        $this->rule($type, 'invoice_number', 1, ['method' => 'anchor', 'labels' => ['Číslo faktury'], 'read' => 'token']);

        $this->assertSame([], $this->extract($type, null));
        $this->assertSame([], $this->extract($type, 'bez štítků'));
    }

    /**
     * @return array<string, array{0: string, 1: int|float|null}>
     */
    public static function numbers(): array
    {
        return [
            'space thousands, decimal comma' => ['12 345,50', 12345.5],
            'dot thousands, decimal comma' => ['12.345,50', 12345.5],
            'comma thousands, decimal dot' => ['12,345.50', 12345.5],
            'decimal comma' => ['12345,5', 12345.5],
            'negative' => ['-300', -300],
            'unicode minus' => ['−42,10', -42.1],
            'currency suffix' => ['1 234 567 Kč', 1234567],
            'currency prefix' => ['€ 99,90', 99.9],
            'non-breaking spaces' => ["12\u{00A0}345,50", 12345.5],
            'narrow spaces' => ["12\u{202F}345", 12345],
            'first number of the text' => ['celkem 120 a pak 300', 120],
            'ambiguous dot' => ['1.234', null],
            'ambiguous comma' => ['1,234', null],
            'thousands with three decimals is ambiguous' => ['12 345,500', null],
            'broken groups' => ['1.23.456', null],
            'date is not a number' => ['15. 10. 2026', null],
            'no digits' => ['bez čísla', null],
        ];
    }

    #[DataProvider('numbers')]
    public function test_numbers_are_converted_only_when_unambiguous(string $raw, int|float|null $expected): void
    {
        $field = new DocumentTypeField(['key' => 'q', 'name' => 'Q', 'data_type' => FieldType::Number, 'required' => false]);

        $this->assertSame($expected, app(ValueConverter::class)->convert($field, $raw)['value'] ?? null);
    }

    public function test_amount_carries_a_supported_currency_or_none(): void
    {
        $field = new DocumentTypeField(['key' => 'a', 'name' => 'A', 'data_type' => FieldType::Amount, 'required' => false]);
        $converter = app(ValueConverter::class);

        $this->assertSame(['value' => 1500, 'currency' => 'EUR'], $converter->convert($field, '1 500 EUR')['value'] ?? null);
        $this->assertSame(['value' => 10.5, 'currency' => 'USD'], $converter->convert($field, '$10.50')['value'] ?? null);
        $this->assertSame(['value' => 12345.5, 'currency' => 'CZK'], $converter->convert($field, '12 345,50 Kč')['value'] ?? null);
        $this->assertSame(['value' => 100, 'currency' => null], $converter->convert($field, '100')['value'] ?? null);
        $this->assertNull($converter->convert($field, '1.234 Kč'));
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function dates(): array
    {
        return [
            'd.m.yyyy' => ['5.3.2026', '2026-03-05'],
            'dd.mm.yyyy' => ['05.03.2026', '2026-03-05'],
            'd. m. yyyy' => ['5. 3. 2026', '2026-03-05'],
            'iso' => ['2026-03-05', '2026-03-05'],
            'slashes, day first' => ['5/3/2026', '2026-03-05'],
            'genitive month' => ['5. března 2026', '2026-03-05'],
            'genitive month without diacritics' => ['15. ríjna 2026', '2026-10-15'],
            'června vs července' => ['1. července 2026', '2026-07-01'],
            'in a sentence' => ['splatné do 31. 12. 2026 včetně', '2026-12-31'],
            'English day first' => ['13 September 2026', '2026-09-13'],
            'English short month' => ['5 Mar 2026', '2026-03-05'],
            'English month first' => ['October 17, 2026', '2026-10-17'],
            'English ordinal' => ['March 2nd, 2026', '2026-03-02'],
            'English in a sentence' => ['This Agreement is concluded on 13 September 2026 and takes effect', '2026-09-13'],
            'English capitals' => ['DUE 30 NOVEMBER 2026', '2026-11-30'],
            'US slashes when day first is impossible' => ['10/17/2026', '2026-10-17'],
            'ambiguous slashes stay day first' => ['03/04/2026', '2026-04-03'],
            'English month without a day' => ['September 2026', null],
            'two-digit year' => ['5.3.26', null],
            'non-existent date' => ['31. 2. 2026', null],
            'month 13' => ['1.13.2026', null],
            'nothing' => ['brzy', null],
        ];
    }

    #[DataProvider('dates')]
    public function test_dates_in_supported_formats(string $raw, ?string $expected): void
    {
        $field = new DocumentTypeField(['key' => 'd', 'name' => 'D', 'data_type' => FieldType::Date, 'required' => false]);

        $this->assertSame($expected, app(ValueConverter::class)->convert($field, $raw)['value'] ?? null);
    }

    public function test_select_needs_an_exact_normalized_match(): void
    {
        $field = new DocumentTypeField(['key' => 's', 'name' => 'S', 'data_type' => FieldType::Select, 'required' => false, 'options' => ['Přijatá', 'Vydaná']]);
        $converter = app(ValueConverter::class);

        $this->assertSame('Přijatá', $converter->convert($field, ' PRIJATA ')['value'] ?? null);
        $this->assertNull($converter->convert($field, 'Přijatá faktura'));
    }

    public function test_references_need_exactly_one_matching_active_record(): void
    {
        Department::factory()->create(['name' => 'Účtárna', 'active' => true]);
        Department::factory()->create(['name' => 'Sklad', 'active' => false]);
        User::factory()->create(['name' => 'Jana Nováková']);
        User::factory()->create(['name' => 'Petr Dvořák']);
        User::factory()->create(['name' => 'petr dvorak']);
        $department = new DocumentTypeField(['key' => 'd', 'name' => 'D', 'data_type' => FieldType::DepartmentRef, 'required' => false]);
        $user = new DocumentTypeField(['key' => 'u', 'name' => 'U', 'data_type' => FieldType::UserRef, 'required' => false]);
        $converter = app(ValueConverter::class);

        $this->assertIsInt($converter->convert($department, 'uctarna')['value'] ?? null);
        $this->assertNull($converter->convert($department, 'Sklad'), 'Inactive department.');
        $this->assertNull($converter->convert($department, 'Neexistuje'));
        $this->assertIsInt($converter->convert($user, 'JANA NOVÁKOVÁ')['value'] ?? null);
        $this->assertNull($converter->convert($user, 'Petr Dvořák'), 'Two users match.');
    }

    public function test_text_is_trimmed_and_shortened_to_the_field_limit(): void
    {
        $field = new DocumentTypeField(['key' => 't', 'name' => 'T', 'data_type' => FieldType::Text, 'required' => false]);

        $this->assertSame('hodnota', app(ValueConverter::class)->convert($field, '  hodnota  ')['value'] ?? null);
        $this->assertSame('dodání 40 ks židlí', app(ValueConverter::class)->convert($field, "dodání 40 ks\n  židlí\n")['value'] ?? null, 'A value spanning lines is one line.');
        $this->assertSame(1000, mb_strlen((string) (app(ValueConverter::class)->convert($field, str_repeat('ž', 1200))['value'] ?? '')));
    }
}
