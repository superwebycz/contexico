<?php

namespace App\Documents;

use App\Models\Document;
use App\Models\DocumentFile;
use App\Storage\DocumentStorage;
use App\Storage\StorageUnavailableException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The single way a file enters the document storage and becomes an attachment (upload of milestone 3,
 * folder import and filing of an incoming item in milestone 6).
 */
class AttachmentStore
{
    public function __construct(private readonly DocumentStorage $storage) {}

    /**
     * Copies a local file into the document storage under a new random key.
     *
     * @return array{storage_key: string, sha256: string, size: int}
     *
     * @throws StorageUnavailableException
     */
    public function store(string $path): array
    {
        $key = self::newKey();
        $this->storage->put($key, $path);

        return ['storage_key' => $key, 'sha256' => (string) hash_file('sha256', $path), 'size' => (int) filesize($path)];
    }

    public function discard(string $storageKey): void
    {
        rescue(fn () => $this->storage->delete($storageKey));
    }

    /**
     * Creates the attachment row; the caller holds the lock of the document row inside a transaction.
     *
     * @param  array{storage_key: string, sha256: string, size: int}  $stored
     */
    public function attach(Document $locked, array $stored, string $originalName, string $mimeType, int $uploadedBy): DocumentFile
    {
        if ($locked->activeFiles()->count() >= (int) config('contexico.documents.max_files')) {
            throw ValidationException::withMessages(['file' => __('dms.validation.too_many_files')]);
        }

        return $locked->files()->create([
            'original_name' => $originalName,
            'storage_key' => $stored['storage_key'],
            'sha256' => $stored['sha256'],
            'size' => $stored['size'],
            'mime_type' => $mimeType,
            'uploaded_by' => $uploadedBy,
        ]);
    }

    private static function newKey(): string
    {
        $uuid = (string) Str::uuid();

        return substr($uuid, 0, 2).'/'.$uuid;
    }
}
