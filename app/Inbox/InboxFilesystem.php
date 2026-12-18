<?php

namespace App\Inbox;

/**
 * File operations of the folder import. Paths always come from the configuration and internal names,
 * never from user input; symbolic links are never followed. Tests inject failures through this interface.
 */
interface InboxFilesystem
{
    /**
     * Entries directly in the directory, without following links.
     *
     * @return list<array{name: string, type: 'file'|'dir'|'link'|'other', size: int, mtime: int}>
     */
    public function entries(string $directory): array;

    /**
     * @return array{type: 'file'|'dir'|'link'|'other', size: int, mtime: int}|null
     */
    public function stat(string $path): ?array;

    public function realPath(string $path): ?string;

    public function isReadable(string $path): bool;

    public function isWritable(string $path): bool;

    public function device(string $path): ?int;

    public function makeDirectory(string $path): bool;

    /**
     * Atomic rename on one filesystem; false when it is not possible (other filesystem, permissions).
     */
    public function rename(string $from, string $to): bool;

    /**
     * Copies into a new file; never overwrites an existing target.
     */
    public function copy(string $from, string $to): bool;

    public function sha256(string $path): ?string;

    public function delete(string $path): bool;
}
