<?php

namespace AiSuggest\Tests\Suggestion;

use AiSuggest\Catalog\Catalog;
use AiSuggest\Suggestion\OutputSchema;
use AiSuggest\Suggestion\PromptBuilder;
use AiSuggest\Suggestion\ReferenceRules;
use AiSuggest\Suggestion\Validator;
use AiSuggest\Tests\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * Contexico 0.18: the model may name the numbers of other documents the text cites. Only what the core would accept
 * is sent — a link target of the chosen type, the number whole in a literal quote, a number by the linking rules, not
 * the document's own number — and without link targets in the catalogue nothing changes.
 */
final class ReferencesTest extends TestCase
{
    private const TEXT = "Faktura – daňový doklad\nČíslo faktury: FV-2026-1001\nDodáno dle objednávky OBJ-2026-0107 ze dne 3. 10. 2026.\nRámcová smlouva SML/2026/12\nIČO: 12345678\n";

    private static function linkingCatalog(): Catalog
    {
        $types = array_map(fn (array $type) => [...$type, 'linking' => $type['code'] === 'faktura' ? ['objednavka', 'smlouva'] : []], Fixtures::catalog()->types);
        $types[] = ['id' => 3, 'code' => 'objednavka', 'name' => 'Objednávka', 'fields' => [], 'linking' => ['smlouva']];

        return Catalog::fromApi(['data' => $types], ['data' => Fixtures::catalog()->departments]);
    }

    /**
     * @param  list<mixed>  $references
     * @return array<string, mixed>
     */
    private static function answer(array $references): array
    {
        return [
            'document_type_code' => 'faktura', 'department' => 'Finanční', 'overall_confidence' => 'high', 'reason' => 'Faktura.', 'summary' => '',
            'fields' => [['key' => 'invoice_number', 'value' => 'FV-2026-1001', 'evidence' => 'Číslo faktury: FV-2026-1001', 'confidence' => 'high']],
            'references' => $references,
        ];
    }

    public function test_the_number_rules_are_those_of_the_core(): void
    {
        foreach (['FV-2026-0042' => 'FV-2026-42', 'FV/2026/42' => 'FV-2026-42', 'PO 4183' => 'PO-4183', 'sml-2026-0107' => 'SML-2026-107', 'Č-12345' => 'C-12345'] as $token => $canonical) {
            $this->assertSame($canonical, ReferenceRules::canonical($token), $token);
        }
        foreach (['FV-2026-0042', 'PO 4183', 'OBJ-15', '20261101'] as $number) {
            $this->assertTrue(ReferenceRules::acceptable($number), $number);
        }
        foreach (['2026', '555', '15.10.2026', '10/2026', '12500,00', '1.250,50', 'CZ12345678', 'IČO 12345678', 'AB12', str_repeat('A1', 31), 'EIN 123456789', 'ABN 51824753556'] as $number) {
            $this->assertFalse(ReferenceRules::acceptable($number), $number);
        }
        $this->assertNull(ReferenceRules::inText('12-3456789', '12-3456789', "Invoice Number      EIN: 12-3456789\n"), 'Never a number after an identifier label of another country either.');
        $this->assertNull(ReferenceRules::inText('12345678', '12345678', "Company Number: 12345678\n"));
        $this->assertSame('12345', ReferenceRules::inText('12345', '12345', "Bitte geben Sie Ihre Kundennummer ein: 12345\n"), 'The German word ein is no label.');
        $text = "Dodáno dle objednávky OBJ-2026-0107 ze dne 3. 10. 2026\nIČO: 12345678\nObjednávka PO\n4183\nDatum: 01.02.2026\n";
        $this->assertSame('OBJ-2026-0107', ReferenceRules::inText('OBJ-2026-107', "objednávky\n OBJ-2026-0107", $text), 'As the text writes it; whitespace of the quote matches any whitespace.');
        $this->assertNull(ReferenceRules::inText('OBJ-2026-01', 'objednávky OBJ-2026-01', $text), 'A quote that cuts a longer number finds no whole number.');
        $this->assertNull(ReferenceRules::inText('12345678', '12345678', $text), 'Never an identifier after its label on its line.');
        $this->assertNull(ReferenceRules::inText('PO 4183', 'PO 4183', $text), 'A line break ends the number, as Contexico reads it.');
        $this->assertNull(ReferenceRules::inText('1 2 2026', 'Datum: 01.02.2026', $text), 'The token of the text is a date, however the model wrote it.');
    }

    public function test_only_references_the_core_would_accept_are_sent_and_the_rest_is_only_counted(): void
    {
        $result = (new Validator(self::linkingCatalog()))->validate(self::answer([
            ['type_code' => 'objednavka', 'number' => 'OBJ-2026-0107', 'evidence' => "objednávky\n OBJ-2026-0107"],
            ['type_code' => 'smlouva', 'number' => 'SML/2026/12', 'evidence' => 'Rámcová smlouva SML/2026/12'],
            ['type_code' => 'objednavka', 'number' => 'OBJ-2026-107', 'evidence' => 'objednávky OBJ-2026-0107'],
            ['type_code' => 'faktura', 'number' => 'FV-2026-1001', 'evidence' => 'Číslo faktury: FV-2026-1001'],
            ['type_code' => 'smlouva', 'number' => 'FV-2026-1001', 'evidence' => 'Číslo faktury: FV-2026-1001'],
            ['type_code' => 'objednavka', 'number' => 'OBJ-2026-9999', 'evidence' => 'objednávky OBJ-2026-9999'],
            ['type_code' => 'objednavka', 'number' => 'OBJ-2026-9999', 'evidence' => 'objednávky OBJ-2026-0107'],
            ['type_code' => 'objednavka', 'number' => '12345678', 'evidence' => 'IČO: 12345678'],
            ['type_code' => 'objednavka', 'number' => '2026', 'evidence' => 'ze dne 3. 10. 2026'],
            ['type_code' => 'objednavka', 'number' => 'OBJ-2026-0107', 'evidence' => ''],
            'nonsense',
        ]), self::TEXT, false);

        $this->assertSame([
            ['type_code' => 'objednavka', 'number' => 'OBJ-2026-0107', 'evidence' => 'objednávky OBJ-2026-0107'],
            ['type_code' => 'smlouva', 'number' => 'SML/2026/12', 'evidence' => 'Rámcová smlouva SML/2026/12'],
            ['type_code' => 'smlouva', 'number' => 'FV-2026-1001', 'evidence' => 'Číslo faktury: FV-2026-1001'],
        ], $result->payload()['references'], 'A value of a field never blocks a reference: whether it is the own number decides Contexico by the settings of the type.');
        $this->assertSame(['duplicate', 'not_a_link_target', 'evidence_not_in_text', 'number_not_in_evidence', 'number_not_in_evidence', 'not_a_number', 'no_evidence', 'not_a_link_target'], $result->droppedReferences);
        $this->assertArrayNotHasKey('dropped', $result->payload(), 'Left-out references never go to the closed list of dropped codes.');

        $many = array_map(fn (int $i) => ['type_code' => 'objednavka', 'number' => "OBJ-2026-$i", 'evidence' => "OBJ-2026-$i"], range(1001, 1012));
        $text = self::TEXT.implode("\n", array_column($many, 'evidence'));
        $capped = (new Validator(self::linkingCatalog()))->validate(self::answer($many), $text, false);
        $this->assertCount(Validator::MAX_REFERENCES, $capped->references);
        $this->assertSame(['too_many', 'too_many'], $capped->droppedReferences);

        $plain = (new Validator(Fixtures::catalog()))->validate(self::answer([['type_code' => 'objednavka', 'number' => 'OBJ-2026-0107', 'evidence' => 'objednávky OBJ-2026-0107']]), self::TEXT, false);
        $this->assertArrayNotHasKey('references', $plain->payload(), 'Without link targets (an older core) nothing is sent.');
    }

    public function test_a_reference_quoted_across_the_gap_of_a_shortened_text_is_dropped(): void
    {
        $text = "Faktura – daňový doklad\nČíslo faktury: FV-2026-1001\nVýňatek: „PO-OBJ-2026-0107 […] dodáno“\nDodáno dle objednávky OBJ-2026-0107".PromptBuilder::GAP."ze dne 3. 10. 2026.\nRámcová smlouva SML/2026/12\n";
        $reference = fn (string $code, string $number, string $evidence, bool $truncated) => (new Validator(self::linkingCatalog()))->validate(self::answer([['type_code' => $code, 'number' => $number, 'evidence' => $evidence]]), $text, $truncated);

        foreach (['objednávky OBJ-2026-0107 […] ze dne 3. 10. 2026', 'objednávky OBJ-2026-0107 ze dne 3. 10. 2026'] as $evidence) {
            $across = $reference('objednavka', 'OBJ-2026-0107', $evidence, true);
            $this->assertSame([[], ['evidence_not_in_text']], [$across->references, $across->droppedReferences], $evidence);
        }
        $gapOnly = $reference('objednavka', 'OBJ-2026-0107', 'OBJ-2026-0107 […]', true);
        $this->assertSame([[], ['number_not_in_evidence']], [$gapOnly->references, $gapOnly->droppedReferences], 'The quote is in the text, but the number is whole in it only where the quote runs into the gap.');
        foreach ([['objednavka', 'OBJ-2026-0107', 'dle objednávky OBJ-2026-0107'], ['smlouva', 'SML/2026/12', 'Rámcová smlouva SML/2026/12']] as [$code, $number, $inside]) {
            $kept = $reference($code, $number, $inside, true);
            $this->assertSame([[['type_code' => $code, 'number' => $number, 'evidence' => $inside]], []], [$kept->references, $kept->droppedReferences], 'A quote inside the start or the end of the text stays: '.$inside);
        }

        foreach (['objednávky OBJ-2026-0107 […] ze dne 3. 10. 2026', 'OBJ-2026-0107 […]'] as $whole) {
            $this->assertSame([['type_code' => 'objednavka', 'number' => 'OBJ-2026-0107', 'evidence' => $whole]], $reference('objednavka', 'OBJ-2026-0107', $whole, false)->references, 'A text that was not shortened is compared as a whole: '.$whole);
        }
    }

    public function test_the_model_is_asked_for_references_only_when_the_catalogue_has_link_targets(): void
    {
        $this->assertNotContains('references', OutputSchema::schema()['required']);
        $this->assertArrayNotHasKey('references', OutputSchema::schema()['properties']);
        $schema = OutputSchema::schema(true);
        $this->assertContains('references', $schema['required']);
        $this->assertSame(['type_code', 'number', 'evidence'], $schema['properties']['references']['items']['required']);

        $builder = new PromptBuilder(12000);
        $plain = $builder->build(Fixtures::catalog(), self::TEXT, 'n0nce');
        $this->assertStringNotContainsString('references', $plain->system);
        $this->assertStringNotContainsString('link_targets', $plain->user);

        $linked = $builder->build(self::linkingCatalog(), self::TEXT, 'n0nce');
        $this->assertStringContainsString('never the number of this document itself', $linked->system);
        $catalogue = PromptBuilder::catalogue(self::linkingCatalog());
        $this->assertSame(['objednavka', 'smlouva'], $catalogue['document_types'][0]['link_targets']);
        $this->assertArrayNotHasKey('link_targets', $catalogue['document_types'][1]);
        $this->assertTrue(self::linkingCatalog()->hasLinking());
        $this->assertFalse(Fixtures::catalog()->hasLinking());
    }
}
