<?php

namespace App\Documents;

use finfo;

class FileTypes
{
    /**
     * @var array<string, list<string>>
     */
    public const MIME_TYPES = [
        'pdf' => ['application/pdf'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'odt' => ['application/vnd.oasis.opendocument.text'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet'],
        'odp' => ['application/vnd.oasis.opendocument.presentation'],
        'png' => ['image/png'],
        'jpg' => ['image/jpeg'],
        'txt' => ['text/plain'],
    ];

    /**
     * Office Open XML and OpenDocument packages whose text the package reader reads (milestone 27).
     *
     * @var list<string>
     */
    public const OFFICE_MIME_TYPES = [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation',
    ];

    /**
     * @var array<string, string>
     */
    private const EXTENSION_ALIASES = ['jpeg' => 'jpg'];

    /**
     * @return list<string>
     */
    public static function allowed(): array
    {
        /** @var list<string> $configured */
        $configured = config('contexico.documents.allowed_types', []);

        return array_values(array_intersect(array_keys(self::MIME_TYPES), $configured));
    }

    public static function extensionOf(string $fileName): string
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        return self::EXTENSION_ALIASES[$extension] ?? $extension;
    }

    public static function detectMimeType(string $path): string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);

        return is_string($mime) ? $mime : 'application/octet-stream';
    }

    public static function isAllowedExtension(string $extension): bool
    {
        return in_array($extension, self::allowed(), true);
    }

    public static function contentMatchesExtension(string $mimeType, string $extension): bool
    {
        return in_array($mimeType, self::MIME_TYPES[$extension] ?? [], true);
    }
}
