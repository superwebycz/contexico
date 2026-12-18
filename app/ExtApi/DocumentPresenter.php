<?php

namespace App\ExtApi;

use App\Models\Document;
use App\Models\DocumentFile;

/**
 * The stable v1 shape of a document for modules: no paths, hashes of passwords, tokens or e-mails.
 */
final class DocumentPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function summary(Document $document): array
    {
        return [
            'id' => $document->id,
            'name' => $document->name,
            'status' => $document->status,
            'document_type' => ['id' => $document->type->id, 'name' => $document->type->name, 'code' => $document->type->code],
            'type_version' => $document->type_version,
            'department' => ['id' => $document->department->id, 'name' => $document->department->name],
            'author' => ['id' => $document->author->id, 'name' => $document->author->name],
            'created_via_client' => $document->created_via_client_id !== null,
            'created_at' => $document->created_at?->toJSON(),
            'updated_at' => $document->updated_at?->toJSON(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function detail(Document $document): array
    {
        return [
            ...self::summary($document),
            'metadata' => (object) $document->metadata,
            'summary' => $document->summary,
            'files' => $document->activeFiles->map(fn (DocumentFile $file) => [
                'id' => $file->id,
                'name' => $file->original_name,
                'size' => $file->size,
                'mime_type' => $file->mime_type,
                'text_status' => $file->text?->status->value,
                'created_at' => $file->created_at?->toJSON(),
            ])->values()->all(),
        ];
    }
}
