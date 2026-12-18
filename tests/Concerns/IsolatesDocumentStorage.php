<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Storage;

/**
 * Files stored by a test never land in the document storage of the dev instance: every test gets a fresh fake of the
 * documents disk before the traits of the test class run (a trait or a test that fakes the disk again only empties
 * the empty fake).
 */
trait IsolatesDocumentStorage
{
    protected function setUpIsolatesDocumentStorage(): void
    {
        Storage::fake((string) config('contexico.documents.disk'));
    }
}
