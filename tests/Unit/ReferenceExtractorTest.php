<?php

namespace Tests\Unit;

use App\Documents\ReferenceExtractor;
use App\Models\DocumentTypeLinking;
use App\Models\DocumentTypeLinkTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ComparesLongLists;
use Tests\TestCase;

/**
 * Milestone 27, refinement 22: the numbers after the labels of a text for Propojení — a label inside a longer label
 * gives nothing (the same result as before the speed fix) and two megabytes with a label on every line read in seconds.
 */
class ReferenceExtractorTest extends TestCase
{
    use ComparesLongLists;

    /**
     * Expected values come from the code before the speed fix.
     *
     * @return array<string, array{0: list<string>, 1: array<int, list<string>>, 2: string, 3: list<string>, 4: list<array{0: int, 1: string, 2: string}>}>
     */
    public static function labelledTexts(): array
    {
        return [
            'shorter own label inside a longer one' => [
                ['objednávky', 'Číslo objednávky'], [100 => ['Smlouva', 'Smlouva č.']],
                "Číslo objednávky OBJ-2026-0001\nobjednávky OBJ-2026-0002\nSmlouva č. SML-2026-7\nSmlouva SML-2026-8\n",
                ['OBJ-2026-2', 'OBJ-2026-1'], [[100, 'SML-2026-8', 'Smlouva'], [100, 'SML-2026-7', 'Smlouva č.']],
            ],
            'own label inside a cited one' => [
                ['Faktura'], [200 => ['Faktura č.']],
                "Faktura č. FV-2026-77\nFaktura FV-2026-78\n",
                ['FV-2026-78'], [[200, 'FV-2026-77', 'Faktura č.']],
            ],
            'cited label inside an own one' => [
                ['Číslo objednávky'], [300 => ['objednávky']],
                "Číslo objednávky:\tOBJ-2026-11\nobjednávky\tOBJ-2026-12\n",
                ['OBJ-2026-11'], [[300, 'OBJ-2026-12', 'objednávky']],
            ],
            'the same label as own and cited' => [
                ['Order'], [400 => ['Order']],
                "Order PO-4183\n",
                ['PO-4183'], [],
            ],
            'a longer cited label without a number gives nothing' => [
                ['Číslo'], [500 => ['Číslo smlouvy']],
                "Číslo smlouvy\nČíslo 2026/15\n",
                ['2026-15'], [],
            ],
        ];
    }

    /**
     * @param  list<string>  $own
     * @param  array<int, list<string>>  $targets
     * @param  list<string>  $ownNumbers
     * @param  list<array{0: int, 1: string, 2: string}>  $cited
     */
    #[DataProvider('labelledTexts')]
    public function test_a_label_inside_a_longer_label_gives_nothing_as_before(array $own, array $targets, string $text, array $ownNumbers, array $cited): void
    {
        $settings = $this->settings($own, $targets);
        $extractor = new ReferenceExtractor;

        $this->assertSame($ownNumbers, $extractor->ownInText($text, $settings));
        $this->assertSame($cited, array_map(fn (array $row) => [$row['type_id'], $row['number'], (string) $row['source_key']], $extractor->cited($text, $settings)));
    }

    public function test_two_megabytes_with_a_label_on_every_line_read_in_seconds(): void
    {
        $text = '';
        $expected = [];
        for ($i = 0; strlen($text) < 2 * 1024 * 1024; $i++) {
            $expected[] = 'OBJ-2026-'.(10000 + $i);
            $text .= "Číslo objednávky:\tOBJ-2026-".(10000 + $i)."\tPoložka $i\t".($i * 3).",50 Kč\n";
        }

        $start = microtime(true);
        $found = (new ReferenceExtractor)->ownInText($text, $this->settings(['Číslo objednávky'], []));
        $elapsed = microtime(true) - $start;

        $this->assertSameLongList($expected, $found);
        $this->assertLessThan(20.0, $elapsed, 'Each label is checked against the longer labels once, not against every other label.');
    }

    /**
     * Linking settings of a type in memory: its own labels and the labels of the types it cites.
     *
     * @param  list<string>  $own
     * @param  array<int, list<string>>  $targets  target type id => labels
     */
    private function settings(array $own, array $targets): DocumentTypeLinking
    {
        $settings = new DocumentTypeLinking;
        $settings->own_labels = $own;
        $list = [];
        foreach ($targets as $id => $labels) {
            $target = new DocumentTypeLinkTarget;
            $target->labels = $labels;
            $target->target_type_id = $id;
            $list[] = $target;
        }
        $settings->setRelation('targets', collect($list));

        return $settings;
    }
}
