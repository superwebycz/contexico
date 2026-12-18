<?php

namespace Tests\Feature;

use App\Documents\PackageType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsPackages;
use Tests\TestCase;
use ZipArchive;

/**
 * The second look of FileInspector into a package finfo did not recognise (milestone 27, N1, refinement 8, T9):
 * exactly the main part of the extension and that part, or exactly the mimetype of the extension and content.xml;
 * small entries only, the entry limit before opening, safe XML without touching the libxml state of the caller, and
 * the OLE signature (refinement 7).
 */
#[Group('extraction-binaries')]
class PackageTypeTest extends TestCase
{
    use BuildsPackages;

    private const EXTENSIONS = ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'];

    private const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n";

    private const MAIN = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml',
    ];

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

    private function recognised(string $path, string $extension, int $maxEntries = 10000): bool
    {
        return (new PackageType($maxEntries))->matches($path, $this->packageMimeType($extension));
    }

    /**
     * Package of $extension whose [Content_Types].xml has $search replaced by $replace.
     *
     * @param  string|list<string>  $search
     * @param  string|list<string>  $replace
     * @param  array<string, string>  $extra
     */
    private function withContentTypes(string $extension, string|array $search, string|array $replace, array $extra = []): string
    {
        $parts = $this->packageParts($extension) + $extra;
        $parts['[Content_Types].xml'] = str_replace($search, $replace, $parts['[Content_Types].xml']);

        return $this->writePackage($parts, $extension);
    }

    /** ODF package of $extension whose mimetype entry holds $mimetype (null: no mimetype entry), without content.xml when $content is false. */
    private function withMimetype(string $extension, ?string $mimetype, bool $content = true): string
    {
        $parts = $this->packageParts($extension);
        if ($mimetype === null) {
            unset($parts['mimetype']);
        } else {
            $parts['mimetype'] = $mimetype;
        }
        if (! $content) {
            unset($parts['content.xml']);
        }

        return $this->writePackage($parts, $extension, ['mimetype']);
    }

    #[DataProvider('extensions')]
    public function test_every_format_is_recognised_by_its_content_and_by_no_other_extension(string $extension): void
    {
        $path = $this->packageFile($extension);

        $this->assertTrue($this->recognised($path, $extension));
        foreach (array_diff(self::EXTENSIONS, [$extension]) as $other) {
            $this->assertFalse($this->recognised($path, $other), "A $extension package is not a $other.");
        }
        $this->assertFalse((new PackageType(10000))->matches($path, 'application/pdf'), 'Only the six package types are looked into.');
        $this->assertFalse((new PackageType(10000))->matches($path, 'application/zip'));
    }

    public function test_the_real_fixtures_and_the_layouts_finfo_does_not_recognise_are_recognised(): void
    {
        foreach (['package-text.docx' => 'docx', 'package-sheet.xlsx' => 'xlsx', 'package-slides.pptx' => 'pptx', 'package-text.odt' => 'odt', 'package-sheet.ods' => 'ods', 'package-slides.odp' => 'odp', 'package-mac-layout.docx' => 'docx', 'package-mimetype-late.ods' => 'ods', 'package-empty.docx' => 'docx', 'sample.docx' => 'docx', 'sample.xlsx' => 'xlsx'] as $fixture => $extension) {
            $this->assertTrue($this->recognised(base_path('tests/Fixtures/files/'.$fixture), $extension), $fixture);
        }
        $this->assertTrue($this->recognised($this->macLayoutPackage(), 'docx'));
        $this->assertTrue($this->recognised($this->odfPackage('odp', 18), 'odp'));
        $this->assertTrue($this->recognised($this->odfPackage('odt', 0, false), 'odt'), 'A deflated mimetype is read as well.');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function otherMainParts(): array
    {
        return [
            'docm (macros)' => ['docx', 'application/vnd.ms-word.document.macroEnabled.main+xml'],
            'dotx (template)' => ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.template.main+xml'],
            'dotm' => ['docx', 'application/vnd.ms-word.template.macroEnabledTemplate.main+xml'],
            'xlsm (macros)' => ['xlsx', 'application/vnd.ms-excel.sheet.macroEnabled.main+xml'],
            'xltx (template)' => ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.template.main+xml'],
            'ppsx (slide show)' => ['pptx', 'application/vnd.openxmlformats-officedocument.presentationml.slideshow.main+xml'],
            'potx (template)' => ['pptx', 'application/vnd.openxmlformats-officedocument.presentationml.template.main+xml'],
            'pptm (macros)' => ['pptx', 'application/vnd.ms-powerpoint.presentation.macroEnabled.main+xml'],
            'longer type' => ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml.x'],
            'shorter type' => ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        ];
    }

    #[DataProvider('otherMainParts')]
    public function test_macros_templates_and_slide_shows_are_not_the_type_of_the_extension(string $extension, string $type): void
    {
        $path = $this->withContentTypes($extension, self::MAIN[$extension], $type, ['vbaProject.bin' => 'macros']);

        $this->assertFalse($this->recognised($path, $extension));
        $this->assertTrue($this->recognised($this->packageFile($extension, [], true, 'Package text', ['vbaProject.bin' => 'macros']), $extension), 'The same package with the main part of the extension.');
    }

    public function test_the_main_part_must_be_in_the_package_by_its_part_name_ignoring_case(): void
    {
        $parts = $this->packageParts('docx');
        unset($parts['word/document.xml']);
        $this->assertFalse($this->recognised($this->writePackage($parts, 'docx'), 'docx'), 'The override names a part that is not there.');

        $this->assertFalse($this->recognised($this->withContentTypes('docx', 'PartName="/word/document.xml"', 'PartName=""'), 'docx'), 'An empty part name is no part.');
        $this->assertFalse($this->recognised($this->withContentTypes('docx', 'PartName="/word/document.xml"', 'PartName="/"'), 'docx'));
        $this->assertTrue($this->recognised($this->withContentTypes('docx', 'PartName="/word/document.xml"', 'PartName="/Word/Document.XML"'), 'docx'), 'OPC part names ignore case.');
        $this->assertTrue($this->recognised($this->withContentTypes('docx', 'wordprocessingml.document.main', 'WordprocessingML.Document.Main'), 'docx'), 'So do OPC content types.');
        $this->assertTrue($this->recognised($this->withContentTypes('docx', 'PartName="/word/document.xml"', 'PartName="/word/%64ocument.xml"'), 'docx'), 'Part names are URIs.');
        $this->assertTrue($this->recognised($this->withContentTypes('docx', '<Override PartName="/word/document.xml"', '<Override PartName="/word/missing.xml" ContentType="'.self::MAIN['docx'].'"/><Override PartName="/word/document.xml"'), 'docx'), 'One existing main part is enough.');

        $entries = $this->packageParts('docx');
        $types = $entries['[Content_Types].xml'];
        unset($entries['[Content_Types].xml']);
        $this->assertFalse($this->recognised($this->writePackage($entries, 'docx'), 'docx'), 'Without content types.');
        $this->assertTrue($this->recognised($this->writePackage(['[content_types].XML' => $types] + $entries, 'docx'), 'docx'), 'The content types ignore case like other part names.');
    }

    public function test_a_directory_entry_or_a_part_name_with_a_null_byte_is_no_main_part(): void
    {
        $parts = $this->packageParts('docx');
        unset($parts['word/document.xml']);
        foreach (['/word/', '/word%2F', '/WORD/'] as $name) {
            $types = str_replace('PartName="/word/document.xml"', 'PartName="'.$name.'"', $parts['[Content_Types].xml']);
            $directory = $this->writePackage(['word/' => '', '[Content_Types].xml' => $types] + $parts, 'docx');
            $zip = new ZipArchive;
            $zip->open($directory, ZipArchive::RDONLY);
            $this->assertNotFalse($zip->locateName(rawurldecode(ltrim($name, '/')), ZipArchive::FL_NOCASE), "The directory entry is in the package: $name");
            $zip->close();

            $this->assertFalse($this->recognised($directory, 'docx'), "A directory is no part: $name");
        }
        $this->assertFalse($this->recognised($this->withContentTypes('docx', 'PartName="/word/document.xml"', 'PartName="/word/"', ['word/' => '']), 'docx'), 'Only the directory has the override, word/document.xml has none.');

        foreach (['/word/document.xml%00junk', '/word/document.xml%00', '%00/word/document.xml'] as $name) {
            $this->assertFalse($this->recognised($this->withContentTypes('docx', 'PartName="/word/document.xml"', 'PartName="'.$name.'"'), 'docx'), "No error, no part: $name");
        }
        $this->assertTrue($this->recognised($this->withContentTypes('docx', '<Override PartName="/word/document.xml"', '<Override PartName="/word/%00" ContentType="'.self::MAIN['docx'].'"/><Override PartName="/word/document.xml"'), 'docx'), 'An override with a null byte before the main part is skipped.');
    }

    public function test_the_mimetype_entry_is_read_only_up_to_its_limit_whatever_it_unpacks_to(): void
    {
        $parts = $this->packageParts('ods');
        $parts['mimetype'] = $this->packageMimeType('ods').str_repeat(' ', 16 * 1048576);
        $path = $this->writePackage($parts, 'ods');
        unset($parts);
        $this->assertLessThan(1048576, filesize($path), 'Deflated, the 16 MB entry is small on disk.');

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->assertFalse($this->recognised($path, 'ods'));
        $this->assertLessThan(1048576, memory_get_peak_usage() - $before, 'At most 101 bytes of the mimetype are unpacked.');
    }

    public function test_the_content_types_are_read_only_as_small_safe_xml_with_the_override_in_its_namespace(): void
    {
        $padding = '<!--'.str_repeat(' ', 1048576).'-->';
        $this->assertFalse($this->recognised($this->withContentTypes('docx', '<Types ', $padding.'<Types '), 'docx'), 'Content types over 1 MB are not read.');
        $this->assertTrue($this->recognised($this->withContentTypes('docx', '<Types ', '<!--'.str_repeat(' ', 1040000).'--><Types '), 'docx'), 'Just under 1 MB.');

        $this->assertFalse($this->recognised($this->withContentTypes('docx', self::XML, self::XML.'<!DOCTYPE Types [<!ENTITY main "'.self::MAIN['docx'].'">]>'), 'docx'), 'A DOCTYPE is refused.');
        $this->assertFalse($this->recognised($this->withContentTypes('docx', 'ContentType="'.self::MAIN['docx'].'"', 'ContentType="&main;"'), 'docx'));
        $this->assertFalse($this->recognised($this->withContentTypes('docx', '</Types>', '<Types>'), 'docx'), 'Broken XML.');
        $this->assertFalse($this->recognised($this->withContentTypes('docx', ['<Types ', '</Types>'], ['<Kinds ', '</Kinds>']), 'docx'), 'Another root.');
        $this->assertFalse($this->recognised($this->withContentTypes('docx', 'xmlns="http://schemas.openxmlformats.org/package/2006/content-types"', 'xmlns="urn:other"'), 'docx'), 'The root in another namespace.');
        $this->assertFalse($this->recognised($this->withContentTypes('docx', '<Override PartName="/word/document.xml"', '<o:Override xmlns:o="urn:other" PartName="/word/document.xml"'), 'docx'), 'An override of another namespace.');
        $this->assertFalse($this->recognised($this->withContentTypes('docx', '<Override PartName="/word/document.xml" ContentType', '<Default Extension="docxml" ContentType'), 'docx'), 'Only an override names the main part.');
    }

    public function test_broken_xml_leaves_no_warning_and_the_libxml_state_of_the_caller(): void
    {
        $previous = libxml_use_internal_errors(false);

        try {
            $this->assertFalse($this->recognised($this->withContentTypes('docx', '</Types>', '<Types><'), 'docx'));
            $this->assertFalse(libxml_use_internal_errors(false), 'The libxml mode of the web process is restored.');
            $this->assertSame([], libxml_get_errors());
        } finally {
            libxml_use_internal_errors($previous);
        }
    }

    public function test_the_mimetype_must_be_exactly_the_type_of_the_extension_and_content_xml_must_be_there(): void
    {
        $ods = $this->packageMimeType('ods');

        $this->assertTrue($this->recognised($this->withMimetype('ods', $ods), 'ods'));
        $this->assertTrue($this->recognised($this->withMimetype('ods', "  $ods\r\n"), 'ods'), 'Surrounding whitespace is ignored.');
        $this->assertTrue($this->recognised($this->withMimetype('ods', str_pad($ods, 100)), 'ods'), '100 bytes are read.');
        $this->assertFalse($this->recognised($this->withMimetype('ods', str_pad($ods, 101)), 'ods'), 'Over 100 bytes is no mimetype.');
        $this->assertFalse($this->recognised($this->withMimetype('ods', $ods.'-template'), 'ods'), 'ots is a template.');
        $this->assertFalse($this->recognised($this->withMimetype('ods', 'x'.$ods), 'ods'));
        $this->assertFalse($this->recognised($this->withMimetype('ods', strtoupper($ods)), 'ods'));
        $this->assertFalse($this->recognised($this->withMimetype('ods', $this->packageMimeType('odt')), 'ods'));
        $this->assertFalse($this->recognised($this->withMimetype('ods', ''), 'ods'));
        $this->assertFalse($this->recognised($this->withMimetype('ods', null), 'ods'), 'Without a mimetype entry.');
        $this->assertFalse($this->recognised($this->withMimetype('ods', $ods, false), 'ods'), 'Without content.xml.');
        $this->assertTrue($this->recognised($this->encryptedEntryPackage('ods'), 'ods'), 'content.xml only has to be there; the reader reports its encryption.');

        $parts = $this->packageParts('odt');
        $this->assertFalse($this->recognised($this->writePackage($parts, 'odt', ['mimetype'], ['mimetype']), 'odt'), 'An encrypted mimetype is not read.');
        $parts['MimeType'] = $parts['mimetype'];
        unset($parts['mimetype']);
        $this->assertFalse($this->recognised($this->writePackage($parts, 'odt'), 'odt'), 'ODF names are exact.');
    }

    public function test_an_encrypted_content_types_entry_is_not_read(): void
    {
        $this->assertFalse($this->recognised($this->writePackage($this->packageParts('xlsx'), 'xlsx', [], ['[Content_Types].xml']), 'xlsx'));
    }

    public function test_the_entry_limit_holds_before_opening_and_after(): void
    {
        $path = $this->packageFile('docx');
        $count = count($this->packageParts('docx'));

        $this->assertTrue($this->recognised($path, 'docx', $count));
        $this->assertFalse($this->recognised($path, 'docx', $count - 1));
        $this->assertFalse($this->recognised($this->claimedEntriesPackage(10001), 'docx'), 'Claimed by the end record only: not opened.');
        $this->assertFalse($this->recognised($this->fakeEndRecordPackage(10001, 1), 'docx'), 'A fake record in the comment does not hide the real count.');
        $this->assertFalse($this->recognised($this->fakeEndRecordPackage(count($this->packageParts('docx')), 10001), 'docx'), 'The claim of any record counts before opening, though libzip would read only the real entries.');
    }

    public function test_files_that_are_no_package_are_not_recognised(): void
    {
        $this->assertFalse($this->recognised(base_path('tests/Fixtures/files/plain.zip'), 'docx'), 'A plain ZIP renamed to .docx.');
        $this->assertFalse($this->recognised(base_path('tests/Fixtures/files/plain.zip'), 'odt'));
        $this->assertFalse($this->recognised(base_path('tests/Fixtures/files/sample.pdf'), 'docx'), 'No end record.');
        $this->assertFalse($this->recognised($this->corruptPackage('odt'), 'odt'));
        $this->assertFalse($this->recognised($this->oleContainer('docx'), 'docx'));

        $broken = sys_get_temp_dir().'/contexico-package-'.bin2hex(random_bytes(6)).'.docx';
        $this->builtPackages[] = $broken;
        file_put_contents($broken, str_repeat('x', 100)."PK\x05\x06".pack('vvvvVVv', 0, 0, 1, 1, 46, 0, 0));
        $this->assertSame(1, $this->claimedEntryCount($broken));
        $this->assertFalse($this->recognised($broken, 'docx'), 'An end record over garbage does not open.');
        $this->assertFalse($this->recognised(sys_get_temp_dir().'/contexico-package-missing.docx', 'docx'));
    }

    public function test_the_ole_signature_is_read_from_the_start_of_the_file(): void
    {
        $this->assertTrue(PackageType::isOleContainer($this->oleContainer('docx')));
        $this->assertTrue(PackageType::isOleContainer($this->legacyContainer('xlsx', 'Workbook')));
        $this->assertTrue(PackageType::isOleContainer(base_path('tests/Fixtures/files/package-protected.docx')));
        $this->assertTrue(PackageType::isOleContainer(base_path('tests/Fixtures/files/package-protected.xlsx')));
        $this->assertFalse(PackageType::isOleContainer(base_path('tests/Fixtures/files/package-protected.odt')), 'An encrypted ODF stays a ZIP.');
        $this->assertFalse(PackageType::isOleContainer(base_path('tests/Fixtures/files/sample.docx')));

        $short = sys_get_temp_dir().'/contexico-package-'.bin2hex(random_bytes(6)).'.docx';
        $this->builtPackages[] = $short;
        file_put_contents($short, "\xD0\xCF\x11\xE0\xA1\xB1\x1A");
        $this->assertFalse(PackageType::isOleContainer($short), 'Seven bytes of the signature are not the signature.');
        $this->assertFalse(PackageType::isOleContainer(sys_get_temp_dir().'/contexico-package-missing.docx'));
    }
}
