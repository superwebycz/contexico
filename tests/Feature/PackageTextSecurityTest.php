<?php

namespace Tests\Feature;

use App\Enums\ExtractionError;
use App\Extraction\ExtractionException;
use App\Extraction\ExtractionResult;
use App\Extraction\PackageText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsPackages;
use Tests\TestCase;
use ZipArchive;

/**
 * Hostile packages against the reader (milestone 27, Kvalita / Bezpečnost): bombs, many entries (also only claimed
 * by the end record or hidden behind a fake one), lying sizes, DOCTYPE and entities, encryption, broken packages and
 * invalid XML without a PHP warning and with the libxml state kept.
 */
#[Group('extraction-binaries')]
class PackageTextSecurityTest extends TestCase
{
    use BuildsPackages;

    private const EXTENSIONS = ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'];

    private const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->requirePackageReader();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function extensions(): array
    {
        return array_combine(self::EXTENSIONS, array_map(fn (string $extension) => [$extension], self::EXTENSIONS));
    }

    public function test_a_bomb_is_too_large_once_more_than_ten_megabytes_are_read_at_a_ratio_over_100(): void
    {
        $this->expectError(ExtractionError::TooLarge, $this->deflateBombPackage());
        $this->expectError(ExtractionError::TooLarge, $this->deflateBombPackage(20971520, 'odt', true));
        $this->expectError(ExtractionError::TooLarge, $this->deflateBombPackage(20971520, 'xlsx', true));
    }

    public function test_a_highly_compressed_part_under_ten_megabytes_passes_like_a_real_document_of_201_to_1(): void
    {
        $path = $this->deflateBombPackage(5242880, 'docx', true);
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::RDONLY);
        $stat = $zip->statName('word/document.xml');
        $zip->close();

        $this->assertIsArray($stat);
        $this->assertGreaterThan(200, $stat['size'] / $stat['comp_size']);
        $this->assertSame('Package text', $this->read($path)->text);
    }

    public function test_the_total_unpacked_size_is_a_cap_over_all_parts_read(): void
    {
        $parts = $this->packageParts('docx');
        $paragraphs = str_repeat('<w:p/>', 50000);
        $document = fn (string $root) => self::XML.'<w:'.$root.' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'.$root.'</w:t></w:r></w:p>'.$paragraphs.'</w:body></w:'.$root.'>';
        $parts['word/document.xml'] = $document('document');
        $parts['word/header1.xml'] = $document('hdr');
        $parts['word/footer1.xml'] = $document('ftr');
        $parts['word/_rels/document.xml.rels'] = self::XML.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header" Target="header1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/></Relationships>';
        $path = $this->writePackage($parts, 'docx');
        $size = strlen($parts['word/document.xml']);

        $this->assertSame("document\nhdr\nftr", $this->read($path)->text);
        $this->assertSame("document\nhdr\nftr", $this->read($path, $this->reader(unpacked: 3 * $size + 4096))->text);
        $this->expectError(ExtractionError::TooLarge, $path, $this->reader(unpacked: 3 * $size - 1));
        $this->expectError(ExtractionError::TooLarge, $this->deflateBombPackage(1048576, 'docx', true), $this->reader(unpacked: 524288));
    }

    public function test_sizes_of_the_central_directory_are_not_trusted(): void
    {
        $this->expectError(ExtractionError::CorruptFile, $this->lyingSizePackage(), null, 'The part is longer than its record says.');
        $this->expectError(ExtractionError::CorruptFile, $this->lyingSizePackage(1048576, 2097152), null, 'The part is shorter than its record says.');
        $this->expectError(ExtractionError::TooLarge, $this->lyingSizePackage(20971520, 100, 'docx', true), null, 'The ratio counts the bytes really read, not the claimed size.');
    }

    public function test_more_than_ten_thousand_entries_are_too_large_before_the_package_is_opened(): void
    {
        $many = $this->manyEntriesPackage(10001);
        $claimed = $this->claimedEntriesPackage(10001);
        $fake = $this->fakeEndRecordPackage(10001, 1);

        $this->assertSame(10001, PackageText::entryCount($many));
        $this->assertSame(10001, PackageText::entryCount($claimed));
        $this->assertSame(10001, PackageText::entryCount($fake), 'A fake end record in the ZIP comment does not hide the real one.');
        $this->assertSame(1, $this->claimedEntryCount($fake), 'The last record of the file is the fake one.');
        foreach ([$many, $claimed, $fake] as $path) {
            $this->expectError(ExtractionError::TooLarge, $path);
        }
        $six = $this->packageFile('docx');
        $this->assertSame(6, PackageText::entryCount($six));
        $this->assertSame('Package text', $this->read($six, $this->reader(entries: 6))->text);
        $this->expectError(ExtractionError::TooLarge, $six, $this->reader(entries: 5));
    }

    public function test_zip64_end_records_are_followed_for_the_number_of_entries(): void
    {
        $this->assertSame(6, PackageText::entryCount($this->zip64Package(6)));
        $this->assertSame(250000, PackageText::entryCount($this->zip64Package(250000)));
        $this->assertSame(PHP_INT_MAX, PackageText::entryCount($this->zip64Package(-1)));
        $this->assertSame(0xFFFF, PackageText::entryCount($this->zip64Package(6, false)), 'Without the locator the record claims as many as it can.');
        $this->assertSame(0xFFFF, PackageText::entryCount($this->zip64Package(6, true, 1 << 40)), 'A locator pointing nowhere.');
        $this->expectError(ExtractionError::TooLarge, $this->zip64Package(250000));
    }

    public function test_a_part_listed_many_times_or_in_another_case_is_read_once(): void
    {
        $slide = fn (string $root, string $text) => self::XML.'<p:'.$root.' xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            .'<p:cSld><p:spTree><p:sp><p:txBody><a:p><a:r><a:t>'.$text.'</a:t></a:r></a:p></p:txBody></p:sp></p:spTree></p:cSld></p:'.$root.'>';

        $presentation = $this->packageParts('pptx');
        $presentation['ppt/presentation.xml'] = self::XML.'<p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><p:sldIdLst>'
            .str_repeat('<p:sldId id="256" r:id="rId1"/>', 100000).'<p:sldId id="257" r:id="rId2"/><p:sldId id="258" r:id="rId3"/><p:sldId id="259" r:id="rId4"/></p:sldIdLst></p:presentation>';
        $presentation['ppt/_rels/presentation.xml.rels'] = $this->relationshipsPart(['rId1' => ['slide', 'slides/slide1.xml'], 'rId2' => ['slide', 'SLIDES/Slide1.xml'], 'rId3' => ['slide', '/ppt/slides/./slide1.xml'], 'rId4' => ['slide', 'slides/slide2.xml']]);
        $presentation['ppt/slides/slide2.xml'] = $slide('sld', 'Second slide');
        $presentation['ppt/notesSlides/notesSlide1.xml'] = $slide('notes', 'Shared notes');
        $presentation['ppt/slides/_rels/slide1.xml.rels'] = $this->relationshipsPart(['rId1' => ['notesSlide', '../notesSlides/notesSlide1.xml']]);
        $presentation['ppt/slides/_rels/slide2.xml.rels'] = $this->relationshipsPart(['rId1' => ['notesSlide', '../NotesSlides/NOTESSLIDE1.xml']]);

        $workbook = $this->packageParts('xlsx');
        $workbook['xl/workbook.xml'] = self::XML.'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'
            .str_repeat('<sheet name="List1" sheetId="1" r:id="rId1"/>', 100000).'<sheet name="Again" sheetId="2" r:id="rId2"/></sheets></workbook>';
        $workbook['xl/_rels/workbook.xml.rels'] = $this->relationshipsPart(['rId1' => ['worksheet', 'worksheets/sheet1.xml'], 'rId2' => ['worksheet', 'Worksheets/SHEET1.xml']]);

        $document = $this->packageParts('docx');
        $document['word/header1.xml'] = self::XML.'<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p><w:r><w:t>Header</w:t></w:r></w:p></w:hdr>';
        $document['word/_rels/document.xml.rels'] = $this->relationshipsPart(['rId1' => ['header', 'header1.xml'], 'rId2' => ['header', 'HEADER1.xml'], 'rId3' => ['header', '%68eader1.xml']]);

        foreach ([
            'pptx' => [$presentation, "Package text\nShared notes\nSecond slide"],
            'xlsx' => [$workbook, "List1\nPackage text"],
            'docx' => [$document, "Package text\nHeader"],
        ] as $extension => [$parts, $text]) {
            $started = microtime(true);

            $this->assertSame($text, $this->read($this->writePackage($parts, $extension))->text, $extension);
            $this->assertLessThan(5, microtime(true) - $started, "$extension: each part once, not once per entry of the list.");
        }
    }

    #[DataProvider('extensions')]
    public function test_a_doctype_with_entities_is_corrupt_and_reads_no_file_and_no_network(string $extension): void
    {
        foreach ([$this->externalEntityPackage('file', $extension), $this->externalEntityPackage('http', $extension), $this->billionLaughsPackage($extension)] as $path) {
            $started = microtime(true);
            $this->expectError(ExtractionError::CorruptFile, $path);
            $this->assertLessThan(2, microtime(true) - $started);
        }
    }

    public function test_a_doctype_in_any_part_is_corrupt_except_a_plain_one_in_an_old_manifest(): void
    {
        $parts = $this->packageParts('docx');
        $parts['_rels/.rels'] = str_replace('<Relationships ', '<!DOCTYPE Relationships>'."\n".'<Relationships ', $parts['_rels/.rels']);
        $this->expectError(ExtractionError::CorruptFile, $this->writePackage($parts, 'docx'));

        $this->assertSame('Package text', $this->read($this->oldManifestPackage('odt'))->text);
        $old = $this->packageParts('odt');
        $old['META-INF/manifest.xml'] = str_replace('<manifest:manifest ', '<!DOCTYPE manifest:manifest PUBLIC "-//OpenOffice.org//DTD Manifest 1.0//EN" "Manifest.dtd" [<!ENTITY x "y">]>'."\n".'<manifest:manifest ', $old['META-INF/manifest.xml']);
        $this->expectError(ExtractionError::CorruptFile, $this->writePackage($old, 'odt'), null, 'An old manifest with an internal subset is corrupt.');
        $content = $this->packageParts('odt');
        $content['content.xml'] = str_replace('<office:document-content ', '<!DOCTYPE office:document-content PUBLIC "-//OpenOffice.org//DTD OfficeDocument 1.0//EN" "office.dtd">'."\n".'<office:document-content ', $content['content.xml']);
        $this->expectError(ExtractionError::CorruptFile, $this->writePackage($content, 'odt'), null, 'Only the manifest may keep a plain DOCTYPE.');
    }

    public function test_encrypted_open_documents_and_encrypted_entries_are_password_protected(): void
    {
        foreach (['odt', 'ods', 'odp'] as $extension) {
            $this->expectError(ExtractionError::PasswordProtected, $this->encryptedManifestPackage($extension));
        }
        $this->expectError(ExtractionError::PasswordProtected, base_path('tests/Fixtures/files/package-protected.odt'));
        $this->expectError(ExtractionError::PasswordProtected, base_path('tests/Fixtures/files/package-protected.ods'));
        $this->expectError(ExtractionError::PasswordProtected, $this->encryptedEntryPackage('odt'));
        $this->expectError(ExtractionError::PasswordProtected, $this->encryptedEntryPackage('docx'));
    }

    public function test_broken_packages_and_other_containers_are_corrupt(): void
    {
        $this->expectError(ExtractionError::CorruptFile, $this->corruptPackage('docx'));
        $this->expectError(ExtractionError::CorruptFile, $this->corruptPackage('ods'));
        $this->expectError(ExtractionError::CorruptFile, $this->oleContainer('docx'), null, 'A password-protected or old Office file is an OLE container.');
        $this->expectError(ExtractionError::CorruptFile, base_path('tests/Fixtures/files/package-protected.docx'));
        $this->expectError(ExtractionError::CorruptFile, base_path('tests/Fixtures/files/package-protected.xlsx'), null, null, 'xlsx');
        $this->expectError(ExtractionError::CorruptFile, base_path('tests/Fixtures/files/plain.zip'), null, 'A ZIP that is no package.', 'docx');
        $this->expectError(ExtractionError::CorruptFile, base_path('tests/Fixtures/files/sample.pdf'), null, null, 'docx');
        $empty = $this->packagePath('docx');
        touch($empty);
        $this->expectError(ExtractionError::CorruptFile, $empty);
        $this->expectError(ExtractionError::CorruptFile, $empty.'-missing.docx');
        $this->assertNull(PackageText::entryCount($empty));
    }

    public function test_a_broken_central_directory_or_an_unknown_compression_is_corrupt(): void
    {
        $directory = $this->packageFile('docx');
        $bytes = (string) file_get_contents($directory);
        file_put_contents($directory, str_replace("PK\x01\x02", "PK\x09\x09", $bytes));
        $this->assertSame(6, PackageText::entryCount($directory), 'The end record is intact.');
        $this->expectError(ExtractionError::CorruptFile, $directory, null, 'libzip cannot open the package.');

        foreach ([6 => 'implode: no stream at all', 12 => 'bzip2: the stream fails', 99 => 'AES marker without its data: the package does not open'] as $method => $case) {
            $this->expectError(ExtractionError::CorruptFile, $this->compressionMethod($this->packageFile('docx'), 'word/document.xml', $method), null, $case);
        }
    }

    public function test_a_broken_entry_is_corrupt_without_a_php_warning(): void
    {
        $path = $this->packageFile('docx', [], true, bin2hex($this->packageNoise(4000)));
        $bytes = (string) file_get_contents($path);
        $at = strpos($bytes, 'word/document.xml') + strlen('word/document.xml') + 40;
        file_put_contents($path, substr_replace($bytes, str_repeat("\xFF", 32), $at, 32));

        $this->expectError(ExtractionError::CorruptFile, $path);
    }

    #[DataProvider('extensions')]
    public function test_a_missing_main_part_or_a_wrong_root_is_corrupt(string $extension): void
    {
        $parts = $this->packageParts($extension);
        $main = match ($extension) {
            'docx' => 'word/document.xml',
            'xlsx' => 'xl/worksheets/sheet1.xml',
            'pptx' => 'ppt/slides/slide1.xml',
            default => 'content.xml',
        };
        unset($parts[$main]);

        $this->expectError(ExtractionError::CorruptFile, $this->writePackage($parts, $extension, ['mimetype']));
        $this->expectError(ExtractionError::CorruptFile, $this->wrongRootPackage($extension));
        if (! str_starts_with($extension, 'od')) {
            $this->expectError(ExtractionError::CorruptFile, $this->writePackage(array_diff_key($this->packageParts($extension), ['_rels/.rels' => true]), $extension), null, 'No package relationships.');
        }
    }

    public function test_a_part_name_that_is_empty_or_has_a_null_byte_is_no_part(): void
    {
        foreach (['word/document.xml%00', '/'] as $target) {
            $parts = $this->packageParts('docx');
            $parts['_rels/.rels'] = $this->relationshipsPart(['rId1' => ['officeDocument', $target]]);
            $this->expectError(ExtractionError::CorruptFile, $this->writePackage($parts, 'docx'), null, "Main part target $target");
        }

        $document = $this->packageParts('docx');
        $document['word/header1.xml'] = self::XML.'<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p><w:r><w:t>Header</w:t></w:r></w:p></w:hdr>';
        $document['word/_rels/document.xml.rels'] = $this->relationshipsPart(['rId1' => ['header', 'header1.xml%00'], 'rId2' => ['header', '/'], 'rId3' => ['header', 'header1.xml']]);

        $this->assertSame("Package text\nHeader", $this->read($this->writePackage($document, 'docx'))->text);
    }

    public function test_a_worksheet_with_a_wrong_root_is_corrupt(): void
    {
        $parts = $this->packageParts('xlsx');
        $parts['xl/worksheets/sheet1.xml'] = self::XML.'<root/>';

        $this->expectError(ExtractionError::CorruptFile, $this->writePackage($parts, 'xlsx'));
    }

    public function test_invalid_xml_is_corrupt_without_a_php_warning_and_the_libxml_state_is_kept(): void
    {
        $warnings = [];
        set_error_handler(function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            foreach ([false, true] as $internal) {
                libxml_use_internal_errors($internal);
                foreach (['<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p>', "\xFF\xFE\x00garbage", ''] as $xml) {
                    $parts = $this->packageParts('docx');
                    $parts['word/document.xml'] = $xml;
                    $this->expectError(ExtractionError::CorruptFile, $this->writePackage($parts, 'docx'));
                    $this->assertSame($internal, libxml_use_internal_errors($internal), 'The libxml setting of the caller is kept.');
                    $this->assertSame([], libxml_get_errors(), 'No libxml errors are left behind.');
                }
            }
        } finally {
            libxml_use_internal_errors(false);
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
    }

    public function test_the_reader_works_on_after_a_hostile_package(): void
    {
        $reader = $this->reader();

        $this->expectError(ExtractionError::TooLarge, $this->deflateBombPackage(20971520, 'docx', true), $reader);
        $this->expectError(ExtractionError::CorruptFile, $this->billionLaughsPackage(), $reader);
        $this->assertStringContainsString('šafránovka', $reader->read(base_path('tests/Fixtures/files/package-text.docx'), $this->packageMimeType('docx'))->text);
    }

    private function reader(int $entries = 10000, int $unpacked = 104857600): PackageText
    {
        return new PackageText($entries, $unpacked, 10485760, 100, 1000000, 4194304, 3);
    }

    private function read(string $path, ?PackageText $reader = null): ExtractionResult
    {
        return ($reader ?? $this->reader())->read($path, $this->packageMimeType(pathinfo($path, PATHINFO_EXTENSION)));
    }

    private function expectError(ExtractionError $error, string $path, ?PackageText $reader = null, ?string $message = null, ?string $extension = null): void
    {
        try {
            ($reader ?? $this->reader())->read($path, $this->packageMimeType($extension ?? pathinfo($path, PATHINFO_EXTENSION)));
            $this->fail($message ?? "Expected {$error->value} for ".basename($path));
        } catch (ExtractionException $e) {
            $this->assertSame($error, $e->error, $message ?? basename($path));
        }
    }

    /**
     * Relationships part of OOXML.
     *
     * @param  array<string, array{string, string}>  $targets  id => [last segment of the type, target]
     */
    private function relationshipsPart(array $targets): string
    {
        $xml = '';
        foreach ($targets as $id => [$type, $target]) {
            $xml .= '<Relationship Id="'.$id.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/'.$type.'" Target="'.$target.'"/>';
        }

        return self::XML.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$xml.'</Relationships>';
    }

    /** Writes compression method $method of entry $name into its local header and its central directory record. */
    private function compressionMethod(string $path, string $name, int $method): string
    {
        $bytes = (string) file_get_contents($path);
        $integer = fn (int $offset, string $format = 'v'): int => (int) ((unpack($format, $bytes, $offset) ?: [])[1] ?? 0);
        $end = (int) strrpos($bytes, "PK\x05\x06");
        for ($at = $integer($end + 16, 'V'); substr($bytes, $at, 4) === "PK\x01\x02"; $at += 46 + $integer($at + 28) + $integer($at + 30) + $integer($at + 32)) {
            if (substr($bytes, $at + 46, $integer($at + 28)) === $name) {
                $bytes = substr_replace(substr_replace($bytes, pack('v', $method), $at + 10, 2), pack('v', $method), $integer($at + 42, 'V') + 8, 2);
            }
        }
        file_put_contents($path, $bytes);

        return $path;
    }

    /**
     * DOCX whose end of central directory record claims 0xFFFF entries and is preceded by a ZIP64 record claiming
     * $entries and its locator (or no locator, or one with $offset).
     */
    private function zip64Package(int $entries, bool $locator = true, ?int $offset = null): string
    {
        $path = $this->packageFile('docx');
        $bytes = (string) file_get_contents($path);
        $end = (int) strrpos($bytes, "PK\x05\x06");
        $integer = fn (int $offset): int => (int) ((unpack('V', $bytes, $offset) ?: [])[1] ?? 0);
        $record = "PK\x06\x06".pack('P', 44).pack('vv', 45, 45).pack('VV', 0, 0).pack('PP', $entries, $entries)
            .pack('PP', $integer($end + 12), $integer($end + 16));
        $locate = $locator ? "PK\x06\x07".pack('V', 0).pack('P', $offset ?? $end).pack('V', 1) : '';
        file_put_contents($path, substr($bytes, 0, $end).$record.$locate.substr_replace(substr($bytes, $end), pack('vv', 0xFFFF, 0xFFFF), 8, 4));

        return $path;
    }
}
