<?php

namespace App\Extraction;

use App\Enums\ExtractionError;
use App\Enums\ExtractionMethod;
use ZipArchive;

/**
 * Reads the text of an Office Open XML (DOCX, XLSX, PPTX) or OpenDocument (ODT, ODS, ODP) package (milestone 27).
 * The ZIP is checked before it is opened (entries counted from the end of central directory records), its entries
 * are streamed through SafeXml and counted (total unpacked size, compression ratio over a threshold, size against
 * the central directory), cells are counted and the text stops at its byte limit. Nothing is unpacked to the disk.
 * What is read follows refinements 1–5: body, tables, text boxes, headers and footers, notes, all sheets and slides,
 * never deleted revisions, comments, field codes, formulas, masters or layouts. No Laravel: it runs in
 * bin/package-text.php under prlimit and nice, and in the process of a test.
 */
final class PackageText
{
    /** Formats read by MIME type. */
    public const FORMATS = [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/vnd.oasis.opendocument.text' => 'odt',
        'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
        'application/vnd.oasis.opendocument.presentation' => 'odp',
    ];

    /** Exit code of bin/package-text.php when the text was cut at its limit. */
    public const EXIT_TRUNCATED = 3;

    /** Exit codes of bin/package-text.php by extraction error. */
    public const EXIT_CODES = ['too_large' => 4, 'corrupt_file' => 5, 'password_protected' => 6, 'binary_missing' => 7];

    /** Exit code of bin/package-text.php after an unexpected failure. */
    public const EXIT_FAILED = 8;

    private const W = ['http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'http://purl.oclc.org/ooxml/wordprocessingml/main'];

    private const S = ['http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'http://purl.oclc.org/ooxml/spreadsheetml/main'];

    private const P = ['http://schemas.openxmlformats.org/presentationml/2006/main', 'http://purl.oclc.org/ooxml/presentationml/main'];

    private const A = ['http://schemas.openxmlformats.org/drawingml/2006/main', 'http://purl.oclc.org/ooxml/drawingml/main'];

    private const R = ['http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'http://purl.oclc.org/ooxml/officeDocument/relationships'];

    private const MC = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    private const RELATIONSHIPS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const OFFICE = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';

    private const TEXT = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';

    private const TABLE = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';

    private const DRAW = 'urn:oasis:names:tc:opendocument:xmlns:drawing:1.0';

    private const STYLE = 'urn:oasis:names:tc:opendocument:xmlns:style:1.0';

    private const SVG = 'urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0';

    private const MANIFEST = 'urn:oasis:names:tc:opendocument:xmlns:manifest:1.0';

    private const CALCEXT = 'urn:org:documentfoundation:names:experimental:calc:xmlns:calcext:1.0';

    private const OFFICEOOO = 'http://openoffice.org/2009/office';

    /** Word elements whose content is never text: deleted revisions, field codes and properties. */
    private const WORD_SKIPPED = ['del' => true, 'delText' => true, 'instrText' => true, 'delInstrText' => true, 'moveFrom' => true, 'pPr' => true, 'rPr' => true, 'sectPr' => true, 'tblPr' => true, 'tblPrEx' => true, 'trPr' => true, 'tcPr' => true, 'sdtPr' => true];

    /** Local names visited in WordprocessingML parts (besides WORD_SKIPPED and markup compatibility). */
    private const WORD_NAMES = ['t' => true, 'p' => true, 'br' => true, 'cr' => true, 'tab' => true, 'ptab' => true, 'noBreakHyphen' => true, 'tbl' => true, 'tr' => true, 'tc' => true, 'txbxContent' => true, 'footnote' => true, 'endnote' => true];

    /** Local names visited in slides and notes slides (besides markup compatibility). */
    private const SLIDE_NAMES = ['sp' => true, 'ph' => true, 'txBody' => true, 't' => true, 'p' => true, 'br' => true, 'tbl' => true, 'tr' => true, 'tc' => true];

    /** Local names visited in worksheets. */
    private const SHEET_NAMES = ['sheetData' => true, 'row' => true, 'c' => true, 'v' => true, 't' => true, 'rPh' => true];

    /** Local names visited in OpenDocument content and styles. */
    private const OPEN_DOCUMENT_NAMES = [
        'p' => true, 'h' => true, 's' => true, 'tab' => true, 'line-break' => true, 'note-body' => true, 'note-citation' => true, 'text-box' => true,
        'table' => true, 'table-row' => true, 'table-cell' => true, 'covered-table-cell' => true, 'annotation' => true, 'tracked-changes' => true,
        'content-validations' => true, 'named-expressions' => true, 'database-ranges' => true, 'data-pilot-tables' => true, 'title' => true, 'desc' => true,
        'header' => true, 'footer' => true, 'header-left' => true, 'footer-left' => true, 'header-first' => true, 'footer-first' => true,
    ];

    /** Elements of markup compatibility (mc:AlternateContent). */
    private const ALTERNATE_NAMES = ['AlternateContent' => true, 'Choice' => true, 'Fallback' => true];

    /** Placeholders of a notes slide that are not notes: slide image, number, date, header and footer. */
    private const NOTES_SKIPPED = ['sldImg', 'sldNum', 'dt', 'hdr', 'ftr'];

    /** Built-in number formats of SpreadsheetML that show a date or a time: id => [kind, shows seconds]. */
    private const BUILT_IN_FORMATS = [
        14 => ['date', false], 15 => ['date', false], 16 => ['date', false], 17 => ['date', false],
        18 => ['time', false], 19 => ['time', true], 20 => ['time', false], 21 => ['time', true],
        22 => ['datetime', false], 45 => ['time', true], 46 => ['duration', true], 47 => ['time', true],
    ];

    /** Unix time of day 0 of the dates of 1900 (1899-12-30) and of the dates of 1904 (1904-01-01) in SpreadsheetML. */
    private const EPOCH_1900 = -2209161600;

    private const EPOCH_1904 = -2082844800;

    private const MAX_SERIAL = 2958466;

    private const SIGNATURE = "PK\x05\x06";

    private ZipArchive $zip;

    private TextLayout $layout;

    private int $unpacked = 0;

    /** @var list<bool> whether the open mc:AlternateContent elements already had their mc:Choice */
    private array $alternates = [];

    /**
     * Limits of a package (refinement 16, passed in by the caller): entries, unpacked bytes in total, unpacked bytes
     * of an entry before its compression ratio counts, the ratio, cells, bytes of the text before it is cut, and the
     * length of the separator of cells (max(3, line_gap)).
     */
    public function __construct(
        private readonly int $maxEntries,
        private readonly int $maxUnpackedBytes,
        private readonly int $ratioThresholdBytes,
        private readonly int $maxRatio,
        private readonly int $maxCells,
        private readonly int $maxTextBytes,
        private readonly int $separatorLength,
    ) {}

    /** Whether the zip and xmlreader extensions are loaded. */
    public static function available(): bool
    {
        return class_exists(ZipArchive::class) && SafeXml::available();
    }

    /**
     * Number of entries of the ZIP at $path claimed by its end of central directory records, without opening it: the
     * largest of all records in the last 64 kB, so a fake record in the ZIP comment cannot hide the real one. Null
     * without a record.
     */
    public static function entryCount(string $path): ?int
    {
        $size = is_file($path) ? filesize($path) : false;
        $handle = $size !== false && $size >= 22 ? @fopen($path, 'rb') : false;
        if ($handle === false) {
            return null;
        }

        try {
            $window = (int) min($size, 0xFFFF + 22 + 20);
            fseek($handle, $size - $window);
            $tail = (string) fread($handle, max(1, $window));
            $count = null;
            for ($at = strpos($tail, self::SIGNATURE); $at !== false && $at + 22 <= strlen($tail); $at = strpos($tail, self::SIGNATURE, $at + 1)) {
                $entries = max(self::integer($tail, $at + 8, 'v'), self::integer($tail, $at + 10, 'v'));
                if ($entries === 0xFFFF) {
                    $entries = self::zip64Entries($handle, $tail, $at);
                }
                $count = max($count ?? 0, $entries);
            }

            return $count;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Text of the package at $path of type $mimeType, laid out by refinement 5; truncated when it reached its limit.
     * Needs the zip and xmlreader extensions (available()).
     *
     * @throws ExtractionException
     */
    public function read(string $path, string $mimeType): ExtractionResult
    {
        $format = self::FORMATS[$mimeType] ?? throw new ExtractionException(ExtractionError::UnsupportedType);
        $this->limitEntries(self::entryCount($path) ?? throw new ExtractionException(ExtractionError::CorruptFile));
        $zip = new ZipArchive;
        $opened = $zip->open($path, ZipArchive::RDONLY);
        if ($opened !== true) {
            throw new ExtractionException($opened === ZipArchive::ER_MEMORY ? ExtractionError::TooLarge : ExtractionError::CorruptFile);
        }

        try {
            $this->limitEntries($zip->numFiles);
            $this->zip = $zip;
            $this->unpacked = 0;
            $this->layout = new TextLayout($this->maxTextBytes, $this->maxCells, $this->separatorLength);
            match ($format) {
                'docx' => $this->word(),
                'xlsx' => $this->workbook(),
                'pptx' => $this->presentation(),
                default => $this->openDocument($format),
            };

            return new ExtractionResult($this->layout->result(), ExtractionMethod::Office, null, $this->layout->full);
        } finally {
            $zip->close();
        }
    }

    /**
     * Number of entries against the limit: claimed by the end records before the package is opened, counted by
     * libzip after it.
     *
     * @throws ExtractionException too_large over the limit
     */
    private function limitEntries(int $entries): void
    {
        if ($entries > $this->maxEntries) {
            throw new ExtractionException(ExtractionError::TooLarge);
        }
    }

    /** DOCX: body, then every header, footer, footnote and endnote part once. */
    private function word(): void
    {
        $main = $this->mainPart();
        $names = self::WORD_NAMES + self::WORD_SKIPPED + self::ALTERNATE_NAMES;
        $this->required($main, $this->wordNodes(), $names, ['document', self::W]);
        $relationships = $this->relationships($main);
        $read = [];
        foreach (['header', 'footer', 'footnotes', 'endnotes'] as $kind) {
            foreach ($relationships as [$type, $target]) {
                if ($type === $kind && ! $this->layout->full && self::firstRead($target, $read)) {
                    $this->visit($target, $this->wordNodes(), $names);
                }
            }
        }
    }

    /**
     * Nodes of a WordprocessingML part: text of w:t, paragraphs, tabs, breaks, tables and text boxes; no deleted
     * revisions, field codes, properties or separators of notes.
     *
     * @return callable(SafeXml): int
     */
    private function wordNodes(): callable
    {
        $collecting = false;

        return function (SafeXml $xml) use (&$collecting): int {
            if ($xml->type === SafeXml::TEXT) {
                if ($collecting) {
                    $this->layout->text($xml->text());
                }

                return $this->layout->full ? SafeXml::STOP : SafeXml::NEXT;
            }
            if ($xml->space === self::MC) {
                return $this->alternate($xml);
            }
            if (! in_array($xml->space, self::W, true)) {
                return SafeXml::NEXT;
            }
            $start = $xml->type === SafeXml::ELEMENT;
            $name = $xml->name;
            if ($start && (isset(self::WORD_SKIPPED[$name]) || (($name === 'footnote' || $name === 'endnote') && ! in_array($xml->attribute('type', ...self::W) ?? 'normal', ['normal', ''], true)))) {
                return SafeXml::SKIP;
            }
            if ($name === 't') {
                $collecting = $start;
            } elseif ($name === 'p' && ! $start) {
                $this->layout->paragraph();
            } elseif (($name === 'br' || $name === 'cr') && $start) {
                $this->layout->paragraph();
            } elseif (($name === 'tab' || $name === 'ptab') && $start) {
                $this->layout->tab();
            } elseif ($name === 'noBreakHyphen' && $start) {
                $this->layout->text('-');
            } elseif ($name === 'txbxContent') {
                $this->context($start);
            } else {
                $this->table($name, $start, 'tbl', 'tr', 'tc');
            }

            return $this->layout->full ? SafeXml::STOP : SafeXml::NEXT;
        };
    }

    /** XLSX: every worksheet in the order of the workbook, hidden ones too, each after its name. */
    private function workbook(): void
    {
        $main = $this->mainPart();
        $relationships = $this->relationships($main);
        $date1904 = false;
        $sheets = [];
        $read = [];
        $this->required($main, function (SafeXml $xml) use (&$date1904, &$sheets, &$read, $relationships): int {
            if ($xml->type === SafeXml::ELEMENT && $xml->is('workbookPr', ...self::S)) {
                $date1904 = in_array(strtolower($xml->attribute('date1904') ?? ''), ['1', 'true'], true);
            } elseif ($xml->type === SafeXml::ELEMENT && $xml->is('sheet', ...self::S)) {
                [$type, $target] = $relationships[$xml->attribute('id', ...self::R) ?? ''] ?? ['', ''];
                if ($type === 'worksheet' && self::firstRead($target, $read)) {
                    $sheets[] = [$xml->attribute('name') ?? '', $target];
                }
            }

            return SafeXml::NEXT;
        }, ['workbookPr' => true, 'sheet' => true], ['workbook', self::S]);
        $strings = $this->sharedStrings($this->target($relationships, 'sharedStrings'));
        $styles = $this->cellFormats($this->target($relationships, 'styles'));
        foreach ($sheets as [$name, $target]) {
            if ($this->layout->full) {
                break;
            }
            $this->layout->line($name);
            $this->sheet($target, $strings, $styles, $date1904);
        }
    }

    /**
     * Shared strings of the workbook, without phonetic runs.
     *
     * @return list<string>
     */
    private function sharedStrings(?string $part): array
    {
        $strings = [];
        $current = '';
        $collecting = false;
        if ($part !== null) {
            $this->visit($part, function (SafeXml $xml) use (&$strings, &$current, &$collecting): int {
                $start = $xml->type === SafeXml::ELEMENT;
                if ($xml->type === SafeXml::TEXT) {
                    $current .= $collecting ? $xml->text() : '';
                } elseif ($start && $xml->is('rPh', ...self::S)) {
                    return SafeXml::SKIP;
                } elseif ($start && $xml->is('si', ...self::S)) {
                    $current = '';
                } elseif ($xml->is('si', ...self::S)) {
                    $strings[] = self::unescape($current);
                } elseif ($xml->is('t', ...self::S)) {
                    $collecting = $start;
                }

                return SafeXml::NEXT;
            }, ['si' => true, 't' => true, 'rPh' => true]);
        }

        return $strings;
    }

    /**
     * Date and time kinds of the cell formats (cellXfs) by style index; null for a number.
     *
     * @return list<array{string, bool}|null>
     */
    private function cellFormats(?string $part): array
    {
        $codes = [];
        $formats = [];
        $inCellFormats = false;
        if ($part !== null) {
            $this->visit($part, function (SafeXml $xml) use (&$codes, &$formats, &$inCellFormats): int {
                $start = $xml->type === SafeXml::ELEMENT;
                if ($xml->is('cellXfs', ...self::S)) {
                    $inCellFormats = $start;
                } elseif ($start && $xml->is('numFmt', ...self::S)) {
                    $codes[(int) $xml->attribute('numFmtId')] = $xml->attribute('formatCode') ?? '';
                } elseif ($start && $inCellFormats && $xml->is('xf', ...self::S)) {
                    $formats[] = (int) $xml->attribute('numFmtId');
                }

                return SafeXml::NEXT;
            }, ['cellXfs' => true, 'numFmt' => true, 'xf' => true]);
        }

        return array_map(fn (int $id) => isset($codes[$id]) ? self::formatKind($codes[$id]) : (self::BUILT_IN_FORMATS[$id] ?? null), $formats);
    }

    /**
     * One worksheet: every row on one line, cells by their type and format.
     *
     * @param  list<string>  $strings
     * @param  list<array{string, bool}|null>  $styles
     */
    private function sheet(string $part, array $strings, array $styles, bool $date1904): void
    {
        $cell = ['type' => 'n', 'style' => 0, 'value' => ''];
        $collecting = false;
        $this->required($part, function (SafeXml $xml) use (&$cell, &$collecting, $strings, $styles, $date1904): int {
            if ($xml->type === SafeXml::TEXT) {
                $cell['value'] .= $collecting ? $xml->text() : '';

                return SafeXml::NEXT;
            }
            if (! in_array($xml->space, self::S, true)) {
                return SafeXml::NEXT;
            }
            $start = $xml->type === SafeXml::ELEMENT;
            if ($start && $xml->name === 'rPh') {
                return SafeXml::SKIP;
            }
            if ($xml->name === 'v' || $xml->name === 't') {
                $collecting = $start;
            } elseif ($xml->name === 'c' && $start) {
                $cell = ['type' => $xml->attribute('t') ?? 'n', 'style' => (int) $xml->attribute('s'), 'value' => ''];
                $this->layout->cellStart();
            } elseif ($xml->name === 'c') {
                $this->layout->text(self::cellText($cell['type'], $cell['value'], $strings, $styles[$cell['style']] ?? null, $date1904));
                $this->layout->cellEnd();
            } else {
                $this->table($xml->name, $start, 'sheetData', 'row', '');
            }

            return $this->layout->full ? SafeXml::STOP : SafeXml::NEXT;
        }, self::SHEET_NAMES, ['worksheet', self::S]);
    }

    /** PPTX: every slide in the order of the presentation, hidden ones too, each followed by its notes. */
    private function presentation(): void
    {
        $main = $this->mainPart();
        $relationships = $this->relationships($main);
        $slides = [];
        $read = [];
        $this->required($main, function (SafeXml $xml) use (&$slides, &$read, $relationships): int {
            if ($xml->type === SafeXml::ELEMENT && $xml->is('sldId', ...self::P)) {
                [$type, $target] = $relationships[$xml->attribute('id', ...self::R) ?? ''] ?? ['', ''];
                if ($type === 'slide' && self::firstRead($target, $read)) {
                    $slides[] = $target;
                }
            }

            return SafeXml::NEXT;
        }, ['sldId' => true], ['presentation', self::P]);
        $names = self::SLIDE_NAMES + self::ALTERNATE_NAMES;
        foreach ($slides as $slide) {
            if ($this->layout->full) {
                break;
            }
            $this->required($slide, $this->slideNodes(false), $names);
            $notes = $this->target($this->relationships($slide), 'notesSlide');
            if ($notes !== null && ! $this->layout->full && self::firstRead($notes, $read)) {
                $this->visit($notes, $this->slideNodes(true), $names);
            }
        }
    }

    /**
     * Nodes of a slide or notes slide; on a notes slide only the notes, not the placeholders of the slide image,
     * number, date, header and footer.
     *
     * @return callable(SafeXml): int
     */
    private function slideNodes(bool $notes): callable
    {
        $placeholder = null;
        $collecting = false;

        return function (SafeXml $xml) use ($notes, &$placeholder, &$collecting): int {
            if ($xml->type === SafeXml::TEXT) {
                if ($collecting) {
                    $this->layout->text($xml->text());
                }

                return $this->layout->full ? SafeXml::STOP : SafeXml::NEXT;
            }
            if ($xml->space === self::MC) {
                return $this->alternate($xml);
            }
            $start = $xml->type === SafeXml::ELEMENT;
            if (in_array($xml->space, self::P, true) && $start) {
                if ($xml->name === 'sp') {
                    $placeholder = null;
                } elseif ($xml->name === 'ph') {
                    $placeholder = $xml->attribute('type') ?? 'obj';
                } elseif ($xml->name === 'txBody' && $notes && in_array($placeholder, self::NOTES_SKIPPED, true)) {
                    return SafeXml::SKIP;
                }
            } elseif (in_array($xml->space, self::A, true) && $xml->name === 't') {
                $collecting = $start;
            } elseif (in_array($xml->space, self::A, true) && (($xml->name === 'p' && ! $start) || ($xml->name === 'br' && $start))) {
                $this->layout->paragraph();
            } elseif (in_array($xml->space, self::A, true)) {
                $this->table($xml->name, $start, 'tbl', 'tr', 'tc');
            }

            return $this->layout->full ? SafeXml::STOP : SafeXml::NEXT;
        };
    }

    /** ODT, ODS, ODP: content.xml after the manifest check, then the headers and footers of a text document. */
    private function openDocument(string $format): void
    {
        $this->visit('META-INF/manifest.xml', function (SafeXml $xml): int {
            if ($xml->type === SafeXml::ELEMENT && $xml->is('encryption-data', self::MANIFEST)) {
                throw new ExtractionException(ExtractionError::PasswordProtected);
            }

            return SafeXml::NEXT;
        }, ['encryption-data' => true], null, true);
        $this->required('content.xml', $this->openDocumentNodes($format === 'ods', false), self::OPEN_DOCUMENT_NAMES, ['document-content', [self::OFFICE]]);
        if ($format === 'odt' && ! $this->layout->full) {
            $this->visit('styles.xml', $this->openDocumentNodes(false, true), self::OPEN_DOCUMENT_NAMES);
        }
    }

    /**
     * Nodes of content.xml (or of the header and footer of the master pages in styles.xml): paragraphs, tables with
     * repeated rows and cells, dates and times of cells, text boxes and notes in contexts of their own; no comments,
     * tracked changes, citations of notes or titles of drawings.
     *
     * @return callable(SafeXml): int
     */
    private function openDocumentNodes(bool $sheets, bool $masters): callable
    {
        $paragraphs = 0;
        $tables = 0;
        $header = ! $masters;
        $repeats = [];

        return function (SafeXml $xml) use ($sheets, $masters, &$paragraphs, &$tables, &$header, &$repeats): int {
            if ($xml->type === SafeXml::TEXT) {
                if ($paragraphs > 0 && $header) {
                    $text = $xml->text();
                    $this->layout->text(strpbrk($text, "\t\r\n") === false && ! str_contains($text, '  ') ? $text : (string) preg_replace('/[ \t\r\n]+/', ' ', $text));
                }

                return $this->layout->full ? SafeXml::STOP : SafeXml::NEXT;
            }
            $start = $xml->type === SafeXml::ELEMENT;
            $space = $xml->space;
            $code = SafeXml::NEXT;
            switch ($xml->name) {
                case 'p':
                case 'h':
                    if ($space === self::TEXT && $header) {
                        $paragraphs += $start ? 1 : -1;
                        if (! $start) {
                            $this->layout->paragraph();
                        }
                    }
                    break;
                case 'table-cell':
                case 'covered-table-cell':
                    if ($space === self::TABLE && $header) {
                        $start ? $code = $this->openDocumentCell($xml, $repeats) : $this->layout->cellEnd((int) array_pop($repeats));
                    }
                    break;
                case 'table-row':
                    if ($space === self::TABLE && $header && $start) {
                        $repeats[] = self::repeat($xml->attribute('number-rows-repeated', self::TABLE));
                        $this->layout->rowStart();
                    } elseif ($space === self::TABLE && $header) {
                        $this->layout->rowEnd((int) array_pop($repeats));
                    }
                    break;
                case 'table':
                    if ($space === self::TABLE && $header) {
                        if ($start && $sheets && $tables === 0) {
                            $this->layout->line($xml->attribute('name', self::TABLE) ?? '');
                        }
                        $tables += $start ? 1 : -1;
                        $this->table('table', $start, 'table', '', '');
                    }
                    break;
                case 's':
                    if ($space === self::TEXT && $header && $start) {
                        $this->layout->text(str_repeat(' ', max(1, min(100, (int) ($xml->attribute('c', self::TEXT) ?? 1)))));
                    }
                    break;
                case 'tab':
                    if ($space === self::TEXT && $header && $start) {
                        $this->layout->tab();
                    }
                    break;
                case 'line-break':
                    if ($space === self::TEXT && $header && $start) {
                        $this->layout->paragraph();
                    }
                    break;
                case 'note-body':
                case 'text-box':
                    if ((($space === self::TEXT && $xml->name === 'note-body') || ($space === self::DRAW && $xml->name === 'text-box')) && $header) {
                        $this->context($start);
                    }
                    break;
                case 'header':
                case 'footer':
                case 'header-left':
                case 'footer-left':
                case 'header-first':
                case 'footer-first':
                    if ($masters && $space === self::STYLE) {
                        $hidden = $start && $xml->attribute('display', self::STYLE) === 'false';
                        $header = $start && ! $hidden;
                        $code = $hidden ? SafeXml::SKIP : SafeXml::NEXT;
                    }
                    break;
                default:
                    $code = $start && self::skippedOpenDocument($space, $xml->name) ? SafeXml::SKIP : SafeXml::NEXT;
            }

            return $this->layout->full ? SafeXml::STOP : $code;
        };
    }

    /**
     * Start of a cell of an OpenDocument table: a date or a time from its value (content muted), no truthful or error
     * values, other cells as their text shows them.
     *
     * @param  list<int>  $repeats
     */
    private function openDocumentCell(SafeXml $xml, array &$repeats): int
    {
        $repeats[] = self::repeat($xml->attribute('number-columns-repeated', self::TABLE));
        $this->layout->cellStart();
        $type = $xml->attribute('value-type', self::OFFICE);
        $value = match ($type) {
            'date' => $xml->attribute('date-value', self::OFFICE),
            'time' => $xml->attribute('time-value', self::OFFICE),
            default => null,
        };
        if ($value !== null) {
            $this->layout->text($type === 'date' ? self::isoDate($value) : self::duration($value));
        }

        return $value !== null || $type === 'boolean' || ($type === 'string' && $xml->attribute('value-type', self::CALCEXT) === 'error') ? SafeXml::MUTE : SafeXml::NEXT;
    }

    /** Elements of OpenDocument whose content is never text of the document: comments, tracked changes and the like. */
    private static function skippedOpenDocument(string $space, string $name): bool
    {
        return match ($space) {
            self::OFFICE, self::OFFICEOOO => $name === 'annotation',
            self::TEXT => $name === 'tracked-changes' || $name === 'note-citation',
            self::TABLE => in_array($name, ['tracked-changes', 'content-validations', 'named-expressions', 'database-ranges', 'data-pilot-tables'], true),
            self::SVG => $name === 'title' || $name === 'desc',
            default => false,
        };
    }

    /** Table elements shared by the formats ($row and $cell may be '' when not used); any other name is ignored. */
    private function table(string $name, bool $start, string $table, string $row, string $cell): void
    {
        if ($name === $table) {
            $start ? $this->layout->tableStart() : $this->layout->tableEnd();
        } elseif ($name === $row) {
            $start ? $this->layout->rowStart() : $this->layout->rowEnd();
        } elseif ($name === $cell) {
            $start ? $this->layout->cellStart() : $this->layout->cellEnd();
        }
    }

    /** Start or end of a nested context: a text box or a note. */
    private function context(bool $start): void
    {
        $start ? $this->layout->push() : $this->layout->pop();
    }

    /** Main part of an OOXML package from its relationships. */
    private function mainPart(): string
    {
        return $this->target($this->relationships(''), 'officeDocument') ?? throw new ExtractionException(ExtractionError::CorruptFile);
    }

    /**
     * Target of the first relationship of $type.
     *
     * @param  array<string, array{string, string}>  $relationships
     */
    private function target(array $relationships, string $type): ?string
    {
        foreach ($relationships as [$kind, $target]) {
            if ($kind === $type) {
                return $target;
            }
        }

        return null;
    }

    /**
     * Whether part $name is met for the first time in $read, where it is then noted. Part names are compared ignoring
     * case, as OPC compares them, so a part listed many times (or in another case) is read once.
     *
     * @param  array<string, true>  $read
     */
    private static function firstRead(string $name, array &$read): bool
    {
        $key = strtolower($name);
        if (isset($read[$key])) {
            return false;
        }
        $read[$key] = true;

        return true;
    }

    /**
     * Internal relationships of $part ('' = the package) in their order.
     *
     * @return array<string, array{string, string}> id => [last segment of the type, part name]
     */
    private function relationships(string $part): array
    {
        $slash = strrpos($part, '/');
        $directory = $slash === false ? '' : substr($part, 0, $slash + 1);
        $list = [];
        $this->visit($directory.'_rels/'.substr($part, strlen($directory)).'.rels', function (SafeXml $xml) use ($directory, &$list): int {
            if ($xml->type === SafeXml::ELEMENT && $xml->is('Relationship', self::RELATIONSHIPS) && strtolower($xml->attribute('TargetMode') ?? '') !== 'external') {
                $list[(string) $xml->attribute('Id')] = [basename((string) $xml->attribute('Type')), self::resolve($directory, (string) $xml->attribute('Target'))];
            }

            return SafeXml::NEXT;
        }, ['Relationship' => true]);

        return $list;
    }

    /**
     * Reads the entry $name, which must exist.
     *
     * @param  callable(SafeXml): int  $handle
     * @param  array<string, true>  $names
     * @param  array{string, list<string>}|null  $root
     *
     * @throws ExtractionException corrupt_file without the entry
     */
    private function required(string $name, callable $handle, array $names, ?array $root = null): void
    {
        if (! $this->visit($name, $handle, $names, $root)) {
            throw new ExtractionException(ExtractionError::CorruptFile);
        }
    }

    /**
     * Reads the entry $name with $handle on its root, on the elements in $names and on text; with $root the root must
     * be that element. False without the entry.
     *
     * @param  callable(SafeXml): int  $handle
     * @param  array<string, true>  $names
     * @param  array{string, list<string>}|null  $root
     *
     * @throws ExtractionException
     */
    private function visit(string $name, callable $handle, array $names, ?array $root = null, bool $plainDoctype = false): bool
    {
        $stat = $this->stat($name);
        if ($stat === null) {
            return false;
        }
        if ($stat['encryption_method'] !== ZipArchive::EM_NONE) {
            throw new ExtractionException(ExtractionError::PasswordProtected);
        }
        $stream = $this->zip->getStreamIndex($stat['index']);
        if ($stream === false) {
            throw new ExtractionException(ExtractionError::CorruptFile);
        }
        $cap = min($this->maxUnpackedBytes - $this->unpacked, max($this->ratioThresholdBytes, $this->maxRatio * $stat['comp_size']));
        $this->alternates = [];
        $bytes = SafeXml::read($stream, max(0, $cap), $handle, $names, $root, $plainDoctype);
        if ($bytes !== null && $bytes !== $stat['size']) {
            throw new ExtractionException(ExtractionError::CorruptFile);
        }
        $this->unpacked += (int) $bytes;

        return true;
    }

    /**
     * mc:AlternateContent: only its first mc:Choice is read, further choices and mc:Fallback are skipped (Word writes
     * a text box into both).
     */
    private function alternate(SafeXml $xml): int
    {
        $start = $xml->type === SafeXml::ELEMENT;
        if ($xml->name === 'AlternateContent' && $start) {
            $this->alternates[] = false;
        } elseif ($xml->name === 'AlternateContent') {
            array_pop($this->alternates);
        } elseif ($start && ($xml->name === 'Fallback' || ($xml->name === 'Choice' && end($this->alternates) === true))) {
            return SafeXml::SKIP;
        } elseif ($start && $xml->name === 'Choice' && $this->alternates !== []) {
            array_pop($this->alternates);
            $this->alternates[] = true;
        }

        return SafeXml::NEXT;
    }

    /**
     * Central directory record of entry $name (also by name ignoring case, as OPC part names are).
     *
     * @return array{index: int, size: int, comp_size: int, encryption_method: int}|null
     */
    private function stat(string $name): ?array
    {
        if ($name === '' || str_contains($name, "\0")) {
            return null;
        }
        $stat = $this->zip->statName($name);
        if ($stat === false) {
            $stat = $this->zip->statName($name, ZipArchive::FL_NOCASE);
        }

        return $stat === false ? null : [
            'index' => (int) $stat['index'],
            'size' => (int) $stat['size'],
            'comp_size' => (int) $stat['comp_size'],
            'encryption_method' => (int) $stat['encryption_method'],
        ];
    }

    /**
     * Text of a SpreadsheetML cell: strings, numbers as stored, dates and times by their format, no truthful or error
     * values.
     *
     * @param  list<string>  $strings
     * @param  array{string, bool}|null  $kind
     */
    private static function cellText(string $type, string $value, array $strings, ?array $kind, bool $date1904): string
    {
        return match ($type) {
            's' => $strings[(int) $value] ?? '',
            'inlineStr', 'str' => self::unescape($value),
            'b', 'e' => '',
            'd' => self::isoDate($value, $kind),
            default => $kind !== null && is_numeric($value) ? (self::serial((float) $value, $kind, $date1904) ?? $value) : $value,
        };
    }

    /**
     * Kind of a custom number format: date, datetime, time or duration with whether it shows seconds; null for a
     * number. Judged on its first section outside quotes, escapes and brackets, except [h], [m] and [s] (duration);
     * m right after h or before s is a minute.
     *
     * @return array{string, bool}|null
     */
    private static function formatKind(string $code): ?array
    {
        $section = explode(';', (string) preg_replace('/"[^"]*"/', '', $code))[0];
        $section = (string) preg_replace('/\\\\.|[_*]./s', '', $section);
        $duration = preg_match('/\[(h+|m+|s+)\]/i', $section) === 1;
        $plain = (string) preg_replace(['/\[(h+|m+|s+)\]/i', '/\[[^\]]*\]/'], ['$1', ''], $section);
        $plain = str_replace(['am/pm', 'a/p'], '', strtolower($plain));
        preg_match_all('/d+|y+|m+|h+|s+/', $plain, $matches);
        $tokens = $matches[0];
        $seconds = preg_grep('/^s/', $tokens) !== [];
        if ($duration) {
            return ['duration', $seconds];
        }
        $date = false;
        $time = false;
        foreach ($tokens as $at => $token) {
            $minute = $token[0] === 'm' && (str_starts_with($tokens[$at - 1] ?? '', 'h') || str_starts_with($tokens[$at + 1] ?? '', 's'));
            $date = $date || in_array($token[0], ['d', 'y'], true) || ($token[0] === 'm' && ! $minute);
            $time = $time || in_array($token[0], ['h', 's'], true) || $minute;
        }

        return match (true) {
            $date && $time => ['datetime', $seconds],
            $date => ['date', false],
            $time => ['time', $seconds],
            default => null,
        };
    }

    /**
     * Serial number of a date, time or duration as text; null outside the range of dates.
     *
     * @param  array{string, bool}  $kind
     */
    private static function serial(float $serial, array $kind, bool $date1904): ?string
    {
        [$name, $seconds] = $kind;
        if ($name === 'duration') {
            $total = (int) round(abs($serial) * 86400);

            return ($serial < 0 ? '-' : '').self::clock($total, $seconds, true);
        }
        if ($serial < 0 || $serial >= self::MAX_SERIAL) {
            return null;
        }
        $total = (int) round($serial * 86400);
        $days = intdiv($total, 86400);
        $clock = self::clock($total % 86400, $seconds, false);
        if ($name === 'time') {
            return $clock;
        }
        if ($days === 0 && ! $date1904) {
            return $name === 'datetime' ? $clock : null;
        }
        $date = match (true) {
            $date1904 => gmdate('Y-m-d', self::EPOCH_1904 + $days * 86400),
            $days === 60 => '1900-02-29',
            $days < 60 => gmdate('Y-m-d', self::EPOCH_1900 + ($days + 1) * 86400),
            default => gmdate('Y-m-d', self::EPOCH_1900 + $days * 86400),
        };

        return $name === 'date' ? $date : $date.' '.$clock;
    }

    /** Hours and minutes (and seconds) of $total seconds; a time of day wraps at 24 hours, a duration does not. */
    private static function clock(int $total, bool $seconds, bool $duration): string
    {
        $hours = intdiv($total, 3600);

        return sprintf('%02d:%02d', $duration ? $hours : $hours % 24, intdiv($total % 3600, 60)).($seconds ? sprintf(':%02d', $total % 60) : '');
    }

    /**
     * ISO date (and time) of an OpenDocument date value or a SpreadsheetML date cell, shown by $kind when known.
     *
     * @param  array{string, bool}|null  $kind
     */
    private static function isoDate(string $value, ?array $kind = null): string
    {
        if (preg_match('/^(-?\d{4,}-\d{2}-\d{2})?(?:T?(\d{2}):(\d{2})(?::(\d{2}))?)?/', $value, $match) !== 1 || $match[0] === '') {
            return $value;
        }
        $date = $match[1] ?? '';
        $seconds = $match[4] ?? '00';
        $shows = $kind !== null ? $kind[1] : $seconds !== '00';
        $hours = ($match[2] ?? '') !== '' ? $match[2].':'.($match[3] ?? '00') : '';
        $clock = $hours !== '' ? $hours.($shows ? ':'.$seconds : '') : '';
        $kindName = $kind[0] ?? ($hours !== '' && $hours.':'.$seconds !== '00:00:00' ? 'datetime' : 'date');

        return match (true) {
            $date === '' || $kindName === 'time' || $kindName === 'duration' => $clock !== '' ? $clock : $value,
            $kindName === 'date' || $clock === '' => $date,
            default => $date.' '.$clock,
        };
    }

    /** Duration of an OpenDocument time value (ISO 8601, PT26H30M00S) as hours and minutes, seconds when not zero. */
    private static function duration(string $value): string
    {
        if (preg_match('/^(-)?P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?)?$/', $value, $match) !== 1) {
            return $value;
        }
        $total = (int) round((int) ($match[2] ?? 0) * 86400 + (int) ($match[3] ?? 0) * 3600 + (int) ($match[4] ?? 0) * 60 + (float) ($match[5] ?? 0));

        return ($match[1] ?? '').self::clock($total, $total % 60 !== 0, true);
    }

    /** Characters escaped by SpreadsheetML as _xHHHH_. */
    private static function unescape(string $text): string
    {
        return str_contains($text, '_x') ? (string) preg_replace_callback('/_x([0-9A-Fa-f]{4})_/', fn (array $hex) => mb_chr((int) hexdec($hex[1]), 'UTF-8') ?: '', $text) : $text;
    }

    /** Repetition of an OpenDocument row or cell, at least 1 (TextLayout bounds it by the limit of cells). */
    private static function repeat(?string $value): int
    {
        return max(1, (int) min((float) ($value ?? 1), 1e9));
    }

    /** Part name of $target relative to $directory (an absolute target starts at the root of the package). */
    private static function resolve(string $directory, string $target): string
    {
        $path = str_starts_with($target, '/') ? $target : $directory.$target;
        $segments = [];
        foreach (explode('/', rawurldecode($path)) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }

    /**
     * Entries claimed by the ZIP64 end of central directory record that the locator before the record at $at points
     * to; when it cannot be read, as many as the plain record can claim.
     *
     * @param  resource  $handle
     */
    private static function zip64Entries($handle, string $tail, int $at): int
    {
        if ($at < 20 || substr($tail, $at - 20, 4) !== "PK\x06\x07") {
            return 0xFFFF;
        }
        $offset = self::integer($tail, $at - 12, 'P');
        $record = $offset >= 0 && fseek($handle, $offset) === 0 ? (string) fread($handle, 56) : '';
        if (strlen($record) < 56 || ! str_starts_with($record, "PK\x06\x06")) {
            return 0xFFFF;
        }
        $entries = max(self::integer($record, 24, 'P'), self::integer($record, 32, 'P'));

        return $entries < 0 ? PHP_INT_MAX : $entries;
    }

    /** Little-endian unsigned integer at $offset ('v' 2 bytes, 'P' 8 bytes). */
    private static function integer(string $bytes, int $offset, string $format): int
    {
        $value = unpack($format, $bytes, $offset);

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }
}
