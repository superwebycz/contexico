<?php

namespace Tests\Unit;

use finfo;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\BuildsPackages;
use ZipArchive;

/**
 * The package builders for the Office text tests produce what they claim: entry order, compression, finfo MIME,
 * entry counts, sizes, unsafe XML, encryption and broken packages.
 */
#[Group('extraction-binaries')]
class BuildsPackagesTest extends TestCase
{
    use BuildsPackages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requirePackageSupport();
    }

    public function test_default_packages_have_the_canonical_mime_type_and_the_order_of_word(): void
    {
        foreach (['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'] as $extension) {
            $path = $this->packageFile($extension);

            $this->assertStringEndsWith('.'.$extension, $path);
            $this->assertSame($this->packageMimeType($extension), $this->mime($path), $extension);
        }
        $this->assertSame(
            ['[Content_Types].xml', '_rels/.rels', 'word/_rels/document.xml.rels', 'word/document.xml', 'docProps/core.xml', 'docProps/app.xml'],
            $this->names($this->packageFile('docx')),
        );
    }

    public function test_entry_order_and_compression_follow_the_arguments(): void
    {
        $stored = $this->packageFile('docx', ['docProps/app.xml', 'word/document.xml'], false);

        $this->assertSame(
            ['docProps/app.xml', 'word/document.xml', '[Content_Types].xml', '_rels/.rels', 'word/_rels/document.xml.rels', 'docProps/core.xml'],
            $this->names($stored),
        );
        foreach ($this->names($stored) as $name) {
            $this->assertSame(ZipArchive::CM_STORE, $this->stat($stored, $name)['comp_method'], $name);
        }
        $this->assertSame(ZipArchive::CM_DEFLATE, $this->stat($this->packageFile('docx'), 'word/document.xml')['comp_method']);
    }

    public function test_word_for_mac_layout_is_not_recognised_by_finfo(): void
    {
        $path = $this->macLayoutPackage();

        $this->assertSame([
            '[Content_Types].xml', '_rels/.rels', 'customXml/_rels/item1.xml.rels', 'customXml/item1.xml', 'customXml/itemProps1.xml',
            'docProps/app.xml', 'docProps/core.xml', 'docProps/thumbnail.jpeg', 'word/_rels/document.xml.rels', 'word/document.xml',
        ], $this->names($path));
        $this->assertSame('application/octet-stream', $this->mime($path));
    }

    public function test_odf_mimetype_position_and_compression(): void
    {
        $first = $this->odfPackage('odt');
        $late = $this->odfPackage('ods', 18);
        $deflated = $this->odfPackage('odt', 0, false);

        $this->assertSame('mimetype', $this->names($first)[0]);
        $this->assertSame(ZipArchive::CM_STORE, $this->stat($first, 'mimetype')['comp_method']);
        $this->assertSame('application/vnd.oasis.opendocument.text', $this->mime($first));

        $this->assertSame('mimetype', $this->names($late)[18]);
        $this->assertContains('content.xml', $this->names($late));
        $this->assertSame('application/vnd.oasis.opendocument.spreadsheet', $this->entry($late, 'mimetype'));
        $this->assertSame('application/zip', $this->mime($late));

        $this->assertSame(ZipArchive::CM_DEFLATE, $this->stat($deflated, 'mimetype')['comp_method']);
        $this->assertSame('application/zip', $this->mime($deflated));
    }

    public function test_entry_counts_real_and_claimed(): void
    {
        $many = $this->manyEntriesPackage(10001);
        $claimed = $this->claimedEntriesPackage(10001);

        $this->assertCount(10001, $this->names($many));
        $this->assertSame(10001, $this->claimedEntryCount($claimed));
        $this->assertSame(6, substr_count($this->bytes($claimed), "PK\x01\x02"));
        $this->assertNotTrue((new ZipArchive)->open($claimed, ZipArchive::RDONLY));
    }

    public function test_lying_sizes_and_deflate_bomb(): void
    {
        $lying = $this->lyingSizePackage(1048576, 100);
        $bomb = $this->deflateBombPackage(20971520);

        $this->assertSame(100, $this->stat($lying, 'word/document.xml')['size']);
        $this->assertSame(100, $this->localHeaderSize($lying, 'word/document.xml'));
        $this->assertGreaterThanOrEqual(1048576, $this->streamedBytes($lying, 'word/document.xml'));

        $stat = $this->stat($bomb, 'word/document.xml');
        $this->assertGreaterThanOrEqual(20971520, $stat['size']);
        $this->assertGreaterThan(100, intdiv($stat['size'], $stat['comp_size']));
    }

    public function test_unsafe_xml(): void
    {
        $file = $this->entry($this->externalEntityPackage('file'), 'word/document.xml');
        $http = $this->entry($this->externalEntityPackage('http', 'odt'), 'content.xml');
        $laughs = $this->entry($this->billionLaughsPackage(), 'word/document.xml');
        $manifest = $this->entry($this->oldManifestPackage(), 'META-INF/manifest.xml');

        $target = preg_match('#<!DOCTYPE w:document \[<!ENTITY external SYSTEM "file://([^"]+)">\]>#', $file, $match) === 1 ? $match[1] : null;
        $this->assertNotNull($target);
        $this->assertSame(self::PACKAGE_ENTITY_MARKER, file_get_contents($target));
        $this->assertStringContainsString('<w:t>&external;</w:t>', $file);
        $this->assertStringContainsString('<!DOCTYPE office:document-content [<!ENTITY external SYSTEM "http://127.0.0.1:9/entity.xml">]>', $http);
        $this->assertStringContainsString('<!ENTITY lol9 "'.str_repeat('&lol8;', 10).'">', $laughs);
        $this->assertStringContainsString('<w:t>&lol9;</w:t>', $laughs);
        $this->assertStringContainsString('<!DOCTYPE manifest:manifest PUBLIC "-//OpenOffice.org//DTD Manifest 1.0//EN" "Manifest.dtd">', $manifest);
        $this->assertStringNotContainsString('[', $manifest);
    }

    public function test_encrypted_packages_and_the_ole_container(): void
    {
        $manifest = $this->encryptedManifestPackage();
        $entry = $this->encryptedEntryPackage();
        $ole = $this->bytes($this->oleContainer());

        $this->assertSame('mimetype', $this->names($manifest)[0]);
        $this->assertSame('application/vnd.oasis.opendocument.text', $this->mime($manifest));
        $this->assertMatchesRegularExpression('#full-path="content.xml"[^>]*><manifest:encryption-data #', $this->entry($manifest, 'META-INF/manifest.xml'));
        $this->assertFalse($this->parsesAsXml($this->entry($manifest, 'content.xml')), 'content.xml is random bytes, not XML.');

        $this->assertNotSame(ZipArchive::EM_NONE, $this->stat($entry, 'content.xml')['encryption_method']);
        $zip = $this->open($entry);
        $this->assertFalse($zip->getStream('content.xml'));
        $zip->close();

        $this->assertSame('d0cf11e0a1b11ae1', bin2hex(substr($ole, 0, 8)));
        $this->assertSame(512 * 19, strlen($ole));
        $this->assertStringContainsString("E\0n\0c\0r\0y\0p\0t\0i\0o\0n\0I\0n\0f\0o\0", $ole);
        $this->assertStringContainsString("E\0n\0c\0r\0y\0p\0t\0e\0d\0P\0a\0c\0k\0a\0g\0e\0", $ole);
    }

    public function test_broken_packages_and_the_repeated_block(): void
    {
        $repeated = $this->repeatedBlockSpreadsheet();

        $this->assertNotTrue((new ZipArchive)->open($this->corruptPackage(), ZipArchive::RDONLY));
        $this->assertStringEndsWith('<root/>', $this->entry($this->wrongRootPackage(), 'word/document.xml'));
        $this->assertStringEndsWith('<root/>', $this->entry($this->wrongRootPackage('xlsx'), 'xl/workbook.xml'));
        $this->assertStringEndsWith('<root/>', $this->entry($this->wrongRootPackage('odp'), 'content.xml'));
        $this->assertStringContainsString(
            '<table:table-row table:number-rows-repeated="1048540"><table:table-cell table:number-columns-repeated="1024"/></table:table-row></table:table>',
            $this->entry($repeated, 'content.xml'),
        );
        $this->assertLessThan(10000, filesize($repeated));
    }

    public function test_a_prefixed_package_keeps_its_entries_and_finfo_sees_the_prefix(): void
    {
        $source = $this->packageFile('xlsx');
        $prefix = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n".str_repeat('0', 1000)."\n";
        $path = $this->prefixedPackage($prefix, $source, 'xlsx');

        $this->assertStringEndsWith('.xlsx', $path);
        $this->assertStringStartsWith($prefix, $this->bytes($path));
        $this->assertSame(filesize($source) + strlen($prefix), filesize($path));
        $this->assertSame('application/pdf', $this->mime($path));
        $this->assertSame($this->names($source), $this->names($path));
        $this->assertSame($this->entry($source, 'xl/workbook.xml'), $this->entry($path, 'xl/workbook.xml'));
    }

    public function test_built_packages_are_removed_after_the_test(): void
    {
        $path = $this->packageFile();
        $this->assertFileExists($path);

        $this->removeBuiltPackages();

        $this->assertFileDoesNotExist($path);
    }

    /** MIME type from finfo, as FileInspector sees it. */
    private function mime(string $path): string
    {
        return (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
    }

    /** Opens a built package for reading. */
    private function open(string $path): ZipArchive
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::RDONLY));

        return $zip;
    }

    /**
     * Entry names in ZIP order.
     *
     * @return list<string>
     */
    private function names(string $path): array
    {
        $zip = $this->open($path);
        $names = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = (string) $zip->getNameIndex($index);
        }
        $zip->close();

        return $names;
    }

    /**
     * Size, compressed size, compression and encryption of an entry from the central directory.
     *
     * @return array{size: int, comp_size: int, comp_method: int, encryption_method: int}
     */
    private function stat(string $path, string $name): array
    {
        $zip = $this->open($path);
        $stat = $zip->statName($name);
        $zip->close();
        $this->assertIsArray($stat, $name);

        return ['size' => (int) $stat['size'], 'comp_size' => (int) $stat['comp_size'], 'comp_method' => (int) $stat['comp_method'], 'encryption_method' => (int) $stat['encryption_method']];
    }

    /** Content of an entry. */
    private function entry(string $path, string $name): string
    {
        $zip = $this->open($path);
        $content = $zip->getFromName($name);
        $zip->close();

        return (string) $content;
    }

    /** Uncompressed size claimed by the local file header of an entry (the header is found by its signature and name). */
    private function localHeaderSize(string $path, string $name): int
    {
        $bytes = $this->bytes($path);
        for ($offset = strpos($bytes, "PK\x03\x04"); $offset !== false; $offset = strpos($bytes, "PK\x03\x04", $offset + 4)) {
            $nameLength = unpack('v', $bytes, $offset + 26);
            if (is_array($nameLength) && substr($bytes, $offset + 30, (int) $nameLength[1]) === $name) {
                $size = unpack('V', $bytes, $offset + 22);

                return is_array($size) ? (int) $size[1] : -1;
            }
        }
        $this->fail("No local file header of $name");
    }

    /** Whether libxml parses the content as a well-formed document (errors kept internal). */
    private function parsesAsXml(string $content): bool
    {
        $previous = libxml_use_internal_errors(true);
        $parsed = simplexml_load_string($content, null, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $parsed !== false;
    }

    /** Bytes an entry really yields when streamed. */
    private function streamedBytes(string $path, string $name): int
    {
        $zip = $this->open($path);
        $stream = $zip->getStream($name);
        $this->assertIsResource($stream);
        $bytes = 0;
        while (! feof($stream)) {
            $bytes += strlen((string) fread($stream, 65536));
        }
        fclose($stream);
        $zip->close();

        return $bytes;
    }

    /** Bytes of a file. */
    private function bytes(string $path): string
    {
        return (string) file_get_contents($path);
    }
}
