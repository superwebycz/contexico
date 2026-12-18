<?php

namespace Tests\Feature;

use App\Enums\ExtractionStatus;
use App\Extraction\FileTextProcessor;
use App\Jobs\ExtractFileText;
use App\Models\Department;
use App\Models\DocumentFile;
use App\Models\DocumentFileText;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\BuildsInbox;
use Tests\Concerns\CommitsFulltextData;
use Tests\Fakes\FakeTextExtractor;
use Tests\TestCase;

/**
 * Filing an incoming item starts the text extraction of milestone 5 and the document becomes searchable.
 */
class InboxFilingSearchTest extends TestCase
{
    use BuildsDocuments, BuildsFileTexts, BuildsInbox, CommitsFulltextData;

    public function test_filed_document_is_found_by_a_word_from_the_file_after_extraction(): void
    {
        $this->onlyOwnDocuments();
        Queue::fake();
        $this->fakeExtractor((new FakeTextExtractor)->returns('Kontrolní slovo: šafránovník'));
        $user = User::factory()->create();
        $item = $this->newItem('sken.pdf');
        $item->forceFill(['assigned_to' => $user->id])->save();
        Sanctum::actingAs($user);

        $documentId = (int) $this->postJson("/api/inbox/$item->id/convert", $this->documentPayload($this->makeType(), Department::factory()->create(), ['name' => 'Smlouva ze skeneru']))->assertCreated()->json('data.document_id');

        Queue::assertPushed(ExtractFileText::class);
        $file = DocumentFile::query()->where('document_id', $documentId)->sole();
        (new ExtractFileText($file->id))->handle($this->app->make(FileTextProcessor::class));
        $this->assertSame(ExtractionStatus::Done, DocumentFileText::query()->where('document_file_id', $file->id)->sole()->status);

        $this->getJson('/api/search?q=safranovnik')->assertOk()->assertJsonPath('data.0.id', $documentId);
        $this->getJson('/api/search?q=smlouva šafránovník')->assertOk()->assertJsonPath('meta.total', 1);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/search?q=safranovnik')->assertOk()->assertJsonPath('meta.total', 0);
    }
}
