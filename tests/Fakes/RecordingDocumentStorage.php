<?php

namespace Tests\Fakes;

use App\Storage\DocumentStorage;
use App\Storage\StorageUnavailableException;

/**
 * Records every call. Alone it only records writes, deletes and moves (a read is an outage, a file never exists);
 * around another storage it records and passes every call on to it, so a test can assert what a service never does
 * (milestone 29: the archive check never writes, deletes or moves).
 */
class RecordingDocumentStorage implements DocumentStorage
{
    /** @var list<string> */
    public array $written = [];

    /** @var list<string> */
    public array $deleted = [];

    /** @var list<array{string, string}> */
    public array $moved = [];

    /** @var list<string> names of the called methods in order */
    public array $calls = [];

    public function __construct(private readonly ?DocumentStorage $inner = null) {}

    public function put(string $key, string $sourcePath): void
    {
        $this->calls[] = 'put';
        $this->written[] = $key;
        $this->inner?->put($key, $sourcePath);
    }

    public function readStream(string $key)
    {
        $this->calls[] = 'readStream';

        return $this->inner?->readStream($key) ?? throw new StorageUnavailableException;
    }

    public function delete(string $key): void
    {
        $this->calls[] = 'delete';
        $this->deleted[] = $key;
        $this->inner?->delete($key);
    }

    public function exists(string $key): bool
    {
        $this->calls[] = 'exists';

        return $this->inner?->exists($key) ?? false;
    }

    public function size(string $key): ?int
    {
        $this->calls[] = 'size';

        return $this->inner?->size($key);
    }

    public function lastModified(string $key): ?int
    {
        $this->calls[] = 'lastModified';

        return $this->inner?->lastModified($key);
    }

    public function keys(string $directory, bool $recursive = true): iterable
    {
        $this->calls[] = 'keys';

        return $this->inner?->keys($directory, $recursive) ?? [];
    }

    public function directories(): iterable
    {
        $this->calls[] = 'directories';

        return $this->inner?->directories() ?? [];
    }

    public function move(string $from, string $to): void
    {
        $this->calls[] = 'move';
        $this->moved[] = [$from, $to];
        $this->inner?->move($from, $to);
    }
}
