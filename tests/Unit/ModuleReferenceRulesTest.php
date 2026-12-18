<?php

namespace Tests\Unit;

use AiSuggest\Suggestion\ReferenceRules;
use App\Documents\ReferenceNumbers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The AI module keeps its own copy of the number rules of the linking (modules/ai-suggest/src/Suggestion/
 * ReferenceRules.php, milestone 18 part G) so that it sends only references the core accepts. This test keeps the two
 * in step: a change of ReferenceNumbers needs the same change in the module. Only the two plain files are loaded, not
 * the module's own dependencies.
 */
class ModuleReferenceRulesTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2).'/modules/ai-suggest/src/Text/Folding.php';
        require_once dirname(__DIR__, 2).'/modules/ai-suggest/src/Suggestion/ReferenceRules.php';
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tokens(): iterable
    {
        foreach ([
            'FV-2026-0042', 'FV/2026/42', 'fv 2026 0042', 'FV2026-0042', 'FV20260042', 'PO 4183', 'PO-15', 'S-1/26', 'SOD/2026/932', 'sml-2026-0107', 'Č-12345', 'ČJ-2026-ÚŘ',
            'OBJ-2026-01101', 'INV-2026-1042', 'SML-2024-05-01', '20261101', '2026-1042', '2026', '555', '12345', '15.10.2026', '15. 10. 2026', '2026-10-13', '10/2026', '03/04/26',
            '12500,00', '1.250,50', '12 500', 'CZ12345678', 'CZ00 1234 5678 9012 3456 7890', 'IČO 12345678', 'DIČ 12345678', 'AB12', 'ab-12', str_repeat('A1', 31), str_repeat('A1', 30),
            'EIN 123456789', 'FEIN 123456789', 'ABN 51824753556', 'ein 12345', '12-3456789',
        ] as $token) {
            yield $token => [$token];
        }
    }

    #[DataProvider('tokens')]
    public function test_the_module_reads_a_number_exactly_as_the_core(string $token): void
    {
        $this->assertSame(ReferenceNumbers::canonical($token), ReferenceRules::canonical($token), 'canonical');
        $this->assertSame(ReferenceNumbers::acceptable($token), ReferenceRules::acceptable($token), 'acceptable');
    }

    /**
     * Milestone 22, part A1: the module drops a number right after the same identifier labels as the core (also of other
     * countries; EIN and ABN only in capitals).
     */
    public function test_the_module_drops_a_number_after_the_same_identifier_labels_as_the_core(): void
    {
        foreach (['IČO: ' => true, 'EIN: ' => true, 'FEIN ' => true, 'Employer ID Number: ' => true, 'ABN ' => true, 'Company Number: ' => true, 'Company Registration No: ' => true,
            'USt-IdNr.: ' => true, 'UID-Nr.: ' => true, 'Umsatzsteuer-ID: ' => true, 'VAT Number: ' => true, 'Federal Tax ID: ' => true,
            'Bitte geben Sie Ihre Kundennummer ein: ' => false, 'Ein: ' => false, 'Order: ' => false] as $before => $identifier) {
            $this->assertSame($identifier, ReferenceNumbers::afterIdentifierLabel($before), "core $before");
            $this->assertSame($identifier, ReferenceRules::inText('OBJ-2026-0107', 'OBJ-2026-0107', $before.'OBJ-2026-0107') === null, "module $before");
        }
    }

    public function test_the_length_limit_is_the_same(): void
    {
        $this->assertSame(ReferenceNumbers::MAX_LENGTH, ReferenceRules::MAX_LENGTH);
    }
}
