<?php

namespace Tests\Fakes;

use App\Storage\DocumentStorage;
use App\Storage\StorageUnavailableException;

class FailingDocumentStorage implements DocumentStorage
{
    public function put(string $key, string $sourcePath): void
    {
        throw new StorageUnavailableException;
    }

    public function readStream(string $key)
    {
        throw new StorageUnavailableException;
    }

    public function delete(string $key): void
    {
        throw new StorageUnavailableException;
    }

    public function exists(string $key): bool
    {
        throw new StorageUnavailableException;
    }

    public function size(string $key): ?int
    {
        throw new StorageUnavailableException;
    }

    public function lastModified(string $key): ?int
    {
        throw new StorageUnavailableException;
    }

    public function keys(string $directory, bool $recursive = true): iterable
    {
        throw new StorageUnavailableException;
    }

    public function directories(): iterable
    {
        throw new StorageUnavailableException;
    }

    public function move(string $from, string $to): void
    {
        throw new StorageUnavailableException;
    }
}
