<?php

namespace App\Storage;

use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Throwable;

/**
 * Reading and listing of a disk for the document and thumbnail storages (milestone 29, T2 and T3, verified on a local
 * disk in part 0). On a local disk exists() never throws and answers false for a file in an unreadable directory,
 * under an unreadable root or under a root that vanished, so after a failed read a file counts as missing only when it
 * does not exist, the root exists and can be listed, and its parent directory (when it exists) can be listed too. Any
 * other case, and any exception of these checks, is an outage. The text of the reason is never read (it depends on
 * the locale).
 */
final class DiskReads
{
    /**
     * StoredFileMissing for a missing file, otherwise StorageUnavailableException.
     */
    public static function failure(Filesystem $disk, string $key, ?Throwable $previous = null): StorageUnavailableException
    {
        return self::isMissing($disk, $key) ? new StoredFileMissing($previous) : new StorageUnavailableException($previous);
    }

    /**
     * @throws StorageUnavailableException
     */
    public static function exists(Filesystem $disk, string $key): bool
    {
        try {
            return $disk->exists($key);
        } catch (Throwable $e) {
            throw new StorageUnavailableException($e);
        }
    }

    /**
     * Size in bytes, null when the file is missing.
     *
     * @throws StorageUnavailableException
     */
    public static function size(Filesystem $disk, string $key): ?int
    {
        return self::metadata($disk, $key, fn () => $disk->size($key));
    }

    /**
     * Unix time of the last change, null when the file is missing.
     *
     * @throws StorageUnavailableException
     */
    public static function lastModified(Filesystem $disk, string $key): ?int
    {
        return self::metadata($disk, $key, fn () => $disk->lastModified($key));
    }

    /**
     * Files of one directory without those under $skip/; nothing for a missing directory.
     *
     * @return list<string>
     *
     * @throws StorageUnavailableException when the directory cannot be listed
     */
    public static function files(Filesystem $disk, string $directory, bool $recursive, ?string $skip = null): array
    {
        try {
            $files = $disk->files($directory, $recursive);
        } catch (Throwable $e) {
            throw new StorageUnavailableException($e);
        }

        return self::listed($files, fn (string $path) => $skip === null || ! str_starts_with($path, $skip.'/'));
    }

    /**
     * Directories directly in the root without $skip.
     *
     * @return list<string>
     *
     * @throws StorageUnavailableException when the root cannot be listed
     */
    public static function directories(Filesystem $disk, ?string $skip = null): array
    {
        try {
            $directories = $disk->directories('');
        } catch (Throwable $e) {
            throw new StorageUnavailableException($e);
        }

        return self::listed($directories, fn (string $path) => $path !== $skip);
    }

    /**
     * @param  Closure(): int  $read
     */
    private static function metadata(Filesystem $disk, string $key, Closure $read): ?int
    {
        try {
            return $read();
        } catch (Throwable $e) {
            $failure = self::failure($disk, $key, $e);

            if ($failure instanceof StoredFileMissing) {
                return null;
            }

            throw $failure;
        }
    }

    /**
     * @param  array<mixed>  $paths
     * @param  Closure(string): bool  $keep
     * @return list<string>
     */
    private static function listed(array $paths, Closure $keep): array
    {
        $listed = [];

        foreach ($paths as $path) {
            if (is_string($path) && $keep($path)) {
                $listed[] = $path;
            }
        }

        return $listed;
    }

    /**
     * The file does not exist while the root exists and can be listed and its existing parent can be listed too.
     */
    private static function isMissing(Filesystem $disk, string $key): bool
    {
        try {
            if ($disk->exists($key) || ! $disk->exists('')) {
                return false;
            }

            $disk->directories('');
            $parent = dirname($key);

            if ($parent !== '.' && $disk->exists($parent)) {
                $disk->files($parent);
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
