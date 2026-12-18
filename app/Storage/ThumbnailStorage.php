<?php

namespace App\Storage;

use Illuminate\Contracts\Filesystem\Filesystem;

/**
 * Private disk of thumbnails (milestone 17, part F), outside the web root like the documents disk (P-15). Reached
 * only through this class; the files are served by ThumbnailController after the visibility check.
 */
class ThumbnailStorage
{
    public function __construct(private readonly Filesystem $disk) {}

    public function put(string $path, string $contents): void
    {
        $this->disk->put($path, $contents);
    }

    public function exists(string $path): bool
    {
        return $this->disk->exists($path);
    }

    public function get(string $path): ?string
    {
        return $this->disk->exists($path) ? $this->disk->get($path) : null;
    }

    public function delete(string $path): void
    {
        $this->disk->delete($path);
    }

    /**
     * Size of an image in bytes, null when it is missing (milestone 29, the same rule as the size of an attachment).
     *
     * @throws StorageUnavailableException
     */
    public function size(string $path): ?int
    {
        return DiskReads::size($this->disk, $path);
    }

    /**
     * Paths of one directory ('' = the root), recursively by default; nothing for a missing directory.
     *
     * @return iterable<string>
     *
     * @throws StorageUnavailableException when the directory cannot be listed
     */
    public function keys(string $directory, bool $recursive = true): iterable
    {
        return DiskReads::files($this->disk, $directory, $recursive);
    }

    /**
     * Directories directly in the root of the thumbnails disk.
     *
     * @return iterable<string>
     *
     * @throws StorageUnavailableException when the root cannot be listed
     */
    public function directories(): iterable
    {
        return DiskReads::directories($this->disk);
    }
}
