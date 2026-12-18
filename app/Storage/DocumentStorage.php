<?php

namespace App\Storage;

use InvalidArgumentException;

interface DocumentStorage
{
    /**
     * Top-level directory of the quarantine of orphan files (milestone 29); keys() and directories() never list it.
     */
    public const QUARANTINE = '_quarantine';

    /**
     * @throws StorageUnavailableException
     */
    public function put(string $key, string $sourcePath): void;

    /**
     * @return resource
     *
     * @throws StorageUnavailableException
     */
    public function readStream(string $key);

    /**
     * @throws StorageUnavailableException
     */
    public function delete(string $key): void;

    /**
     * @throws StorageUnavailableException
     */
    public function exists(string $key): bool;

    /**
     * Size in bytes; null when the file is missing (milestone 29, T2).
     *
     * @throws StorageUnavailableException when the file cannot be reached for another reason
     */
    public function size(string $key): ?int;

    /**
     * Unix time of the last change; null when the file is missing.
     *
     * @throws StorageUnavailableException when the file cannot be reached for another reason
     */
    public function lastModified(string $key): ?int;

    /**
     * Keys of one directory ('' = the root), recursively by default, without the quarantine; never all keys of the
     * storage at once. A missing directory gives nothing; the caller tells a missing root apart by itself.
     *
     * @return iterable<string>
     *
     * @throws StorageUnavailableException when the directory cannot be listed
     */
    public function keys(string $directory, bool $recursive = true): iterable;

    /**
     * Directories directly in the root (the xx/ prefixes of the keys), without the quarantine.
     *
     * @return iterable<string>
     *
     * @throws StorageUnavailableException when the root cannot be listed
     */
    public function directories(): iterable;

    /**
     * Moves a file inside the storage (only for the quarantine); on a local disk a rename.
     *
     * @throws InvalidArgumentException when the target exists (a move never overwrites)
     * @throws StoredFileMissing when the source is gone while the storage works
     * @throws StorageUnavailableException
     */
    public function move(string $from, string $to): void;
}
