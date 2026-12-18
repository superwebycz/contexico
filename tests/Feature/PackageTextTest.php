<?php

namespace Tests\Feature;

use App\Enums\ExtractionError;
use App\Enums\ExtractionMethod;
use App\Extraction\ExtractionException;
use App\Extraction\ExtractionResult;
use App\Extraction\PackageText;
use App\Extraction\TextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsPackages;
use Tests\Concerns\PackageTextCases;
use Tests\TestCase;

/**
 * The package reader in the process of the test (milestone 27, refinements 1–5): what is read from the six formats
 * and what is not, the layout of tables and cells, dates and times, limits of cells and text. Laravel turns every PHP
 * warning into an exception here, as in the web process.
 */
#[Group('extraction-binaries')]
class PackageTextTest extends TestCase
{
    use BuildsPackages;

    private const W = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

    private const S = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

    private const P = 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

    private const ODF = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0" xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0" xmlns:svg="urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0" xmlns:calcext="urn:org:documentfoundation:names:experimental:calc:xmlns:calcext:1.0" xmlns:officeooo="http://openoffice.org/2009/office" xmlns:dc="http://purl.org/dc/elements/1.1/" office:version="1.3"';

    private const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->requirePackageReader();
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function fixtures(): array
    {
        $document = [
            'Objednávka a smlouva',
            'Česky: dodávka šafránovka pro sklad.',
            'English: delivery of marmalith to the warehouse.',
            'Revize: vložené slovo ivorystrand platí.',
            'Smazáno: konec věty.',
        ];
        $table = [
            'Komentovaný odstavec.',
            'IČO:⇥12345670',
            'IČO⇥12345670',
            'DIČ⇥CZ12345670',
            'Datum⇥17.10.2026',
            'Dodavatel: Kalcitovna s.r.o.⇥Celkem 1 250,50 Kč',
            'Order',
            'Textové pole boxelwind',
            'Za polem.',
            'Záhlaví heronvale',
            'Zápatí pelicanor, strana 1',
        ];
        $sheet = static fn (string $amount, string $double, string $number) => [
            'Přehled',
            'Dodavatel⇥IČO⇥DIČ⇥Datum⇥Čas⇥Trvání⇥Částka⇥Dvojnásobek⇥Datum a čas⇥Popis',
            "Kalcitovna s.r.o.⇥12345670⇥CZ12345670⇥2026-10-17⇥14:30⇥26:30⇥{$amount}⇥{$double}⇥2026-10-17 14:30⇥Česky jalovcovka English quillfeather",
            "IČO jako číslo⇥{$number}⇥42⇥Invoice line",
            'Sklad vlnovka',
            'Zásoba⇥jantarek',
            'Stock⇥125',
            'Skryto',
            'Skrytý list skrytovka',
        ];
        $slides = [
            'Prezentace slajdovka',
            'English: quorvantine delivery',
            'Dodavatel:⇥Kalcitovna s.r.o.',
            'Purchase order notarin',
            'Údaje dodavatele',
            'IČO⇥12345670',
            'Položka tabulon⇥17.10.2026',
            'Poznámky řečníka druhého snímku',
            'Skrytý snímek skrytoslajd',
        ];

        return [
            'docx: body, insertion, table, text box once, header, footer field result, footnote' => ['package-text.docx', [...$document, 'Poznámka pod čarou v textu.', ...$table, 'Pod čarou notabelka.']],
            'odt: the same, the note in its place' => ['package-text.odt', [...$document, 'Pod čarou notabelka.', 'Poznámka pod čarou v textu.', ...$table]],
            'xlsx: numbers as stored, dates, times, durations, all sheets' => ['package-sheet.xlsx', $sheet('1250.5', '2501', '1234567')],
            'ods: cells as shown, dates and times from their values' => ['package-sheet.ods', $sheet('1 250,50 Kč', '2 501,00 Kč', '01234567')],
            'pptx: slides in order with notes, hidden slide, table' => ['package-slides.pptx', $slides],
            'odp: the same' => ['package-slides.odp', $slides],
            'docx of Word for Mac' => ['package-mac-layout.docx', ['Rozložení Wordu pro Mac orchardine']],
            'ods with mimetype at position 18' => ['package-mimetype-late.ods', ['List1', 'Tabulka s mimetype vzadu ferulovka']],
            'sample docx' => ['sample.docx', ['Ukázková příloha.', 'Sample attachment.']],
            'sample xlsx' => ['sample.xlsx', ['List1', 'Položka⇥Cena', 'Sample item⇥100']],
        ];
    }

    /**
     * @param  list<string>  $lines
     */
    #[DataProvider('fixtures')]
    public function test_fixtures_of_libreoffice_are_read_by_the_rules_of_the_milestone(string $name, array $lines): void
    {
        $result = $this->read(self::fixture($name));

        $this->assertSame(implode("\n", $this->tabbed($lines)), str_replace("\u{00A0}", ' ', $result->text));
        $this->assertSame(ExtractionMethod::Office, $result->method);
        $this->assertNull($result->pages);
        $this->assertFalse($result->truncated);
    }

    public function test_what_must_not_be_read_from_the_fixtures_is_not_read(): void
    {
        $text = implode("\n", array_map(fn (string $name) => $this->read(self::fixture($name))->text, [
            'package-text.docx', 'package-text.odt', 'package-sheet.xlsx', 'package-sheet.ods', 'package-slides.pptx', 'package-slides.odp',
        ]));

        foreach (['delquorin', 'remarkova', 'PAGE', 'poznamkovec', 'prezkoment', 'PRAVDA', '#N/A', 'G2*2', 'NA()', '46312', '0.6041', '1899', 'Klikněte', 'Druhá úroveň', '???', 'Stránka'] as $absent) {
            $this->assertStringNotContainsString($absent, $text, "$absent must not be read");
        }
        $this->assertSame(1, substr_count($this->read(self::fixture('package-text.docx'))->text, 'boxelwind'), 'The text box of mc:Choice is not read again from mc:Fallback.');
    }

    public function test_an_empty_document_is_read_without_text(): void
    {
        $result = $this->read(self::fixture('package-empty.docx'));

        $this->assertSame('', $result->text);
        $this->assertFalse($result->truncated);
    }

    public function test_cells_are_divided_by_the_gap_the_normalizer_turns_into_a_tab_also_with_a_raised_line_gap(): void
    {
        foreach ([3, 5] as $gap) {
            $raw = $this->read(self::fixture('package-text.docx'), $this->reader(max(3, $gap)))->text;

            $this->assertStringContainsString('IČO:'.str_repeat(' ', $gap).'12345670', $raw);
            [$normalized] = (new TextNormalizer($gap))->normalize($raw, 1000000);
            $this->assertStringContainsString("IČO:\t12345670\nIČO\t12345670\nDIČ\tCZ12345670", (string) $normalized);
            $this->assertStringContainsString("Dodavatel: Kalcitovna s.r.o.\tCelkem 1 250,50 Kč", (string) $normalized, 'Two paragraphs of a cell stay on one line.');
        }

        [$collapsed] = (new TextNormalizer(5))->normalize($this->read(self::fixture('package-text.docx'), $this->reader(3))->text, 1000000);
        $this->assertStringContainsString('IČO: 12345670', (string) $collapsed, 'A gap shorter than CLASSIFY_LINE_GAP is no separator: hence max(3, line_gap).');
    }

    public function test_word_reads_insertions_and_field_results_but_no_deletions_moves_field_codes_or_comments(): void
    {
        $path = $this->word(
            '<w:p><w:r><w:t xml:space="preserve">Start </w:t></w:r><w:ins><w:r><w:t xml:space="preserve">inserted </w:t></w:r></w:ins>'
            .'<w:del><w:r><w:delText>deletedword </w:delText></w:r></w:del><w:moveFrom><w:r><w:t>movedaway</w:t></w:r></w:moveFrom>'
            .'<w:moveTo><w:r><w:t xml:space="preserve">moved </w:t></w:r></w:moveTo><w:commentRangeStart w:id="0"/><w:r><w:t>end</w:t></w:r>'
            .'<w:r><w:commentReference w:id="0"/></w:r></w:p>'
            .'<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText xml:space="preserve"> DATE \@ "d.M.yyyy" </w:instrText></w:r>'
            .'<w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:t>17.10.2026</w:t></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r>'
            .'<w:fldSimple w:instr=" NUMPAGES "><w:r><w:t xml:space="preserve"> / 3</w:t></w:r></w:fldSimple>'
            .'<m:oMath xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math"><m:r><m:t>equationword</m:t></m:r></m:oMath></w:p>',
            ['word/comments.xml' => self::XML.'<w:comments '.self::W.'><w:comment w:id="0"><w:p><w:r><w:t>commentword</w:t></w:r></w:p></w:comment></w:comments>'],
            ['rIdC' => ['comments', 'comments.xml']],
        );

        $this->assertSame("Start inserted moved end\n17.10.2026 / 3", $this->read($path)->text);
    }

    public function test_word_reads_only_the_first_choice_of_alternate_content(): void
    {
        $path = $this->word('<w:p><w:r><mc:AlternateContent><mc:Choice Requires="wps"><w:t>first</w:t></mc:Choice>'
            .'<mc:Choice Requires="w14"><w:t>second</w:t></mc:Choice><mc:Fallback><w:t>fallback</w:t></mc:Fallback></mc:AlternateContent>'
            .'<w:t xml:space="preserve"> after</w:t></w:r></w:p><w:p><w:r><mc:AlternateContent><mc:Fallback><w:t>only fallback</w:t></mc:Fallback></mc:AlternateContent></w:r></w:p>');

        $this->assertSame('first after', $this->read($path)->text);
    }

    public function test_word_tables_tabs_breaks_text_boxes_and_nested_tables(): void
    {
        $cell = fn (string $content) => '<w:tc><w:tcPr><w:tcW w:w="100"/></w:tcPr>'.$content.'</w:tc>';
        $paragraph = fn (string $runs) => '<w:p><w:pPr><w:tabs><w:tab w:val="left" w:pos="720"/></w:tabs></w:pPr>'.$runs.'</w:p>';
        $nested = '<w:tbl><w:tr>'.$cell($paragraph('<w:r><w:t>inner1</w:t></w:r>')).$cell($paragraph('<w:r><w:t>inner2</w:t></w:r>')).'</w:tr></w:tbl>';
        $path = $this->word($paragraph('<w:r><w:t>Label:</w:t><w:tab/><w:t>value</w:t><w:br/><w:t>next line</w:t><w:cr/><w:t>third</w:t><w:noBreakHyphen/><w:t>part</w:t></w:r>')
            .'<w:tbl><w:tblPr><w:tblW w:w="0"/></w:tblPr><w:tr><w:trPr/>'
            .$cell($paragraph('<w:r><w:t>first</w:t><w:br/><w:t>line</w:t></w:r>').$paragraph('<w:r><w:t>second paragraph</w:t></w:r>'))
            .$cell($paragraph(''))
            .$cell($paragraph('<w:r><w:t>A:</w:t><w:tab/><w:t>1</w:t></w:r>'))
            .$cell($paragraph('<w:r><w:t>outer</w:t></w:r>').$nested)
            .$cell($paragraph('<w:r><w:drawing><w:txbxContent><w:p><w:r><w:t>box in cell</w:t></w:r></w:p></w:txbxContent></w:drawing><w:t>beside</w:t></w:r>'))
            .'</w:tr><w:tr>'.$cell($paragraph('')).$cell($paragraph('')).'</w:tr></w:tbl>'
            .$paragraph('<w:r><w:t>after table</w:t></w:r>'));

        $this->assertSame($this->tabbed([
            'Label:⇥value',
            'next line',
            'third-part',
            'box in cell',
            'first line second paragraph⇥A:⇥1⇥outer inner1 inner2⇥beside',
            'after table',
        ]), explode("\n", $this->read($path)->text));
    }

    public function test_word_reads_every_header_footer_and_note_part_once_without_note_separators(): void
    {
        $part = fn (string $root, string $text) => self::XML."<w:$root ".self::W."><w:p><w:r><w:t>$text</w:t></w:r></w:p></w:$root>";
        $path = $this->word('<w:p><w:r><w:t>Body</w:t></w:r></w:p>', [
            'word/header1.xml' => $part('hdr', 'Header text'),
            'word/footer1.xml' => $part('ftr', 'Footer text'),
            'word/endnotes.xml' => self::XML.'<w:endnotes '.self::W.'><w:endnote w:type="separator" w:id="-1"><w:p><w:r><w:separator/><w:t>separatorword</w:t></w:r></w:p></w:endnote>'
                .'<w:endnote w:type="continuationSeparator" w:id="0"><w:p><w:r><w:t>continuationword</w:t></w:r></w:p></w:endnote>'
                .'<w:endnote w:id="1"><w:p><w:r><w:t>Endnote text</w:t></w:r></w:p></w:endnote></w:endnotes>',
            'word/styles.xml' => $part('styles', 'stylesword'),
        ], [
            'rIdF' => ['footer', 'footer1.xml'],
            'rIdH1' => ['header', 'header1.xml'],
            'rIdH2' => ['header', '/word/header1.xml'],
            'rIdE' => ['endnotes', 'endnotes.xml'],
            'rIdS' => ['styles', 'styles.xml'],
            'rIdX' => ['header', 'https://example.test/header.xml', 'External'],
            'rIdM' => ['footer', 'missing.xml'],
        ]);

        $this->assertSame("Body\nHeader text\nFooter text\nEndnote text", $this->read($path)->text);
    }

    public function test_strict_office_open_xml_is_read_like_transitional(): void
    {
        $strict = [
            'http://schemas.openxmlformats.org/wordprocessingml/2006/main' => 'http://purl.oclc.org/ooxml/wordprocessingml/main',
            'http://schemas.openxmlformats.org/spreadsheetml/2006/main' => 'http://purl.oclc.org/ooxml/spreadsheetml/main',
            'http://schemas.openxmlformats.org/presentationml/2006/main' => 'http://purl.oclc.org/ooxml/presentationml/main',
            'http://schemas.openxmlformats.org/drawingml/2006/main' => 'http://purl.oclc.org/ooxml/drawingml/main',
            'http://schemas.openxmlformats.org/officeDocument/2006/relationships' => 'http://purl.oclc.org/ooxml/officeDocument/relationships',
        ];

        foreach (['docx', 'xlsx', 'pptx'] as $extension) {
            $parts = array_map(fn (string $content) => strtr($content, $strict), $this->packageParts($extension, 'Strict text'));

            $this->assertStringContainsString('purl.oclc.org', implode('', $parts));
            $this->assertStringEndsWith('Strict text', $this->read($this->writePackage($parts, $extension))->text, $extension);
        }
    }

    public function test_spreadsheet_dates_times_and_durations_follow_the_number_format(): void
    {
        $formats = [
            164 => 'yyyy-mm-dd', 165 => 'dd.mm.yyyy hh:mm:ss', 166 => '[h]:mm', 167 => 'mm:ss', 168 => 'h:mm AM/PM',
            169 => '[$-405]d. mmmm yyyy', 170 => '#,##0.00\ [$Kč-405]', 171 => '0.00%', 172 => '"Datum: "d.m.yyyy', 173 => '[Red]0.00',
            174 => 'General', 175 => '[hh]:mm:ss', 176 => 'hh"h"mm', 177 => 'd/m/yyyy\ hh:mm', 178 => '#,##0;[Red]-#,##0', 179 => '@',
        ];
        $cases = [
            [14, '46312', '2026-10-17'], [22, '46312.6041666667', '2026-10-17 14:30'], [20, '0.604166666666667', '14:30'],
            [21, '0.604340277777778', '14:30:15'], [46, '1.10416666666667', '26:30:00'], [45, '0.00104166666666667', '00:01:30'],
            [47, '0.00104166666666667', '00:01:30'], [18, '0.75', '18:00'], [164, '46312', '2026-10-17'],
            [165, '46312.604340277777778', '2026-10-17 14:30:15'], [166, '1.10416666666667', '26:30'], [167, '0.0625', '01:30:00'],
            [168, '0.25', '06:00'], [169, '46312', '2026-10-17'], [170, '1250.5', '1250.5'], [171, '0.25', '0.25'],
            [172, '46312', '2026-10-17'], [173, '-3.5', '-3.5'], [174, '46312', '46312'], [175, '-0.5', '-12:00:00'],
            [176, '0.5', '12:00'], [177, '46312.5', '2026-10-17 12:00'], [178, '1234', '1234'], [179, '46312', '46312'],
            [14, '1', '1900-01-01'], [14, '59', '1900-02-28'], [14, '60', '1900-02-29'], [14, '61', '1900-03-01'],
            [14, '3000000', '3000000'], [14, '-1', '-1'], [20, '1.5', '12:00'], [20, '0.999999999', '00:00'], [0, '46312', '46312'],
            [14, '0', '0'], [14, '0.5', '0.5'], [22, '0.5', '12:00'], [22, '0', '00:00'], [165, '0.604340277777778', '14:30:15'],
            [177, '0.75', '18:00'], [22, '1', '1900-01-01 00:00'], [22, '0.999999999', '1900-01-01 00:00'],
        ];
        $styles = array_values(array_unique(array_column($cases, 0)));
        $cells = '';
        foreach ($cases as [$format, $value]) {
            $cells .= '<row><c s="'.array_search($format, $styles, true).'"><v>'.$value.'</v></c></row>';
        }
        $path = $this->sheetPackage('<sheetData>'.$cells.'</sheetData>', styles: $this->styles($formats, $styles));

        $this->assertSame(['List1', ...array_column($cases, 2)], explode("\n", $this->read($path)->text));
    }

    public function test_spreadsheet_1904_dates_and_cell_types(): void
    {
        $sheet = '<sheetData><row><c t="inlineStr"><is><r><t xml:space="preserve">Inline </t></r><r><t>rich</t></r><rPh><t>phoneticinline</t></rPh></is></c>'
            .'<c t="str"><f>A1&amp;"x"</f><v>Formula text</v></c><c t="b"><v>1</v></c><c t="e"><v>#DIV/0!</v></c>'
            .'<c t="s"><v>0</v></c><c t="s"><v>1</v></c><c t="s"><v>99</v></c><c><v>1250.5</v></c><c s="1"><v>44850</v></c>'
            .'<c t="d" s="1"><v>2026-10-17T14:30:00</v></c><c t="d" s="2"><v>2026-10-17T14:30:00</v></c><c t="d"><v>2026-10-17T00:00:00</v></c>'
            .'<c t="d"><v>2026-10-17T14:30:15</v></c><c t="d" s="3"><v>2026-10-17T14:30:00</v></c><c t="d"><v>not a date</v></c><c s="1"><v>text</v></c>'
            .'<x:c xmlns:x="urn:example:foreign"><x:v>foreignword</x:v></x:c><c s="1"><v>0</v></c><c s="2"><v>0.5</v></c></row></sheetData>';
        $strings = '<sst '.self::S.'><si><t>Shared</t><rPh><t>phoneticshared</t></rPh></si><si><r><t>Line_x000D_</t></r><r><t xml:space="preserve">'."\n".'two</t></r></si></sst>';
        $path = $this->sheetPackage($sheet, '<workbookPr date1904="1"/>', $this->styles([], [0, 14, 22, 21]), $strings);

        $this->assertSame($this->tabbed([
            'List1',
            'Inline rich⇥Formula text⇥Shared⇥Line two⇥1250.5⇥2026-10-17⇥2026-10-17⇥2026-10-17 14:30⇥2026-10-17⇥2026-10-17 14:30:15⇥14:30:00⇥not a date⇥text⇥1904-01-01⇥1904-01-01 12:00',
        ]), explode("\n", $this->read($path)->text), 'Day 0 of the dates of 1904 is a real date.');
    }

    public function test_spreadsheet_reads_every_worksheet_in_the_order_of_the_workbook_but_no_chart_sheet(): void
    {
        $parts = $this->packageParts('xlsx');
        $sheet = fn (string $text) => self::XML.'<worksheet '.self::S.'><sheetData><row><c t="inlineStr"><is><t>'.$text.'</t></is></c></row></sheetData></worksheet>';
        $parts['xl/workbook.xml'] = self::XML.'<workbook '.self::S.'><sheets><sheet name="Second" sheetId="2" r:id="rId2"/><sheet name="Chart" sheetId="3" r:id="rId3"/>'
            .'<sheet name="Hidden" sheetId="4" state="veryHidden" r:id="rId4"/><sheet name="First" sheetId="1" r:id="rId1"/><sheet name="Lost" sheetId="5" r:id="rId9"/></sheets></workbook>';
        $parts['xl/_rels/workbook.xml.rels'] = $this->rels([
            'rId1' => ['worksheet', 'worksheets/sheet1.xml'], 'rId2' => ['worksheet', 'worksheets/sheet2.xml'],
            'rId3' => ['chartsheet', 'chartsheets/sheet1.xml'], 'rId4' => ['worksheet', '/xl/worksheets/sheet3.xml'],
        ]);
        $parts['xl/worksheets/sheet1.xml'] = $sheet('one');
        $parts['xl/worksheets/sheet2.xml'] = $sheet('two');
        $parts['xl/worksheets/sheet3.xml'] = $sheet('three');
        $parts['xl/chartsheets/sheet1.xml'] = $sheet('chartword');

        $this->assertSame("Second\ntwo\nHidden\nthree\nFirst\none", $this->read($this->writePackage($parts, 'xlsx'))->text);
    }

    public function test_presentation_reads_slides_in_order_with_notes_but_not_masters_layouts_or_note_placeholders(): void
    {
        $shape = fn (string $placeholder, string $paragraphs) => '<p:sp><p:nvSpPr><p:cNvPr id="1" name=""/><p:cNvSpPr/><p:nvPr>'.$placeholder.'</p:nvPr></p:nvSpPr><p:txBody><a:bodyPr/>'.$paragraphs.'</p:txBody></p:sp>';
        $tree = fn (string $root, string $shapes) => self::XML."<p:$root ".self::P.'><p:cSld><p:spTree>'.$shapes.'</p:spTree></p:cSld></p:'.$root.'>';
        $parts = $this->packageParts('pptx');
        $parts['ppt/presentation.xml'] = self::XML.'<p:presentation '.self::P.'><p:sldIdLst><p:sldId id="257" r:id="rId2"/><p:sldId id="258" r:id="rId3"/><p:sldId id="259" r:id="rId9"/><p:sldId id="256" r:id="rId1"/></p:sldIdLst></p:presentation>';
        $parts['ppt/_rels/presentation.xml.rels'] = $this->rels(['rId1' => ['slide', 'slides/slide1.xml'], 'rId2' => ['slide', 'slides/slide2.xml'], 'rId3' => ['slideMaster', 'slideMasters/slideMaster1.xml']]);
        $parts['ppt/slides/slide1.xml'] = $tree('sld', $shape('', '<a:p><a:r><a:t>Slide one</a:t></a:r><a:br/><a:r><a:t>broken'."\t".'line</a:t></a:r></a:p>'));
        $parts['ppt/slides/slide2.xml'] = $tree('sld', $shape('<p:ph type="title"/>', '<a:p><a:r><a:t>Slide two</a:t></a:r></a:p>')
            .'<p:graphicFrame><a:graphic><a:graphicData><a:tbl><a:tr><a:tc><a:txBody><a:p><a:r><a:t>c1</a:t></a:r></a:p><a:p><a:r><a:t>c1b</a:t></a:r></a:p></a:txBody></a:tc>'
            .'<a:tc><a:txBody><a:p/></a:txBody></a:tc><a:tc><a:txBody><a:p><a:fld type="slidenum"><a:t>2</a:t></a:fld></a:p></a:txBody></a:tc></a:tr></a:tbl></a:graphicData></a:graphic></p:graphicFrame>');
        $parts['ppt/slides/_rels/slide2.xml.rels'] = $this->rels(['rId1' => ['slideLayout', '../slideLayouts/slideLayout1.xml'], 'rId2' => ['notesSlide', '../notesSlides/notesSlide2.xml']]);
        $parts['ppt/notesSlides/notesSlide2.xml'] = $tree('notes', $shape('<p:ph type="sldImg"/>', '<a:p><a:r><a:t>imageword</a:t></a:r></a:p>')
            .$shape('<p:ph type="body" idx="1"/>', '<a:p><a:r><a:t>Notes of slide two</a:t></a:r></a:p>')
            .$shape('<p:ph type="sldNum" idx="5"/>', '<a:p><a:fld type="slidenum"><a:t>92</a:t></a:fld></a:p>')
            .$shape('', '<a:p><a:r><a:t>Free notes</a:t></a:r></a:p>'));
        $parts['ppt/slideLayouts/slideLayout1.xml'] = $tree('sldLayout', $shape('<p:ph type="title"/>', '<a:p><a:r><a:t>layoutword</a:t></a:r></a:p>'));
        $parts['ppt/slideMasters/slideMaster1.xml'] = $tree('sldMaster', $shape('<p:ph type="title"/>', '<a:p><a:r><a:t>masterword</a:t></a:r></a:p>'));

        $this->assertSame($this->tabbed(['Slide two', 'c1 c1b⇥2', 'Notes of slide two', 'Free notes', 'Slide one', 'broken⇥line']), explode("\n", $this->read($this->writePackage($parts, 'pptx'))->text));
    }

    public function test_open_document_text_rules(): void
    {
        $content = '<text:tracked-changes><text:changed-region><text:deletion><text:p>deletedword</text:p></text:deletion></text:changed-region></text:tracked-changes>'
            .'<text:h>Heading</text:h><text:p>A<text:s/>b<text:s text:c="3"/>c<text:tab/>d<text:line-break/>e'."\n   ".'f<text:span> span</text:span></text:p>'
            .'<text:p>Note<text:note><text:note-citation>7</text:note-citation><text:note-body><text:p>note body</text:p></text:note-body></text:note> after'
            .'<office:annotation><dc:creator>x</dc:creator><text:p>annotationword</text:p></office:annotation></text:p>'
            .'<text:p><draw:frame><svg:title>titleword</svg:title><svg:desc>descword</svg:desc><draw:text-box><text:p>box</text:p></draw:text-box></draw:frame>beside</text:p>'
            .'<table:table table:name="NoName"><table:table-row><table:table-cell><text:p>x<text:line-break/>y</text:p></table:table-cell>'
            .'<table:table-cell office:value-type="date" office:date-value="2026-10-17"><text:p>17. 10.</text:p></table:table-cell></table:table-row></table:table>';
        $styles = self::XML.'<office:document-styles '.self::ODF.'><office:styles><number:date-style xmlns:number="urn:oasis:names:tc:opendocument:xmlns:datastyle:1.0"><number:text>numberword</number:text></number:date-style></office:styles>'
            .'<office:master-styles><style:master-page style:name="Standard"><style:header><text:p>Head</text:p></style:header><style:header-left style:display="false"><text:p>hiddenleft</text:p></style:header-left>'
            .'<style:footer-left><text:p>Left foot</text:p></style:footer-left></style:master-page></office:master-styles></office:document-styles>';

        $this->assertSame($this->tabbed([
            'Heading', 'A b   c⇥d', 'e f span', 'note body', 'Note after', 'box', 'beside', 'x y⇥2026-10-17', 'Head', 'Left foot',
        ]), explode("\n", $this->read($this->openDocumentPackage('odt', '<office:text>'.$content.'</office:text>', $styles))->text));
    }

    public function test_open_document_spreadsheet_repeats_cells_with_content_and_counts_empty_blocks_once(): void
    {
        $content = '<office:spreadsheet><table:content-validations><table:content-validation><table:help-message><text:p>helpword</text:p></table:help-message></table:content-validation></table:content-validations>'
            .'<table:tracked-changes><table:cell-content-change><table:previous><table:change-track-table-cell><text:p>previousword</text:p></table:change-track-table-cell></table:previous></table:cell-content-change></table:tracked-changes>'
            .'<table:table table:name="Data"><table:table-column table:number-columns-repeated="1024"/>'
            .'<table:table-row table:number-rows-repeated="2"><table:table-cell office:value-type="string" table:number-columns-repeated="2"><text:p>x</text:p></table:table-cell>'
            .'<table:table-cell table:number-columns-repeated="1022"/></table:table-row>'
            .'<table:table-row><table:table-cell office:value-type="time" office:time-value="PT14H30M15S"><text:p>2:30 PM</text:p></table:table-cell>'
            .'<table:table-cell office:value-type="time" office:time-value="-PT1H"/><table:table-cell office:value-type="time" office:time-value="P1DT2H30M"/>'
            .'<table:table-cell office:value-type="date" office:date-value="2026-10-17T00:00:00"/><table:table-cell office:value-type="date" office:date-value="2026-10-17T14:30:15"/>'
            .'<table:table-cell office:value-type="time" office:time-value="soon"><text:p>soon</text:p></table:table-cell>'
            .'<table:table-cell office:value-type="date" office:date-value="whenever"/>'
            .'<table:table-cell office:value-type="boolean" office:boolean-value="false"><text:p>NEPRAVDA</text:p></table:table-cell>'
            .'<table:covered-table-cell><text:p>covered</text:p></table:covered-table-cell></table:table-row>'
            .'<table:table-row table:number-rows-repeated="1048570"><table:table-cell table:number-columns-repeated="1024"/></table:table-row></table:table>'
            .'<table:named-expressions><table:named-range table:name="r"/></table:named-expressions></office:spreadsheet>';

        $this->assertSame($this->tabbed([
            'Data', 'x⇥x', 'x⇥x', '14:30:15⇥-01:00⇥26:30⇥2026-10-17⇥2026-10-17 14:30:15⇥soon⇥whenever⇥covered',
        ]), explode("\n", $this->read($this->openDocumentPackage('ods', $content))->text));
        $this->assertSame("List1\nPackage text", $this->read($this->repeatedBlockSpreadsheet())->text, 'The trailing block of 1 048 540 × 1 024 empty cells of LibreOffice passes.');
    }

    public function test_the_limit_of_cells_counts_every_cell_and_repeated_ones_with_content_as_written(): void
    {
        $row = fn (int $cells) => '<row>'.str_repeat('<c/>', $cells).'</row>';
        $sheet = $this->sheetPackage('<sheetData>'.$row(3).$row(3).'</sheetData>');
        $repeated = fn (int $columns, int $rows, string $text) => $this->openDocumentPackage('ods', '<office:spreadsheet><table:table table:name="T"><table:table-row table:number-rows-repeated="'.$rows.'">'
            .'<table:table-cell table:number-columns-repeated="'.$columns.'"><text:p>'.$text.'</text:p></table:table-cell></table:table-row></table:table></office:spreadsheet>');

        $this->assertSame('List1', $this->read($sheet, $this->reader(cells: 6))->text, 'Empty cells count too.');
        $this->expectError(ExtractionError::TooLarge, fn () => $this->read($sheet, $this->reader(cells: 5)));
        $this->assertSame(3, substr_count($this->read($repeated(2, 3, 'x'), $this->reader(cells: 6))->text, 'x   x'));
        $this->expectError(ExtractionError::TooLarge, fn () => $this->read($repeated(2, 3, 'x'), $this->reader(cells: 5)));
        $this->expectError(ExtractionError::TooLarge, fn () => $this->read($repeated(1024, 1048540, 'x')));
        $this->expectError(ExtractionError::TooLarge, fn () => $this->read($repeated(1, 99999999999999999, 'x')));
        $this->assertSame('T', $this->read($repeated(1024, 1048540, ''), $this->reader(cells: 1))->text, 'An empty repeated block counts once.');
        $table = $this->word('<w:tbl><w:tr><w:tc><w:p/></w:tc><w:tc><w:tbl><w:tr><w:tc><w:p/></w:tc></w:tr></w:tbl></w:tc></w:tr></w:tbl>');
        $this->assertSame('', $this->read($table, $this->reader(cells: 3))->text, 'Cells of Word tables, nested ones too, count.');
        $this->expectError(ExtractionError::TooLarge, fn () => $this->read($table, $this->reader(cells: 2)));
    }

    public function test_long_text_is_cut_at_its_limit_and_flagged_as_truncated(): void
    {
        $full = $this->read(self::fixture('package-text.docx'))->text;

        foreach ([20, 21, 22, 64, strlen($full) - 1] as $limit) {
            $result = $this->read(self::fixture('package-text.docx'), $this->reader(textBytes: $limit));

            $this->assertTrue($result->truncated, "limit $limit");
            $this->assertLessThanOrEqual($limit, strlen($result->text));
            $this->assertSame(mb_strcut($full, 0, min($limit, 20), 'UTF-8'), mb_strcut($result->text, 0, min($limit, 20), 'UTF-8'));
            $this->assertTrue(mb_check_encoding($result->text, 'UTF-8'));
        }
        $this->assertFalse($this->read(self::fixture('package-text.docx'), $this->reader(textBytes: strlen($full)))->truncated, 'A text that fits exactly is whole.');

        $cell = $this->sheetPackage('<sheetData><row><c t="inlineStr"><is><t>'.str_repeat('a', 300).'</t></is></c><c t="inlineStr"><is><t>b</t></is></c></row><row><c t="inlineStr"><is><t>later</t></is></c></row></sheetData>');
        $result = $this->read($cell, $this->reader(textBytes: 100));
        $this->assertTrue($result->truncated, 'A long cell stops the reading too.');
        $this->assertSame("List1\n".str_repeat('a', 94), $result->text);
    }

    public function test_no_further_sheet_or_slide_is_read_once_the_text_is_cut(): void
    {
        $workbook = $this->packageParts('xlsx', str_repeat('a', 300));
        $workbook['xl/workbook.xml'] = self::XML.'<workbook '.self::S.'><sheets><sheet name="List1" sheetId="1" r:id="rId1"/><sheet name="Missing" sheetId="2" r:id="rId2"/></sheets></workbook>';
        $workbook['xl/_rels/workbook.xml.rels'] = $this->rels(['rId1' => ['worksheet', 'worksheets/sheet1.xml'], 'rId2' => ['worksheet', 'worksheets/missing.xml']]);
        $presentation = $this->packageParts('pptx', str_repeat('b', 300));
        $presentation['ppt/presentation.xml'] = self::XML.'<p:presentation '.self::P.'><p:sldIdLst><p:sldId id="256" r:id="rId1"/><p:sldId id="257" r:id="rId2"/></p:sldIdLst></p:presentation>';
        $presentation['ppt/_rels/presentation.xml.rels'] = $this->rels(['rId1' => ['slide', 'slides/slide1.xml'], 'rId2' => ['slide', 'slides/missing.xml']]);

        foreach (['xlsx' => [$workbook, "List1\n".str_repeat('a', 94)], 'pptx' => [$presentation, str_repeat('b', 100)]] as $extension => [$parts, $text]) {
            $path = $this->writePackage($parts, $extension);
            $this->expectError(ExtractionError::CorruptFile, fn () => $this->read($path));

            $result = $this->read($path, $this->reader(textBytes: 100));

            $this->assertSame([$text, true], [$result->text, $result->truncated], "$extension: the missing part after the cut is never opened.");
        }
    }

    public function test_reader_is_reusable_and_reports_unknown_types(): void
    {
        $reader = $this->reader();

        $this->assertStringContainsString('šafránovka', $reader->read(self::fixture('package-text.docx'), $this->packageMimeType('docx'))->text);
        $this->assertStringContainsString('jantarek', $reader->read(self::fixture('package-sheet.ods'), $this->packageMimeType('ods'))->text);
        $this->expectError(ExtractionError::UnsupportedType, fn () => $reader->read(self::fixture('sample.pdf'), 'application/pdf'));
        $this->assertTrue(PackageText::available());
        $this->assertSame(array_values(PackageTextCases::OFFICE_MIME_TYPES), array_keys(PackageText::FORMATS));
    }

    private function reader(int $separator = 3, int $textBytes = 4194304, int $cells = 1000000): PackageText
    {
        return new PackageText(10000, 104857600, 10485760, 100, $cells, $textBytes, $separator);
    }

    private function read(string $path, ?PackageText $reader = null): ExtractionResult
    {
        return ($reader ?? $this->reader())->read($path, $this->packageMimeType(pathinfo($path, PATHINFO_EXTENSION)));
    }

    private function expectError(ExtractionError $error, callable $call): void
    {
        try {
            $call();
            $this->fail("Expected {$error->value}");
        } catch (ExtractionException $e) {
            $this->assertSame($error, $e->error);
        }
    }

    private static function fixture(string $name): string
    {
        return base_path('tests/Fixtures/files/'.$name);
    }

    /**
     * Lines with ⇥ standing for the separator of three spaces.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function tabbed(array $lines): array
    {
        return array_map(fn (string $line) => str_replace('⇥', '   ', $line), $lines);
    }

    /**
     * Relationships part.
     *
     * @param  array<string, array{0: string, 1: string, 2?: string}>  $relationships  id => [type, target, mode]
     */
    private function rels(array $relationships): string
    {
        $xml = '';
        foreach ($relationships as $id => $relationship) {
            $mode = isset($relationship[2]) ? ' TargetMode="'.$relationship[2].'"' : '';
            $xml .= '<Relationship Id="'.$id.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/'.$relationship[0].'" Target="'.$relationship[1].'"'.$mode.'/>';
        }

        return self::XML.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$xml.'</Relationships>';
    }

    /**
     * DOCX with $body in w:body, further entries and relationships of the main part.
     *
     * @param  array<string, string>  $entries
     * @param  array<string, array{0: string, 1: string, 2?: string}>  $relationships
     */
    private function word(string $body, array $entries = [], array $relationships = []): string
    {
        $parts = $this->packageParts('docx');
        $parts['word/document.xml'] = self::XML.'<w:document '.self::W.'><w:body>'.$body.'</w:body></w:document>';
        $parts['word/_rels/document.xml.rels'] = $this->rels($relationships);

        return $this->writePackage($entries + $parts, 'docx');
    }

    /** XLSX with one sheet List1 of $sheetData, workbook properties, styles and shared strings. */
    private function sheetPackage(string $sheetData, string $workbookProperties = '', ?string $styles = null, ?string $strings = null): string
    {
        $parts = $this->packageParts('xlsx');
        $parts['xl/workbook.xml'] = self::XML.'<workbook '.self::S.'>'.$workbookProperties.'<sheets><sheet name="List1" sheetId="1" r:id="rId1"/></sheets></workbook>';
        $parts['xl/worksheets/sheet1.xml'] = self::XML.'<worksheet '.self::S.'>'.$sheetData.'</worksheet>';
        $relationships = ['rId1' => ['worksheet', 'worksheets/sheet1.xml']];
        if ($styles !== null) {
            $parts['xl/styles.xml'] = $styles;
            $relationships['rId2'] = ['styles', 'styles.xml'];
        }
        if ($strings !== null) {
            $parts['xl/sharedStrings.xml'] = self::XML.$strings;
            $relationships['rId3'] = ['sharedStrings', 'sharedStrings.xml'];
        }
        $parts['xl/_rels/workbook.xml.rels'] = $this->rels($relationships);

        return $this->writePackage($parts, 'xlsx');
    }

    /**
     * Styles part with custom number formats and cell formats (cellXfs) of the given number format ids.
     *
     * @param  array<int, string>  $formats
     * @param  list<int>  $cellFormats
     */
    private function styles(array $formats, array $cellFormats): string
    {
        $numberFormats = '';
        foreach ($formats as $id => $code) {
            $numberFormats .= '<numFmt numFmtId="'.$id.'" formatCode="'.htmlspecialchars($code, ENT_XML1 | ENT_QUOTES).'"/>';
        }

        return self::XML.'<styleSheet '.self::S.'><numFmts>'.$numberFormats.'</numFmts><cellStyleXfs><xf numFmtId="14"/></cellStyleXfs><cellXfs>'
            .implode('', array_map(fn (int $id) => '<xf numFmtId="'.$id.'"/>', $cellFormats)).'</cellXfs></styleSheet>';
    }

    /** ODF package with $body in office:body and optionally $styles as styles.xml. */
    private function openDocumentPackage(string $extension, string $body, ?string $styles = null): string
    {
        $parts = $this->packageParts($extension);
        $parts['content.xml'] = self::XML.'<office:document-content '.self::ODF.'><office:body>'.$body.'</office:body></office:document-content>';
        if ($styles !== null) {
            $parts['styles.xml'] = $styles;
        }

        return $this->writePackage($parts, $extension, ['mimetype', 'Thumbnails/thumbnail.png']);
    }
}
