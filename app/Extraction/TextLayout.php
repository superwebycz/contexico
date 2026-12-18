<?php

namespace App\Extraction;

use App\Enums\ExtractionError;

/**
 * Layout of the text read from a package (milestone 27, refinement 5): every paragraph on its own line, a table row
 * (Word table, sheet row, slide table) on one line with the cells divided by the separator, empty cells left out,
 * the paragraphs and line breaks of one cell joined by a space. A tab becomes the separator too. Counts the cells
 * against their limit (a repeated empty cell or row once, a repeated cell with content as often as it is written)
 * and stops once the text exceeds its byte limit (full()). No Laravel: it runs in the package text subprocess.
 */
final class TextLayout
{
    private readonly string $separator;

    private string $text = '';

    /** Whether the text exceeded its byte limit; nothing is added any more (read only). */
    public bool $full = false;

    private int $cells = 0;

    private string $line = '';

    /** @var list<array{string, int}>|null text and repetition of the cells of the open top-level row */
    private ?array $row = null;

    private ?string $cell = null;

    private int $tables = 0;

    /** @var list<array{string, list<array{string, int}>|null, string|null, int}> outer contexts of push() */
    private array $outer = [];

    /** Layout with the byte limit of its text, the limit of cells and the length of the separator of cells. */
    public function __construct(private readonly int $maxBytes, private readonly int $maxCells, int $separatorLength)
    {
        $this->separator = str_repeat(' ', max(1, $separatorLength));
    }

    /** The text so far, at most the byte limit. */
    public function result(): string
    {
        $this->flush();

        return $this->text;
    }

    /** Adds text to the open cell or line; a tab becomes the separator and a line break a space. */
    public function text(string $text): void
    {
        $this->append(str_replace(["\r\n", "\r", "\n", "\t"], [' ', ' ', ' ', $this->separator], $text));
    }

    /** A tab: the separator of cells. */
    public function tab(): void
    {
        $this->append($this->separator);
    }

    /** End of a paragraph or a line break: a new line, inside a cell a space. */
    public function paragraph(): void
    {
        if ($this->cell !== null) {
            $this->space();
        } elseif ($this->line !== '') {
            $this->emit($this->line);
            $this->line = '';
        }
    }

    /** A line of its own (the name of a sheet). */
    public function line(string $text): void
    {
        $this->paragraph();
        $this->text($text);
        $this->paragraph();
    }

    /** Start of a table; a table inside a cell only adds its text to the cell. */
    public function tableStart(): void
    {
        if ($this->tables === 0) {
            $this->paragraph();
        }
        $this->tables++;
    }

    /** End of a table. */
    public function tableEnd(): void
    {
        $this->tables = max(0, $this->tables - 1);
    }

    /** Start of a row of the open table. */
    public function rowStart(): void
    {
        if ($this->tables <= 1) {
            $this->row = [];
            $this->cell = null;
        }
    }

    /** Start of a cell; a cell of a nested table continues the outer cell after a space. */
    public function cellStart(): void
    {
        if ($this->tables > 1 && $this->cell !== null) {
            $this->space();

            return;
        }
        $this->row ??= [];
        $this->cell = '';
    }

    /**
     * End of a cell written $repeat times (a repeated cell of OpenDocument).
     *
     * @throws ExtractionException too_large over the limit of cells
     */
    public function cellEnd(int $repeat = 1): void
    {
        if ($this->tables > 1) {
            $this->count(1);

            return;
        }
        if ($this->cell === null || $this->row === null) {
            return;
        }
        $this->row[] = [trim($this->cell), $this->bounded($repeat)];
        $this->cell = null;
    }

    /**
     * End of a row written $repeat times: one line per written row; a row without text is not written and counts once.
     *
     * @throws ExtractionException too_large over the limit of cells
     */
    public function rowEnd(int $repeat = 1): void
    {
        if ($this->tables > 1 || $this->row === null) {
            return;
        }
        $row = $this->row;
        $this->row = null;
        $this->cell = null;
        $cells = 0;
        $written = false;
        foreach ($row as [$text, $times]) {
            $cells += $text === '' ? 1 : $times;
            $written = $written || $text !== '';
        }
        $repeat = $written ? $this->bounded($repeat) : 1;
        $this->count($cells * $repeat);
        $line = '';
        foreach ($row as [$text, $times]) {
            for ($n = $text === '' ? 0 : $times; $n > 0 && strlen($line) <= $this->maxBytes; $n--) {
                $line .= ($line === '' ? '' : $this->separator).$text;
            }
        }
        for ($n = 0; $n < $repeat && $line !== '' && ! $this->full; $n++) {
            $this->emit($line);
        }
    }

    /** Starts a nested context (text box, note) whose paragraphs become lines of their own. */
    public function push(): void
    {
        $this->outer[] = [$this->line, $this->row, $this->cell, $this->tables];
        $this->line = '';
        $this->row = null;
        $this->cell = null;
        $this->tables = 0;
    }

    /** Ends the nested context and continues the outer one. */
    public function pop(): void
    {
        $this->flush();
        $outer = array_pop($this->outer);
        if ($outer !== null) {
            [$this->line, $this->row, $this->cell, $this->tables] = $outer;
        }
    }

    /**
     * Adds $cells to the cells of the package.
     *
     * @throws ExtractionException too_large over the limit
     */
    public function count(int $cells): void
    {
        $this->cells += $cells;
        if ($this->cells > $this->maxCells) {
            throw new ExtractionException(ExtractionError::TooLarge);
        }
    }

    /** A repetition between 1 and one more than the limit of cells, which is enough to exceed it. */
    private function bounded(int $repeat): int
    {
        return max(1, min($repeat, $this->maxCells + 1));
    }

    /** Writes what is left open: the line and the cells of an unfinished row. */
    private function flush(): void
    {
        if ($this->row !== null) {
            $texts = array_filter(array_column($this->row, 0), fn (string $text) => $text !== '');
            $this->emit(implode($this->separator, [...$texts, trim($this->cell ?? '')]));
            $this->row = null;
            $this->cell = null;
        }
        $this->emit($this->line);
        $this->line = '';
    }

    /** Adds text to the open cell or line; past the byte limit the open line or row is written cut and the layout is full. */
    private function append(string $text): void
    {
        if ($this->full) {
            return;
        }
        if ($this->cell !== null) {
            $this->cell .= $text;
        } else {
            $this->line .= $text;
        }
        if (strlen($this->text) + strlen($this->line) + strlen($this->cell ?? '') > $this->maxBytes) {
            $this->flush();
        }
    }

    /** Appends a line with text to the result; over the byte limit only its start fits and the layout is full. */
    private function emit(string $line): void
    {
        $line = trim($line);
        if ($line === '' || $this->full) {
            return;
        }
        $line = ($this->text === '' ? '' : "\n").$line;
        $room = $this->maxBytes - strlen($this->text);
        if (strlen($line) > $room) {
            $this->text = rtrim($this->text.mb_strcut($line, 0, max(0, $room), 'UTF-8'), "\n");
            $this->full = true;

            return;
        }
        $this->text .= $line;
    }

    /** One space between the paragraphs, lines and nested cells of a cell. */
    private function space(): void
    {
        if ($this->cell !== null && $this->cell !== '' && ! str_ends_with($this->cell, ' ')) {
            $this->cell .= ' ';
        }
    }
}
