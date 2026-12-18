<?php

namespace App\Storage;

use Illuminate\Contracts\Filesystem\Filesystem;
use InvalidArgumentException;
use Throwable;

class FilesystemDocumentStorage implements DocumentStorage
{
    public function __construct(private readonly Filesystem $disk) {}

    public function put(string $key, string $sourcePath): void
    {
        $stream = null;

        try {
            $stream = fopen($sourcePath, 'rb');
            $written = is_resource($stream) && $this->disk->writeStream($key, $stream);
        } catch (Throwable $e) {
            throw new StorageUnavailableException(previous: $e);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $written) {
            throw new StorageUnavailableException;
        }
    }

    public function readStream(string $key)
    {
        try {
            $stream = $this->disk->readStream($key);
        } catch (Throwable $e) {
            throw DiskReads::failure($this->disk, $key, $e);
        }

        if (! is_resource($stream)) {
            throw DiskReads::failure($this->disk, $key);
        }

        return $stream;
    }

    public function delete(string $key): void
    {
        try {
            $this->disk->delete($key);
        } catch (Throwable $e) {
            throw new StorageUnavailableException(previous: $e);
        }
    }

    public function exists(string $key): bool
    {
        return DiskReads::exists($this->disk, $key);
    }

    public function size(string $key): ?int
    {
        return DiskReads::size($this->disk, $key);
    }

    public function lastModified(string $key): ?int
    {
        return DiskReads::lastModified($this->disk, $key);
    }

    public function keys(string $directory, bool $recursive = true): iterable
    {
        return DiskReads::files($this->disk, $directory, $recursive, self::QUARANTINE);
    }

    public function directories(): iterable
    {
        return DiskReads::directories($this->disk, self::QUARANTINE);
    }

    public function move(string $from, string $to): void
    {
        if ($this->exists($to)) {
            throw new InvalidArgumentException('The target of a move already exists.');
        }

        if (! $this->exists($from)) {
            throw DiskReads::failure($this->disk, $from);
        }

        try {
            $moved = $this->disk->move($from, $to);
        } catch (Throwable $e) {
            throw DiskReads::failure($this->disk, $from, $e);
        }

        if (! $moved) {
            throw DiskReads::failure($this->disk, $from);
        }
    }
}
