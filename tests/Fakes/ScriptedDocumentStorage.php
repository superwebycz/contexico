<?php

namespace Tests\Fakes;

use App\Storage\DocumentStorage;
use App\Storage\StorageUnavailableException;
use Closure;

/**
 * Around another storage (milestone 29, the archive check and the quarantine): logs every call with its key or
 * directory in order, runs a hook before each call (a test changes the disk or the database right then), and fails
 * the listing of chosen directories like a directory that cannot be read. Everything else is passed on.
 */
class ScriptedDocumentStorage implements DocumentStorage
{
    /** @var list<string> "method:argument" of every call in order */
    public array $log = [];

    /** @var list<string> directories whose listing fails */
    public array $unlistable = [];

    /** @var (Closure(string, string): void)|null called with the method and its key or directory before the call */
    public ?Closure $before = null;

    /** @var list<string> keys whose stream breaks while it is read (handed out already closed) */
    public array $brokenStreams = [];

    public function __construct(private readonly DocumentStorage $inner) {}

    private function call(string $method, string $argument): void
    {
        $this->log[] = $method.':'.$argument;
        if ($this->before !== null) {
            ($this->before)($method, $argument);
        }
    }

    public function put(string $key, string $sourcePath): void
    {
        $this->call('put', $key);
        $this->inner->put($key, $sourcePath);
    }

    public function readStream(string $key)
    {
        $this->call('readStream', $key);
        $stream = $this->inner->readStream($key);
        if (in_array($key, $this->brokenStreams, true)) {
            fclose($stream);
        }

        return $stream;
    }

    public function delete(string $key): void
    {
        $this->call('delete', $key);
        $this->inner->delete($key);
    }

    public function exists(string $key): bool
    {
        $this->call('exists', $key);

        return $this->inner->exists($key);
    }

    public function size(string $key): ?int
    {
        $this->call('size', $key);

        return $this->inner->size($key);
    }

    public function lastModified(string $key): ?int
    {
        $this->call('lastModified', $key);

        return $this->inner->lastModified($key);
    }

    public function keys(string $directory, bool $recursive = true): iterable
    {
        $this->call('keys', $directory);
        if (in_array($directory, $this->unlistable, true)) {
            throw new StorageUnavailableException;
        }

        return $this->inner->keys($directory, $recursive);
    }

    public function directories(): iterable
    {
        $this->call('directories', '');

        return $this->inner->directories();
    }

    public function move(string $from, string $to): void
    {
        $this->call('move', $from);
        $this->inner->move($from, $to);
    }
}
