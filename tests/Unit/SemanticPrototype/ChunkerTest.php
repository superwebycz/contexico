<?php

namespace Tests\Unit\SemanticPrototype;

use PHPUnit\Framework\TestCase;
use SemanticPrototype\Chunker;

class ChunkerTest extends TestCase
{
    /**
     * @param  list<array{start: int, end: int, words: int}>  $chunks
     * @return list<string>
     */
    private static function texts(string $text, array $chunks): array
    {
        return array_map(fn (array $chunk) => substr($text, $chunk['start'], $chunk['end'] - $chunk['start']), $chunks);
    }

    private static function paragraph(string $word, int $words): string
    {
        return trim(str_repeat("$word ", $words - 1)).' konec.';
    }

    public function test_paragraphs_are_joined_up_to_the_maximum_and_offsets_point_into_the_text(): void
    {
        $text = "  Úvodní odstavec o dodávce granulí.\n\nDruhý odstavec, krmivo pro služební psy.\n\n\nTřetí.\n";
        $chunks = (new Chunker(2, 50))->split($text);

        $this->assertSame(["Úvodní odstavec o dodávce granulí.\n\nDruhý odstavec, krmivo pro služební psy.\n\n\nTřetí."], self::texts($text, $chunks));
        $this->assertSame(12, $chunks[0]['words']);
        $this->assertSame([], (new Chunker)->split(" \n\n \t"));
    }

    public function test_a_new_article_starts_a_chunk_once_the_current_one_is_long_enough(): void
    {
        $text = "Článek 1\n".self::paragraph('předmět', 30)."\n\nČlánek 2\n".self::paragraph('cena', 30)."\nČl. III\n".self::paragraph('pokuta', 5)."\n";
        $chunks = self::texts($text, (new Chunker(20, 500))->split($text));

        $this->assertCount(3, $chunks);
        $this->assertStringStartsWith('Článek 1', $chunks[0]);
        $this->assertStringStartsWith('Článek 2', $chunks[1]);
        $this->assertStringStartsWith('Čl. III', $chunks[2]);
        $this->assertCount(1, (new Chunker(200, 500))->split($text), 'Short articles stay together until the minimum.');
    }

    public function test_a_long_paragraph_is_cut_after_sentences_or_after_the_maximum(): void
    {
        $sentence = 'Kupující odebere každý měsíc granule pro služební psy.';
        $text = trim(str_repeat("$sentence ", 30));
        $chunks = (new Chunker(20, 40))->split($text);

        foreach (self::texts($text, $chunks) as $chunk) {
            $this->assertStringEndsWith('psy.', $chunk);
        }
        $this->assertSame(240, array_sum(array_column($chunks, 'words')));
        $this->assertLessThanOrEqual(40, max([0, ...array_column($chunks, 'words')]));

        $words = trim(str_repeat('slovo ', 95));
        $this->assertSame([40, 40, 15], array_column((new Chunker(20, 40))->split($words), 'words'), 'Without sentence ends: at most maxWords.');
    }

    public function test_sizes_are_validated(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Chunker(50, 10);
    }
}
