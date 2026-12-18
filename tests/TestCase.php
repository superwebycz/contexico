<?php

namespace Tests;

use App\Models\Role;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\GuardsMailboxClient;
use Tests\Concerns\IsolatesDocumentStorage;
use Tests\Concerns\IsolatesServicesStatus;

abstract class TestCase extends BaseTestCase
{
    use GuardsMailboxClient, IsolatesDocumentStorage, IsolatesServicesStatus;

    /**
     * Thumbnails rendered by a test (a synchronous queue runs the job) never land on the disk of the dev instance.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('thumbnails');
    }

    /**
     * The visibility of milestones 3–8 for every role except Správce: users see only the documents they created
     * or approve (the role permission to see all documents of its types switched off).
     */
    protected function onlyOwnDocuments(): void
    {
        Role::query()->where('is_admin', false)->update(['sees_all_documents' => false]);
    }
}
