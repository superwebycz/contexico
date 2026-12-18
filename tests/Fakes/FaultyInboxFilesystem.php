<?php

namespace Tests\Fakes;

use App\Inbox\InboxFilesystem;
use App\Inbox\LocalInboxFilesystem;
use Closure;

/**
 * Real local filesystem with injectable failures for the import tests.
 */
class FaultyInboxFilesystem implements InboxFilesystem
{
    /**
     * Renames of a source fail like across filesystems; the rename of a verified copy inside the archive works.
     */
    public bool $renameFails = false;

    public bool $copyFails = false;

    public bool $partRenameFails = false;

    public bool $deleteFails = false;

    public bool $copyCorrupts = false;

    /**
     * Called before every operation with its name and first path; may throw to simulate a crash.
     *
     * @var (Closure(string, string): void)|null
     */
    public ?Closure $before = null;

    /**
     * A file with this name grows on every stat (it is still being written).
     */
    public ?string $growing = null;

    private int $grown = 0;

    /**
     * @var list<string>
     */
    public array $deleted = [];

    private readonly LocalInboxFilesystem $local;

    public function __construct()
    {
        $this->local = new LocalInboxFilesystem;
    }

    public function entries(string $directory): array
    {
        $this->hook('entries', $directory);

        return $this->local->entries($directory);
    }

    public function stat(string $path): ?array
    {
        $stat = $this->local->stat($path);

        if ($stat !== null && $this->growing !== null && basename($path) === $this->growing) {
            $stat['size'] += ++$this->grown;
        }

        return $stat;
    }

    public function realPath(string $path): ?string
    {
        return $this->local->realPath($path);
    }

    public function isReadable(string $path): bool
    {
        return $this->local->isReadable($path);
    }

    public function isWritable(string $path): bool
    {
        return $this->local->isWritable($path);
    }

    public function device(string $path): ?int
    {
        return $this->local->device($path);
    }

    public function makeDirectory(string $path): bool
    {
        return $this->local->makeDirectory($path);
    }

    public function rename(string $from, string $to): bool
    {
        $this->hook('rename', $from);

        $acrossFilesystems = $this->renameFails && ! str_ends_with($from, '.part');
        $verifiedCopy = $this->partRenameFails && str_ends_with($from, '.part');

        return ! $acrossFilesystems && ! $verifiedCopy && $this->local->rename($from, $to);
    }

    public function copy(string $from, string $to): bool
    {
        $this->hook('copy', $from);

        if ($this->copyFails || ! $this->local->copy($from, $to)) {
            return false;
        }

        if ($this->copyCorrupts) {
            file_put_contents($to, 'X', FILE_APPEND);
        }

        return true;
    }

    public function sha256(string $path): ?string
    {
        return $this->local->sha256($path);
    }

    public function delete(string $path): bool
    {
        $this->hook('delete', $path);

        if ($this->deleteFails && ! str_ends_with($path, '.part') && ! str_contains($path, '/_zpracovano/') && ! str_contains($path, '/_odmitnuto/')) {
            return false;
        }

        $this->deleted[] = $path;

        return $this->local->delete($path);
    }

    private function hook(string $operation, string $path): void
    {
        if ($this->before !== null) {
            ($this->before)($operation, $path);
        }
    }
}
