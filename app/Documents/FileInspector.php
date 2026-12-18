<?php

namespace App\Documents;

use App\System\SystemProbe;

/**
 * Checks a file before it becomes an attachment: shared by the upload of milestone 3 and the folder import.
 * The type always comes from the content, the extension only has to agree with it.
 */
class FileInspector
{
    public const EMPTY = 'file_empty';

    public const TOO_LARGE = 'file_too_large';

    public const TYPE_NOT_ALLOWED = 'file_type_not_allowed';

    public const TYPE_MISMATCH = 'file_type_mismatch';

    public const PROTECTED_OR_LEGACY = 'file_protected_or_legacy';

    /** What finfo says about a package it does not recognise (milestone 27, N1). */
    private const UNRECOGNISED = ['application/zip', 'application/octet-stream'];

    /** Extensions whose OLE compound file is a password-protected or old Office file (refinement 7). */
    private const OLE_EXTENSIONS = ['docx', 'xlsx', 'pptx'];

    /** Asks the environment whether the zip and xmlreader extensions are loaded. */
    public function __construct(private readonly SystemProbe $probe) {}

    /**
     * @return array{error: string|null, mime_type: string}
     */
    public function inspect(string $path, string $originalName, int $size): array
    {
        if ($size === 0) {
            return ['error' => self::EMPTY, 'mime_type' => ''];
        }

        if ($size > self::maxBytes()) {
            return ['error' => self::TOO_LARGE, 'mime_type' => ''];
        }

        $extension = FileTypes::extensionOf(FileName::sanitize($originalName));

        if (! FileTypes::isAllowedExtension($extension)) {
            return ['error' => self::TYPE_NOT_ALLOWED, 'mime_type' => ''];
        }

        $mimeType = FileTypes::detectMimeType($path);

        if (! FileTypes::contentMatchesExtension($mimeType, $extension)) {
            return $this->unmatched($path, $extension, $mimeType);
        }

        return ['error' => null, 'mime_type' => $mimeType];
    }

    public static function maxBytes(): int
    {
        return (int) config('contexico.documents.max_file_size_kb') * 1024;
    }

    /**
     * finfo disagrees with an allowed extension (T9): an OLE compound file named .docx, .xlsx or .pptx is password
     * protected or an old Office file; an Office package that finfo calls a ZIP or unknown data gets its canonical
     * MIME type when PackageType recognises it (needs zip and xmlreader); anything else stays a mismatch.
     *
     * @return array{error: string|null, mime_type: string}
     */
    private function unmatched(string $path, string $extension, string $mimeType): array
    {
        if (in_array($extension, self::OLE_EXTENSIONS, true) && PackageType::isOleContainer($path)) {
            return ['error' => self::PROTECTED_OR_LEGACY, 'mime_type' => $mimeType];
        }

        $expected = FileTypes::MIME_TYPES[$extension][0] ?? '';

        if (in_array($expected, FileTypes::OFFICE_MIME_TYPES, true) && in_array($mimeType, self::UNRECOGNISED, true) && $this->readsPackages()
            && (new PackageType((int) config('contexico.extraction.package.entries')))->matches($path, $expected)) {
            return ['error' => null, 'mime_type' => $expected];
        }

        return ['error' => self::TYPE_MISMATCH, 'mime_type' => $mimeType];
    }

    /** Whether this PHP can look into a package: the zip and xmlreader extensions are loaded. */
    private function readsPackages(): bool
    {
        return $this->probe->extensionLoaded('zip') && $this->probe->extensionLoaded('xmlreader');
    }
}
