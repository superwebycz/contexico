<?php

namespace Tests\Concerns;

use App\Extraction\ToolRunner;
use PHPUnit\Framework\Attributes\After;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Builds OOXML and ODF packages at test time: entry order and compression, the Word for Mac layout, a moved
 * mimetype, limits, unsafe XML, encryption, broken packages and a fabricated OLE container.
 * Every builder returns the path of a temporary file that is removed after the test.
 */
trait BuildsPackages
{
    /** @var list<string> */
    private array $builtPackages = [];

    private const PACKAGE_TIME = 1792227600;

    private const PACKAGE_ENTITY_MARKER = 'entityleakmarker';

    private const PACKAGE_XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n";

    private const PACKAGE_ODF_NAMESPACES = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0" office:version="1.3"';

    /** Skips the test without the zip extension; CONTEXICO_REQUIRE_BINARIES=1 turns the skip into a failure. */
    protected function requirePackageSupport(): void
    {
        if (class_exists(ZipArchive::class)) {
            return;
        }

        if (getenv('CONTEXICO_REQUIRE_BINARIES') === '1') {
            $this->fail('Missing PHP extension zip');
        }

        $this->markTestSkipped('Missing PHP extension zip');
    }

    /**
     * Skips the test without the zip and xmlreader extensions (and without prlimit when $limits);
     * CONTEXICO_REQUIRE_BINARIES=1 turns the skip into a failure.
     */
    protected function requirePackageReader(bool $limits = false): void
    {
        $missing = array_keys(array_filter([
            'PHP extension zip' => ! class_exists(ZipArchive::class),
            'PHP extension xmlreader' => ! class_exists(XMLReader::class),
            'prlimit (util-linux)' => $limits && ToolRunner::resolve('prlimit') === null,
        ]));
        if ($missing === []) {
            return;
        }

        if (getenv('CONTEXICO_REQUIRE_BINARIES') === '1') {
            $this->fail('Missing '.implode(', ', $missing));
        }

        $this->markTestSkipped('Missing '.implode(', ', $missing));
    }

    /** Removes the packages built during the test. */
    #[After]
    protected function removeBuiltPackages(): void
    {
        foreach ($this->builtPackages as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->builtPackages = [];
    }

    /** Canonical MIME type of a package extension. */
    protected function packageMimeType(string $extension): string
    {
        return PackageTextCases::OFFICE_MIME_TYPES[$extension] ?? throw new RuntimeException("Unknown package type $extension");
    }

    /**
     * Parts of a minimal package with one paragraph (row, slide) of text: OOXML in the order Word writes them
     * (content types, relationships, main part, properties), ODF in the order LibreOffice writes them.
     *
     * @return array<string, string> entry name => content; a name ending with / is a directory
     */
    protected function packageParts(string $extension = 'docx', string $text = 'Package text'): array
    {
        $body = $this->packageXml($extension, [htmlspecialchars($text, ENT_XML1)]);
        $properties = [
            'docProps/core.xml' => self::PACKAGE_XML.'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:creator>Contexico Fixtures</dc:creator></cp:coreProperties>',
            'docProps/app.xml' => self::PACKAGE_XML.'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>Contexico tests</Application></Properties>',
        ];

        return match ($extension) {
            'docx' => [
                '[Content_Types].xml' => $this->contentTypes(['/word/document.xml' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml']),
                '_rels/.rels' => $this->rootRelationships('word/document.xml'),
                'word/_rels/document.xml.rels' => $this->relationships([]),
                'word/document.xml' => $body,
            ] + $properties,
            'xlsx' => [
                '[Content_Types].xml' => $this->contentTypes([
                    '/xl/workbook.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
                    '/xl/worksheets/sheet1.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml',
                ]),
                '_rels/.rels' => $this->rootRelationships('xl/workbook.xml'),
                'xl/_rels/workbook.xml.rels' => $this->relationships(['rId1' => ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet', 'worksheets/sheet1.xml']]),
                'xl/workbook.xml' => self::PACKAGE_XML.'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="List1" sheetId="1" r:id="rId1"/></sheets></workbook>',
                'xl/worksheets/sheet1.xml' => $body,
            ] + $properties,
            'pptx' => [
                '[Content_Types].xml' => $this->contentTypes([
                    '/ppt/presentation.xml' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml',
                    '/ppt/slides/slide1.xml' => 'application/vnd.openxmlformats-officedocument.presentationml.slide+xml',
                ]),
                '_rels/.rels' => $this->rootRelationships('ppt/presentation.xml'),
                'ppt/_rels/presentation.xml.rels' => $this->relationships(['rId1' => ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide', 'slides/slide1.xml']]),
                'ppt/presentation.xml' => self::PACKAGE_XML.'<p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><p:sldIdLst><p:sldId id="256" r:id="rId1"/></p:sldIdLst></p:presentation>',
                'ppt/slides/slide1.xml' => $body,
            ] + $properties,
            'odt', 'ods', 'odp' => [
                'mimetype' => $this->packageMimeType($extension),
                'Configurations2/' => '',
                'styles.xml' => self::PACKAGE_XML.'<office:document-styles '.self::PACKAGE_ODF_NAMESPACES.'/>',
                'manifest.rdf' => self::PACKAGE_XML.'<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"/>',
                'content.xml' => $body,
                'meta.xml' => self::PACKAGE_XML.'<office:document-meta '.self::PACKAGE_ODF_NAMESPACES.' xmlns:meta="urn:oasis:names:tc:opendocument:xmlns:meta:1.0"><office:meta><meta:initial-creator>Contexico Fixtures</meta:initial-creator></office:meta></office:document-meta>',
                'settings.xml' => self::PACKAGE_XML.'<office:document-settings '.self::PACKAGE_ODF_NAMESPACES.'/>',
                'Thumbnails/thumbnail.png' => $this->packagePng(),
                'META-INF/manifest.xml' => $this->manifest($this->packageMimeType($extension)),
            ],
            default => throw new RuntimeException("Unknown package type $extension"),
        };
    }

    /**
     * Writes the entries in the given order: names in $stored are stored, the others deflated (directories are always
     * stored), names in $encrypted are encrypted in the ZIP with AES-256 and the password "fixture".
     *
     * @param  array<string, string>  $entries  entry name => content; a name ending with / is a directory
     * @param  list<string>  $stored
     * @param  list<string>  $encrypted
     */
    protected function writePackage(array $entries, string $extension, array $stored = [], array $encrypted = []): string
    {
        $path = $this->packagePath($extension);
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot create $path");
        }
        foreach ($entries as $name => $content) {
            $directory = str_ends_with($name, '/');
            if ($directory) {
                $zip->addEmptyDir(rtrim($name, '/'));
            } else {
                $zip->addFromString($name, $content);
            }
            $zip->setCompressionName($name, $directory || in_array($name, $stored, true) ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE);
            $zip->setMtimeName($name, self::PACKAGE_TIME);
            if (in_array($name, $encrypted, true)) {
                $zip->setEncryptionName($name, ZipArchive::EM_AES_256, 'fixture');
            }
        }
        $zip->close();

        return $path;
    }

    /**
     * Package with the default parts; entries named in $first come first in that order, the others follow in the
     * default order. Uncompressed packages store every entry; ODF always stores mimetype and the thumbnail.
     *
     * @param  list<string>  $first
     * @param  array<string, string>  $extra  entries added after the default parts
     */
    protected function packageFile(string $extension = 'docx', array $first = [], bool $compressed = true, string $text = 'Package text', array $extra = []): string
    {
        $parts = $this->packageParts($extension, $text) + $extra;
        $ordered = [];
        foreach ($first as $name) {
            $ordered[$name] = $parts[$name] ?? throw new RuntimeException("No entry $name in $extension");
        }

        return $this->writePackage($ordered + $parts, $extension, $compressed ? ['mimetype', 'Thumbnails/thumbnail.png'] : array_keys($parts));
    }

    /** ODF package with mimetype at the given ZIP index (0 = first, as LibreOffice writes it); empty images fill the gap. */
    protected function odfPackage(string $extension = 'odt', int $mimetypeIndex = 0, bool $storeMimetype = true, string $text = 'Package text'): string
    {
        $parts = $this->packageParts($extension, $text);
        $mimetype = ['mimetype' => $parts['mimetype']];
        unset($parts['mimetype']);
        for ($n = 1; count($parts) < $mimetypeIndex; $n++) {
            $parts["Pictures/image$n.png"] = $this->packagePng();
        }
        $entries = array_slice($parts, 0, $mimetypeIndex, true) + $mimetype + array_slice($parts, $mimetypeIndex, null, true);

        return $this->writePackage($entries, $extension, $storeMimetype ? ['mimetype', 'Thumbnails/thumbnail.png'] : ['Thumbnails/thumbnail.png']);
    }

    /** DOCX in the layout of Word for Mac: content types, relationships, three customXml parts and a thumbnail before word/. */
    protected function macLayoutPackage(string $text = 'Package text'): string
    {
        $parts = $this->packageParts('docx', $text);
        $types = $this->contentTypes([
            '/word/document.xml' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
            '/customXml/itemProps1.xml' => 'application/vnd.openxmlformats-officedocument.customXmlProperties+xml',
        ]);

        return $this->writePackage([
            '[Content_Types].xml' => $types,
            '_rels/.rels' => $this->rootRelationships('word/document.xml', true),
            'customXml/_rels/item1.xml.rels' => $this->relationships(['rId1' => ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/customXmlProps', 'itemProps1.xml']]),
            'customXml/item1.xml' => self::PACKAGE_XML.'<b:Sources xmlns:b="http://schemas.openxmlformats.org/officeDocument/2006/bibliography" SelectedStyle="" StyleName=""/>',
            'customXml/itemProps1.xml' => self::PACKAGE_XML.'<ds:datastoreItem ds:itemID="{6A2C1D3E-0000-4000-8000-000000000001}" xmlns:ds="http://schemas.openxmlformats.org/officeDocument/2006/customXml"><ds:schemaRefs><ds:schemaRef ds:uri="http://schemas.openxmlformats.org/officeDocument/2006/bibliography"/></ds:schemaRefs></ds:datastoreItem>',
            'docProps/app.xml' => $parts['docProps/app.xml'],
            'docProps/core.xml' => $parts['docProps/core.xml'],
            'docProps/thumbnail.jpeg' => "\xFF\xD8\xFF\xE0".$this->packageNoise(2048)."\xFF\xD9",
            'word/_rels/document.xml.rels' => $this->relationships(['rId1' => ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/customXml', '../customXml/item1.xml']]),
            'word/document.xml' => $parts['word/document.xml'],
        ], 'docx');
    }

    /** Package with $count entries in total; the entries after the default parts are empty images. */
    protected function manyEntriesPackage(int $count = 10001, string $extension = 'docx'): string
    {
        $entries = $this->packageParts($extension);
        $media = match ($extension) {
            'docx' => 'word/media/',
            'xlsx' => 'xl/media/',
            'pptx' => 'ppt/media/',
            default => 'Pictures/',
        };
        for ($n = 1; count($entries) < $count; $n++) {
            $entries[$media."image$n.png"] = '';
        }

        return $this->writePackage($entries, $extension, ['mimetype']);
    }

    /** Small package whose end of central directory record claims $claimed entries; the archive has only the default parts. */
    protected function claimedEntriesPackage(int $claimed = 10001, string $extension = 'docx'): string
    {
        if ($claimed > 0xFFFF) {
            throw new RuntimeException('The record holds at most 65535 entries');
        }
        $path = $this->writePackage($this->packageParts($extension), $extension, ['mimetype']);
        $bytes = $this->readPackage($path);
        $end = $this->endOfCentralDirectory($bytes);
        file_put_contents($path, substr_replace($bytes, pack('vv', $claimed, $claimed), $end + 8, 4));

        return $path;
    }

    /**
     * Package with $count entries whose ZIP comment is a fake end of central directory record claiming $claimed
     * entries; the fake record is the last one in the file and its own comment length fits (libzip refuses such a
     * comment, so the bytes are written directly).
     */
    protected function fakeEndRecordPackage(int $count = 10001, int $claimed = 1): string
    {
        $path = $this->manyEntriesPackage($count);
        $bytes = $this->readPackage($path);
        $end = $this->endOfCentralDirectory($bytes);
        $fake = "PK\x05\x06".pack('vvvv', 0, 0, $claimed, $claimed).substr($bytes, $end + 12, 8).pack('v', 0);
        file_put_contents($path, substr_replace($bytes, pack('v', strlen($fake)), $end + 20, 2).$fake);

        return $path;
    }

    /**
     * Package whose main part has at least $realBytes, while its local header and the central directory claim
     * $claimedBytes; $sparse pads with whitespace instead of empty paragraphs (fewer XML nodes, a faster test).
     */
    protected function lyingSizePackage(int $realBytes = 1048576, int $claimedBytes = 100, string $extension = 'docx', bool $sparse = false): string
    {
        $entries = $this->packageParts($extension);
        $main = $this->packageBody($extension)[0];
        $entries[$main] = $this->paddedBody($extension, $realBytes, $sparse);
        $path = $this->writePackage($entries, $extension, ['mimetype']);
        $this->rewriteEntrySize($path, $main, $claimedBytes);

        return $path;
    }

    /**
     * Package whose main part inflates to at least $bytes of empty paragraphs (ratio far above 100:1); $sparse puts
     * whitespace between them (fewer XML nodes, a faster test).
     */
    protected function deflateBombPackage(int $bytes = 20971520, string $extension = 'docx', bool $sparse = false): string
    {
        $entries = $this->packageParts($extension);
        $entries[$this->packageBody($extension)[0]] = $this->paddedBody($extension, $bytes, $sparse);

        return $this->writePackage($entries, $extension, ['mimetype']);
    }

    /**
     * Package whose main part declares a DOCTYPE with an external entity and uses it in the text: 'file' points to a
     * temporary file with PACKAGE_ENTITY_MARKER, 'http' to a closed loopback port.
     */
    protected function externalEntityPackage(string $scheme = 'file', string $extension = 'docx'): string
    {
        if ($scheme === 'http') {
            $target = 'http://127.0.0.1:9/entity.xml';
        } else {
            $target = $this->packagePath('txt');
            file_put_contents($target, self::PACKAGE_ENTITY_MARKER);
            $target = 'file://'.$target;
        }

        return $this->doctypePackage($extension, '<!ENTITY external SYSTEM "'.$target.'">', '&external;');
    }

    /** Package whose main part is a billion laughs document (ten levels of nested internal entities). */
    protected function billionLaughsPackage(string $extension = 'docx'): string
    {
        $entities = '<!ENTITY lol0 "lol">';
        for ($level = 1; $level <= 9; $level++) {
            $entities .= '<!ENTITY lol'.$level.' "'.str_repeat('&lol'.($level - 1).';', 10).'">';
        }

        return $this->doctypePackage($extension, $entities, '&lol9;');
    }

    /** ODF package whose manifest has the DOCTYPE of old OpenOffice versions (public identifier, no internal subset). */
    protected function oldManifestPackage(string $extension = 'odt', string $text = 'Package text'): string
    {
        $entries = $this->packageParts($extension, $text);
        $entries['META-INF/manifest.xml'] = str_replace(
            '<manifest:manifest ',
            '<!DOCTYPE manifest:manifest PUBLIC "-//OpenOffice.org//DTD Manifest 1.0//EN" "Manifest.dtd">'."\n".'<manifest:manifest ',
            $entries['META-INF/manifest.xml'],
        );

        return $this->writePackage($entries, $extension, ['mimetype', 'Thumbnails/thumbnail.png']);
    }

    /**
     * ODF package encrypted per entry as LibreOffice did before the whole-package format: readable mimetype,
     * content.xml and styles.xml replaced by random bytes and marked with manifest:encryption-data.
     */
    protected function encryptedManifestPackage(string $extension = 'odt'): string
    {
        $entries = $this->packageParts($extension);
        $entries['content.xml'] = $this->packageNoise(1024);
        $entries['styles.xml'] = $this->packageNoise(512);
        $entries['META-INF/manifest.xml'] = $this->manifest($this->packageMimeType($extension), ['content.xml', 'styles.xml']);

        return $this->writePackage($entries, $extension, ['mimetype', 'Thumbnails/thumbnail.png', 'content.xml', 'styles.xml']);
    }

    /** Package whose main part is encrypted in the ZIP itself (AES-256, password "fixture"). */
    protected function encryptedEntryPackage(string $extension = 'odt'): string
    {
        return $this->writePackage($this->packageParts($extension), $extension, ['mimetype', 'Thumbnails/thumbnail.png'], [$this->packageBody($extension)[0]]);
    }

    /** Package cut in half: the first local headers remain, the central directory is gone. */
    protected function corruptPackage(string $extension = 'docx'): string
    {
        $path = $this->packageFile($extension);
        $bytes = $this->readPackage($path);
        file_put_contents($path, substr($bytes, 0, intdiv(strlen($bytes), 2)));

        return $path;
    }

    /** Package whose root part (document, workbook, presentation or content.xml) is <root/>, like the old dummy fixtures. */
    protected function wrongRootPackage(string $extension = 'docx'): string
    {
        $entries = $this->packageParts($extension);
        $root = match ($extension) {
            'docx' => 'word/document.xml',
            'xlsx' => 'xl/workbook.xml',
            'pptx' => 'ppt/presentation.xml',
            default => 'content.xml',
        };
        $entries[$root] = self::PACKAGE_XML.'<root/>';

        return $this->writePackage($entries, $extension, ['mimetype', 'Thumbnails/thumbnail.png']);
    }

    /** ODS as LibreOffice writes a sheet: a row of text, then the trailing empty block of 1 048 540 rows × 1 024 cells. */
    protected function repeatedBlockSpreadsheet(string $text = 'Package text'): string
    {
        $entries = $this->packageParts('ods', $text);
        $entries['content.xml'] = str_replace(
            '</table:table>',
            '<table:table-row table:number-rows-repeated="1048540"><table:table-cell table:number-columns-repeated="1024"/></table:table-row></table:table>',
            $entries['content.xml'],
        );

        return $this->writePackage($entries, 'ods', ['mimetype', 'Thumbnails/thumbnail.png']);
    }

    /**
     * OLE compound file (CFB version 3) with the streams EncryptionInfo and EncryptedPackage, the container Office
     * uses for a password-protected file. The content is random; the file only looks like one.
     */
    protected function oleContainer(string $extension = 'docx'): string
    {
        $info = pack('vvV', 4, 4, 0x40).'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><encryption xmlns="http://schemas.microsoft.com/office/2006/encryption"/>';
        $streams = [
            'EncryptionInfo' => str_pad($info, 4096, ' '),
            'EncryptedPackage' => pack('P', 4088).$this->packageNoise(4088),
        ];
        $fat = [0 => 0xFFFFFFFD, 1 => 0xFFFFFFFE];
        $data = '';
        $starts = [];
        $sector = 2;
        foreach ($streams as $name => $bytes) {
            $count = intdiv(strlen($bytes), 512);
            $starts[$name] = $sector;
            for ($n = 0; $n < $count; $n++) {
                $fat[$sector + $n] = $n === $count - 1 ? 0xFFFFFFFE : $sector + $n + 1;
            }
            $sector += $count;
            $data .= $bytes;
        }
        $header = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 16)
            .pack('vvvvv', 0x3E, 3, 0xFFFE, 9, 6).str_repeat("\0", 6)
            .pack('V9', 0, 1, 1, 0, 4096, 0xFFFFFFFE, 0, 0xFFFFFFFE, 0)
            .pack('V', 0).str_repeat("\xFF", 108 * 4);
        $directory = $this->oleEntry('Root Entry', 5, 1, 0xFFFFFFFF, 0xFFFFFFFF, 1, 0xFFFFFFFE, 0)
            .$this->oleEntry('EncryptionInfo', 2, 1, 0xFFFFFFFF, 2, 0xFFFFFFFF, $starts['EncryptionInfo'], strlen($streams['EncryptionInfo']))
            .$this->oleEntry('EncryptedPackage', 2, 0, 0xFFFFFFFF, 0xFFFFFFFF, 0xFFFFFFFF, $starts['EncryptedPackage'], strlen($streams['EncryptedPackage']))
            .$this->oleEntry('', 0, 0, 0xFFFFFFFF, 0xFFFFFFFF, 0xFFFFFFFF, 0, 0);
        $path = $this->packagePath($extension);
        file_put_contents($path, $header.str_pad(pack('V*', ...$fat), 512, "\xFF").$directory.$data);

        return $path;
    }

    /**
     * OLE compound file of an old binary Office file renamed to $extension: the container of oleContainer() with its
     * two streams named $first and $second instead (WordDocument, Workbook, PowerPoint Document, …; at most 31
     * characters each).
     */
    protected function legacyContainer(string $extension, string $first, string $second = 'SummaryInformation'): string
    {
        $path = $this->oleContainer($extension);
        $bytes = $this->readPackage($path);
        foreach (['EncryptionInfo' => $first, 'EncryptedPackage' => $second] as $old => $new) {
            $at = strpos($bytes, $this->oleName($old));
            if ($at === false || strlen($new) > 31) {
                throw new RuntimeException("Cannot name the stream $old $new");
            }
            $bytes = substr_replace($bytes, str_pad($this->oleName($new), 64, "\0").pack('v', strlen($this->oleName($new))), $at, 66);
        }
        file_put_contents($path, $bytes);

        return $path;
    }

    /** Number of entries claimed by the end of central directory record. */
    protected function claimedEntryCount(string $path): int
    {
        $bytes = $this->readPackage($path);

        return $this->packageInteger($bytes, $this->endOfCentralDirectory($bytes) + 10, 2);
    }

    /** Temporary path with the extension, removed after the test. */
    private function packagePath(string $extension): string
    {
        $path = sys_get_temp_dir().'/contexico-package-'.bin2hex(random_bytes(6)).'.'.$extension;
        $this->builtPackages[] = $path;

        return $path;
    }

    /**
     * Main text part: entry, opening markup, paragraph (row, slide line) with %s, empty paragraph, closing markup.
     *
     * @return array{string, string, string, string, string}
     */
    private function packageBody(string $extension): array
    {
        $odf = '<office:document-content '.self::PACKAGE_ODF_NAMESPACES.'><office:body>';

        return match ($extension) {
            'docx' => ['word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>', '<w:p><w:r><w:t>%s</w:t></w:r></w:p>', '<w:p/>', '</w:body></w:document>'],
            'xlsx' => ['xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>', '<row><c t="inlineStr"><is><t>%s</t></is></c></row>', '<row/>', '</sheetData></worksheet>'],
            'pptx' => ['ppt/slides/slide1.xml', '<p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><p:cSld><p:spTree><p:sp><p:txBody><a:bodyPr/>', '<a:p><a:r><a:t>%s</a:t></a:r></a:p>', '<a:p/>', '</p:txBody></p:sp></p:spTree></p:cSld></p:sld>'],
            'odt' => ['content.xml', $odf.'<office:text>', '<text:p>%s</text:p>', '<text:p/>', '</office:text></office:body></office:document-content>'],
            'ods' => ['content.xml', $odf.'<office:spreadsheet><table:table table:name="List1">', '<table:table-row><table:table-cell office:value-type="string"><text:p>%s</text:p></table:table-cell></table:table-row>', '<table:table-row><table:table-cell/></table:table-row>', '</table:table></office:spreadsheet></office:body></office:document-content>'],
            'odp' => ['content.xml', $odf.'<office:presentation><draw:page draw:name="S1"><draw:frame><draw:text-box>', '<text:p>%s</text:p>', '<text:p/>', '</draw:text-box></draw:frame></draw:page></office:presentation></office:body></office:document-content>'],
            default => throw new RuntimeException("Unknown package type $extension"),
        };
    }

    /**
     * Main part with one paragraph per (already escaped) text.
     *
     * @param  list<string>  $texts
     */
    private function packageXml(string $extension, array $texts, string $doctype = ''): string
    {
        [, $open, $paragraph, , $close] = $this->packageBody($extension);

        return self::PACKAGE_XML.$doctype.$open.implode('', array_map(fn (string $text) => sprintf($paragraph, $text), $texts)).$close;
    }

    /** Main part with one paragraph of text followed by empty paragraphs (each with 1 kB of whitespace when $sparse) up to at least $bytes. */
    private function paddedBody(string $extension, int $bytes, bool $sparse = false): string
    {
        [, , , $empty] = $this->packageBody($extension);
        $empty .= $sparse ? str_repeat(' ', 1024) : '';
        $xml = $this->packageXml($extension, ['Package text']);
        $count = max(0, (int) ceil(($bytes - strlen($xml)) / strlen($empty)));
        $close = $this->packageBody($extension)[4];

        return substr($xml, 0, -strlen($close)).str_repeat($empty, $count).$close;
    }

    /** Package whose main part starts with a DOCTYPE with the internal subset and uses $reference as its text. */
    private function doctypePackage(string $extension, string $subset, string $reference): string
    {
        [, $open] = $this->packageBody($extension);
        $root = preg_match('/^<([\w:.-]+)/', $open, $match) === 1 ? $match[1] : 'root';
        $entries = $this->packageParts($extension);
        $entries[$this->packageBody($extension)[0]] = $this->packageXml($extension, [$reference], '<!DOCTYPE '.$root.' ['.$subset.']>'."\n");

        return $this->writePackage($entries, $extension, ['mimetype', 'Thumbnails/thumbnail.png']);
    }

    /**
     * [Content_Types].xml with the defaults, the properties and the given overrides.
     *
     * @param  array<string, string>  $overrides  part name => content type
     */
    private function contentTypes(array $overrides): string
    {
        $overrides += [
            '/docProps/core.xml' => 'application/vnd.openxmlformats-package.core-properties+xml',
            '/docProps/app.xml' => 'application/vnd.openxmlformats-officedocument.extended-properties+xml',
        ];
        $xml = '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="jpeg" ContentType="image/jpeg"/><Default Extension="png" ContentType="image/png"/>';
        foreach ($overrides as $part => $type) {
            $xml .= '<Override PartName="'.$part.'" ContentType="'.$type.'"/>';
        }

        return self::PACKAGE_XML.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'.$xml.'</Types>';
    }

    /** Package relationships: main part, properties and optionally the thumbnail. */
    private function rootRelationships(string $main, bool $thumbnail = false): string
    {
        return $this->relationships([
            'rId1' => ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument', $main],
            'rId2' => ['http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties', 'docProps/core.xml'],
            'rId3' => ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties', 'docProps/app.xml'],
        ] + ($thumbnail ? ['rId4' => ['http://schemas.openxmlformats.org/package/2006/relationships/metadata/thumbnail', 'docProps/thumbnail.jpeg']] : []));
    }

    /**
     * Relationships part.
     *
     * @param  array<string, array{string, string}>  $relationships  id => [type, target]
     */
    private function relationships(array $relationships): string
    {
        $xml = '';
        foreach ($relationships as $id => [$type, $target]) {
            $xml .= '<Relationship Id="'.$id.'" Type="'.$type.'" Target="'.$target.'"/>';
        }

        return self::PACKAGE_XML.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$xml.'</Relationships>';
    }

    /**
     * ODF manifest; entries in $encrypted carry manifest:encryption-data.
     *
     * @param  list<string>  $encrypted
     */
    private function manifest(string $mimeType, array $encrypted = []): string
    {
        $xml = '<manifest:file-entry manifest:full-path="/" manifest:version="1.3" manifest:media-type="'.$mimeType.'"/>';
        foreach (['content.xml', 'styles.xml', 'meta.xml', 'settings.xml', 'manifest.rdf', 'Thumbnails/thumbnail.png'] as $entry) {
            $type = str_ends_with($entry, '.png') ? 'image/png' : (str_ends_with($entry, '.rdf') ? 'application/rdf+xml' : 'text/xml');
            if (! in_array($entry, $encrypted, true)) {
                $xml .= '<manifest:file-entry manifest:full-path="'.$entry.'" manifest:media-type="'.$type.'"/>';

                continue;
            }
            $xml .= '<manifest:file-entry manifest:full-path="'.$entry.'" manifest:media-type="'.$type.'" manifest:size="4096">'
                .'<manifest:encryption-data manifest:checksum-type="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0#sha256-1k" manifest:checksum="'.base64_encode($this->packageNoise(32)).'">'
                .'<manifest:algorithm manifest:algorithm-name="http://www.w3.org/2001/04/xmlenc#aes256-cbc" manifest:initialisation-vector="'.base64_encode($this->packageNoise(16)).'"/>'
                .'<manifest:start-key-generation manifest:start-key-generation-name="http://www.w3.org/2000/09/xmldsig#sha256" manifest:key-size="32"/>'
                .'<manifest:key-derivation manifest:key-derivation-name="PBKDF2" manifest:key-size="32" manifest:iteration-count="100000" manifest:salt="'.base64_encode($this->packageNoise(16)).'"/>'
                .'</manifest:encryption-data></manifest:file-entry>';
        }

        return self::PACKAGE_XML.'<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.3">'.$xml.'</manifest:manifest>';
    }

    /** Directory entry of an OLE compound file (128 bytes). */
    private function oleEntry(string $name, int $type, int $color, int $left, int $right, int $child, int $start, int $size): string
    {
        $utf16 = $name === '' ? '' : implode('', array_map(fn (string $char) => $char."\0", str_split($name)))."\0\0";

        return str_pad($utf16, 64, "\0").pack('vCC', strlen($utf16), $type, $color).pack('VVV', $left, $right, $child)
            .str_repeat("\0", 36).pack('VP', $start, $size);
    }

    /** Name of an OLE directory entry: UTF-16LE with the terminating null character. */
    private function oleName(string $name): string
    {
        return implode('', array_map(fn (string $char) => $char."\0", str_split($name)))."\0\0";
    }

    /** Rewrites the uncompressed size of an entry in its local header and in the central directory. */
    private function rewriteEntrySize(string $path, string $name, int $size): void
    {
        $bytes = $this->readPackage($path);
        $offset = $this->packageInteger($bytes, $this->endOfCentralDirectory($bytes) + 16, 4);
        while (substr($bytes, $offset, 4) === "PK\x01\x02") {
            $nameLength = $this->packageInteger($bytes, $offset + 28, 2);
            $skip = 46 + $nameLength + $this->packageInteger($bytes, $offset + 30, 2) + $this->packageInteger($bytes, $offset + 32, 2);
            if (substr($bytes, $offset + 46, $nameLength) === $name) {
                $bytes = substr_replace($bytes, pack('V', $size), $offset + 24, 4);
                $bytes = substr_replace($bytes, pack('V', $size), $this->packageInteger($bytes, $offset + 42, 4) + 22, 4);
            }
            $offset += $skip;
        }
        file_put_contents($path, $bytes);
    }

    /** Copy of the package at $source behind $prefix, its ZIP offsets moved by the prefix (as a self-extracting archive has them). */
    protected function prefixedPackage(string $prefix, string $source, string $extension): string
    {
        $bytes = $this->readPackage($source);
        $end = $this->endOfCentralDirectory($bytes);
        $offset = $this->packageInteger($bytes, $end + 16, 4);
        $bytes = substr_replace($bytes, pack('V', $offset + strlen($prefix)), $end + 16, 4);
        while (substr($bytes, $offset, 4) === "PK\x01\x02") {
            $bytes = substr_replace($bytes, pack('V', $this->packageInteger($bytes, $offset + 42, 4) + strlen($prefix)), $offset + 42, 4);
            $offset += 46 + $this->packageInteger($bytes, $offset + 28, 2) + $this->packageInteger($bytes, $offset + 30, 2) + $this->packageInteger($bytes, $offset + 32, 2);
        }
        $path = $this->packagePath($extension);
        file_put_contents($path, $prefix.$bytes);

        return $path;
    }

    /** Offset of the end of central directory record. */
    private function endOfCentralDirectory(string $bytes): int
    {
        $end = strrpos($bytes, "PK\x05\x06");

        return $end === false ? throw new RuntimeException('No end of central directory record') : $end;
    }

    /** Little-endian unsigned integer of 2 or 4 bytes. */
    private function packageInteger(string $bytes, int $offset, int $length): int
    {
        $value = unpack($length === 2 ? 'v' : 'V', $bytes, $offset);

        return is_array($value) && is_int($value[1]) ? $value[1] : throw new RuntimeException("No integer at $offset");
    }

    /** Bytes of a built package. */
    private function readPackage(string $path): string
    {
        $bytes = file_get_contents($path);

        return $bytes === false ? throw new RuntimeException("Cannot read $path") : $bytes;
    }

    /** Deterministic bytes that do not compress. */
    private function packageNoise(int $length): string
    {
        $bytes = '';
        for ($n = 0; strlen($bytes) < $length; $n++) {
            $bytes .= hash('sha256', 'package-noise-'.$n, true);
        }

        return substr($bytes, 0, $length);
    }

    /** A 1 × 1 px PNG. */
    private function packagePng(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==');
    }
}
