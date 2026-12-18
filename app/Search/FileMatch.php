<?php

namespace App\Search;

final class FileMatch
{
    public function __construct(
        public readonly int $documentId,
        public readonly int $fileId,
        public readonly string $fileName,
        public readonly ?int $position,
        public readonly int $total,
        public readonly string $window,
    ) {}

    public static function fromRow(object $row): self
    {
        $data = get_object_vars($row);

        return new self(
            (int) ($data['document_id'] ?? 0),
            (int) ($data['file_id'] ?? 0),
            (string) ($data['file_name'] ?? ''),
            isset($data['pos']) ? (int) $data['pos'] : null,
            (int) ($data['total'] ?? 0),
            (string) ($data['snippet_window'] ?? ''),
        );
    }
}
