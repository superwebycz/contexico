<?php

namespace Tests\Unit;

use App\Enums\ExtractionError;
use App\Extraction\ExtractionException;
use App\Extraction\TextLayout;
use PHPUnit\Framework\TestCase;

/**
 * Layout of the package text (milestone 27, refinement 5) without any package: lines, rows, cells, nested contexts,
 * repeated cells and rows, the limit of cells and the byte limit of the text.
 */
class TextLayoutTest extends TestCase
{
    public function test_paragraphs_become_lines_and_a_tab_the_separator(): void
    {
        $layout = new TextLayout(1000, 100, 3);
        $layout->paragraph();
        $layout->text("First\tline");
        $layout->paragraph();
        $layout->text("Broken\r\nhere\rand\nthere ");
        $layout->tab();
        $layout->text('end');
        $layout->paragraph();
        $layout->line('Sheet name');
        $layout->text('open line');

        $this->assertSame("First   line\nBroken here and there    end\nSheet name\nopen line", $layout->result());
        $this->assertFalse($layout->full);
    }

    public function test_a_row_is_one_line_and_the_paragraphs_of_a_cell_join_with_one_space(): void
    {
        $layout = new TextLayout(1000, 100, 5);
        $layout->text('before');
        $layout->tableStart();
        $layout->rowStart();
        $layout->cellStart();
        $layout->text('Label:');
        $layout->paragraph();
        $layout->paragraph();
        $layout->text('value ');
        $layout->paragraph();
        $layout->cellEnd();
        $layout->cellStart();
        $layout->paragraph();
        $layout->cellEnd();
        $layout->cellStart();
        $layout->text('A:');
        $layout->tab();
        $layout->text('1');
        $layout->cellEnd();
        $layout->rowEnd();
        $layout->rowStart();
        $layout->cellStart();
        $layout->cellEnd();
        $layout->rowEnd();
        $layout->tableEnd();
        $layout->tableEnd();
        $layout->text('after');

        $this->assertSame("before\nLabel: value     A:     1\nafter", $layout->result());
    }

    public function test_a_nested_table_continues_its_cell_and_counts_its_cells(): void
    {
        $layout = new TextLayout(1000, 4, 3);
        $layout->tableStart();
        $layout->rowStart();
        $layout->cellStart();
        $layout->text('outer');
        $layout->tableStart();
        $layout->rowStart();
        $layout->cellStart();
        $layout->text('inner1');
        $layout->cellEnd();
        $layout->cellStart();
        $layout->text('inner2');
        $layout->cellEnd();
        $layout->rowEnd();
        $layout->tableEnd();
        $layout->cellEnd();
        $layout->cellStart();
        $layout->text('next');
        $layout->cellEnd();
        $layout->rowEnd();
        $layout->tableEnd();

        $this->assertSame('outer inner1 inner2   next', $layout->result());
        $this->expectExceptionObject(new ExtractionException(ExtractionError::TooLarge));
        $layout->count(1);
    }

    public function test_a_nested_context_writes_its_lines_and_the_outer_line_goes_on(): void
    {
        $layout = new TextLayout(1000, 100, 3);
        $layout->tableStart();
        $layout->rowStart();
        $layout->cellStart();
        $layout->text('cell');
        $layout->push();
        $layout->text('box one');
        $layout->paragraph();
        $layout->text('box two');
        $layout->pop();
        $layout->text(' continues');
        $layout->cellEnd();
        $layout->rowEnd();
        $layout->tableEnd();
        $layout->push();
        $layout->tableStart();
        $layout->rowStart();
        $layout->cellStart();
        $layout->text('unfinished');
        $layout->pop();
        $layout->pop();

        $this->assertSame("box one\nbox two\ncell continues\nunfinished", $layout->result());
    }

    public function test_repeated_cells_and_rows_with_text_are_written_and_counted_as_often(): void
    {
        $layout = new TextLayout(1000, 10, 3);
        $layout->tableStart();
        $layout->rowStart();
        $layout->cellStart();
        $layout->text('x');
        $layout->cellEnd(2);
        $layout->cellStart();
        $layout->cellEnd(1000);
        $layout->rowEnd(3);
        $layout->rowStart();
        $layout->cellStart();
        $layout->cellEnd(1000000);
        $layout->rowEnd(1000000);

        $this->assertSame("x   x\nx   x\nx   x", $layout->result(), 'Repeated empty cells and rows count once: 3 × (2 + 1) + 1 = 10 cells.');
        $this->expectExceptionObject(new ExtractionException(ExtractionError::TooLarge));
        $layout->count(1);
    }

    public function test_the_limit_of_cells_stops_huge_repetitions_at_once(): void
    {
        $layout = new TextLayout(1000, 1000000, 3);
        $layout->tableStart();
        $layout->rowStart();
        $layout->cellStart();
        $layout->text('x');
        $layout->cellEnd(PHP_INT_MAX);
        $started = microtime(true);

        try {
            $layout->rowEnd(PHP_INT_MAX);
            $this->fail('Expected too_large');
        } catch (ExtractionException $e) {
            $this->assertSame(ExtractionError::TooLarge, $e->error);
        }
        $this->assertLessThan(1, microtime(true) - $started);
    }

    public function test_a_cell_without_a_row_and_an_unfinished_row_are_written(): void
    {
        $layout = new TextLayout(1000, 100, 3);
        $layout->tableStart();
        $layout->cellStart();
        $layout->text('a');
        $layout->cellEnd();
        $layout->cellStart();
        $layout->text('b');

        $this->assertSame('a   b', $layout->result());
        $layout->cellEnd();
        $layout->rowEnd();
        $this->assertSame('a   b', $layout->result());
    }

    public function test_the_byte_limit_cuts_at_a_character_and_stops_adding(): void
    {
        $layout = new TextLayout(9, 100, 3);
        $layout->text('Žluťoučký');
        $layout->paragraph();
        $layout->text('more');
        $layout->paragraph();

        $this->assertSame('Žluťou', $layout->result());
        $this->assertTrue($layout->full);

        $cell = new TextLayout(8, 100, 3);
        $cell->text('ab');
        $cell->paragraph();
        $cell->tableStart();
        $cell->rowStart();
        $cell->cellStart();
        $cell->text('cdefghijk');
        $this->assertTrue($cell->full, 'A long cell fills the text before its row ends.');
        $cell->cellEnd();
        $cell->rowEnd();
        $cell->line('ignored');
        $this->assertSame("ab\ncdefg", $cell->result());

        $exact = new TextLayout(7, 100, 3);
        $exact->line('abc');
        $exact->line('def');
        $this->assertSame("abc\ndef", $exact->result());
        $this->assertFalse($exact->full, 'A text that fits exactly is whole.');
    }
}
