<?php

namespace Tests\Fakes;

use RuntimeException;

/**
 * A process killed while it stores a file: the write ends with an exception that is not an outage of the storage.
 */
class CrashingDocumentStorage extends FailingDocumentStorage
{
    public function put(string $key, string $sourcePath): void
    {
        throw new RuntimeException('killed between the move and the storage');
    }
}
