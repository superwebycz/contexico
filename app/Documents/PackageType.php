<?php

namespace App\Documents;

use App\Extraction\ExtractionException;
use App\Extraction\PackageText;
use App\Extraction\SafeXml;
use ZipArchive;

/**
 * Second look at an Office file whose type finfo did not recognise (milestone 27, N1 and refinements 7 and 8): an
 * OLE compound file (a password-protected or old binary Office file) by its signature, and the type of an Office
 * Open XML or OpenDocument package by its content. Only small entries are read: the content types (up to 1 MB,
 * through SafeXml) and the mimetype entry (up to 100 bytes); the main part is never unpacked. A package with more
 * entries than the limit is not opened. No Laravel: it runs in the web process and the import, the limit comes in.
 */
final class PackageType
{
    private const OLE_SIGNATURE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    private const CONTENT_TYPES_BYTES = 1048576;

    private const MIMETYPE_BYTES = 100;

    private const CONTENT_TYPES = 'http://schemas.openxmlformats.org/package/2006/content-types';

    /** Content type of the main part by the MIME type of an Office Open XML package. */
    private const MAIN_PARTS = [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml',
    ];

    /** MIME types of the OpenDocument packages, as their mimetype entry names them. */
    private const OPEN_DOCUMENTS = [
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation',
    ];

    /** At most $maxEntries entries in a package (contexico.extraction.package.entries). */
    public function __construct(private readonly int $maxEntries) {}

    /** Whether the file at $path starts with the signature of an OLE compound file. */
    public static function isOleContainer(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        try {
            return fread($handle, strlen(self::OLE_SIGNATURE)) === self::OLE_SIGNATURE;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Whether the package at $path is of type $mimeType: an Office Open XML package has an Override of exactly the
     * content type of its main part (no template, slide show or macro variant; case ignored as OPC compares content
     * types) and that part exists; an OpenDocument package has a mimetype entry of exactly $mimeType (surrounding
     * whitespace aside) and content.xml.
     */
    public function matches(string $path, string $mimeType): bool
    {
        $open = in_array($mimeType, self::OPEN_DOCUMENTS, true);
        if (! $open && ! isset(self::MAIN_PARTS[$mimeType])) {
            return false;
        }
        $entries = PackageText::entryCount($path);
        $zip = new ZipArchive;
        if ($entries === null || $entries > $this->maxEntries || $zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }

        try {
            return $zip->numFiles <= $this->maxEntries
                && ($open ? $this->hasMimetype($zip, $mimeType) : $this->hasMainPart($zip, self::MAIN_PARTS[$mimeType]));
        } catch (ExtractionException) {
            return false;
        } finally {
            $zip->close();
        }
    }

    /**
     * Whether [Content_Types].xml overrides a part with the content type $type and the part is in the package.
     *
     * @throws ExtractionException when the content types are too large or not safe, well-formed XML
     */
    private function hasMainPart(ZipArchive $zip, string $type): bool
    {
        $stream = $this->stream($zip, '[Content_Types].xml');
        if ($stream === null) {
            return false;
        }
        $parts = [];
        SafeXml::read($stream, self::CONTENT_TYPES_BYTES, function (SafeXml $xml) use ($type, &$parts): int {
            if ($xml->type === SafeXml::ELEMENT && $xml->is('Override', self::CONTENT_TYPES) && strtolower((string) $xml->attribute('ContentType')) === $type) {
                $parts[] = rawurldecode(ltrim((string) $xml->attribute('PartName'), '/'));
            }

            return SafeXml::NEXT;
        }, ['Override' => true], ['Types', [self::CONTENT_TYPES]]);

        foreach ($parts as $part) {
            if ($part !== '' && ! str_ends_with($part, '/') && ! str_contains($part, "\0") && $this->index($zip, $part) !== null) {
                return true;
            }
        }

        return false;
    }

    /** Whether the mimetype entry holds exactly $mimeType and the package has content.xml. */
    private function hasMimetype(ZipArchive $zip, string $mimeType): bool
    {
        $stream = $this->index($zip, 'content.xml', false) === null ? null : $this->stream($zip, 'mimetype', false);
        if ($stream === null) {
            return false;
        }

        try {
            $value = stream_get_contents($stream, self::MIMETYPE_BYTES + 1);
        } finally {
            fclose($stream);
        }

        return is_string($value) && strlen($value) <= self::MIMETYPE_BYTES && trim($value) === $mimeType;
    }

    /**
     * Stream of the unencrypted entry $name (OPC part names ignore case when $anyCase), or null.
     *
     * @return resource|null
     */
    private function stream(ZipArchive $zip, string $name, bool $anyCase = true)
    {
        $index = $this->index($zip, $name, $anyCase);
        $stat = $index === null ? false : $zip->statIndex($index);
        if ($stat === false || $stat['encryption_method'] !== ZipArchive::EM_NONE) {
            return null;
        }
        $stream = $zip->getStreamIndex($index);

        return $stream === false ? null : $stream;
    }

    /** Index of the entry $name, by its exact name first and then ignoring case when $anyCase. */
    private function index(ZipArchive $zip, string $name, bool $anyCase = true): ?int
    {
        $index = $zip->locateName($name);
        if ($index === false && $anyCase) {
            $index = $zip->locateName($name, ZipArchive::FL_NOCASE);
        }

        return $index === false ? null : $index;
    }
}
