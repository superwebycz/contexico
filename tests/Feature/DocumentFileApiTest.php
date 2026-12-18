<?php

namespace Tests\Feature;

use App\Http\Requests\Api\UploadDocumentFileRequest;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\User;
use App\Storage\DocumentStorage;
use App\Storage\StorageUnavailableException;
use App\Storage\StoredFileMissing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Concerns\BuildsDocuments;
use Tests\Fakes\FailingDocumentStorage;
use Tests\Fakes\RecordingDocumentStorage;
use Tests\TestCase;

class DocumentFileApiTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $user;

    private Document $document;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        $this->document = $this->makeDocument($this->user);
    }

    private function onlyFile(): DocumentFile
    {
        return DocumentFile::query()->sole();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function allowedFiles(): array
    {
        return [
            'pdf' => ['sample.pdf', 'application/pdf'],
            'docx' => ['sample.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'xlsx' => ['sample.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'pptx' => ['package-slides.pptx', 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
            'odt' => ['package-text.odt', 'application/vnd.oasis.opendocument.text'],
            'ods' => ['package-sheet.ods', 'application/vnd.oasis.opendocument.spreadsheet'],
            'odp' => ['package-slides.odp', 'application/vnd.oasis.opendocument.presentation'],
            'png' => ['sample.png', 'image/png'],
            'jpg' => ['sample.jpg', 'image/jpeg'],
            'txt' => ['sample.txt', 'text/plain'],
        ];
    }

    #[DataProvider('allowedFiles')]
    public function test_upload_of_every_allowed_type_stores_file_with_server_side_metadata(string $fixture, string $mime): void
    {
        $content = (string) file_get_contents(self::fixture($fixture));

        $response = $this->postFile($this->document, self::upload($fixture, 'Příloha '.$fixture, 'application/x-anything'))->assertCreated();

        $response->assertExactJson(['data' => [
            'id' => $this->onlyFile()->id,
            'name' => 'Příloha '.$fixture,
            'size' => strlen($content),
            'mime_type' => $mime,
            'has_thumbnail' => false,
            'sha256' => hash('sha256', $content),
            'text_status' => 'pending',
            'text_method' => null,
            'error_code' => null,
            'has_text' => false,
            'content_truncated' => false,
            'created_at' => $this->onlyFile()->created_at?->toJSON(),
        ]]);
        $file = $this->onlyFile();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{2}\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $file->storage_key);
        $this->assertSame(substr($file->storage_key, 0, 2), substr($file->storage_key, 3, 2), 'The shard directory is the UUID prefix.');
        $this->assertSame($content, Storage::disk('documents')->get($file->storage_key));
        $this->assertSame($this->user->id, $file->uploaded_by);
    }

    public function test_jpeg_extension_is_accepted_as_jpg(): void
    {
        $this->postFile($this->document, self::upload('sample.jpg', 'photo.JPEG'))->assertCreated()->assertJsonPath('data.mime_type', 'image/jpeg');
    }

    public function test_file_with_fake_extension_is_rejected(): void
    {
        foreach ([['page.html', 'invoice.pdf'], ['sample.png', 'invoice.pdf'], ['plain.zip', 'report.docx'], ['program.exe', 'notes.txt'], ['image.svg', 'image.png']] as [$fixture, $name]) {
            $this->postFile($this->document, self::upload($fixture, $name))->assertUnprocessable()->assertJsonPath('errors.file.0', __('dms.validation.file_type_mismatch'));
        }

        $this->assertDatabaseCount('document_files', 0);
        $this->assertSame([], Storage::disk('documents')->allFiles());
    }

    public function test_spoofed_client_mime_type_is_ignored(): void
    {
        $this->postFile($this->document, self::upload('page.html', 'page.pdf', 'application/pdf'))->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postFile($this->document, self::upload('sample.pdf', 'doc.pdf', 'text/html'))->assertCreated()->assertJsonPath('data.mime_type', 'application/pdf');
    }

    public function test_types_outside_the_allowlist_are_rejected(): void
    {
        foreach ([['page.html', 'page.html'], ['image.svg', 'image.svg'], ['program.exe', 'program.exe'], ['plain.zip', 'archive.zip'], ['sample.txt', 'no-extension']] as [$fixture, $name]) {
            $this->postFile($this->document, self::upload($fixture, $name))->assertUnprocessable()->assertJsonPath('errors.file.0', __('dms.validation.file_type_not_allowed'));
        }
        $this->assertDatabaseCount('document_files', 0);
    }

    public function test_allowlist_comes_from_configuration(): void
    {
        config(['contexico.documents.allowed_types' => ['pdf', 'exe']]);

        $this->postFile($this->document, self::upload('sample.png'))->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postFile($this->document, self::upload('program.exe'))->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated();
    }

    public function test_empty_file_is_rejected(): void
    {
        $this->postFile($this->document, UploadedFile::fake()->createWithContent('empty.pdf', ''))->assertUnprocessable()->assertJsonPath('errors.file.0', __('dms.validation.file_empty'));
    }

    public function test_file_size_limit_comes_from_configuration_including_the_boundary(): void
    {
        config(['contexico.documents.max_file_size_kb' => 1]);

        $this->postFile($this->document, UploadedFile::fake()->createWithContent('exact.txt', str_repeat('a', 1024)))->assertCreated();
        $this->postFile($this->document, UploadedFile::fake()->createWithContent('big.txt', str_repeat('a', 1025)))->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('document_files', 1);
    }

    public function test_default_limits_match_the_specification(): void
    {
        $this->assertSame(20480, config('contexico.documents.max_file_size_kb'));
        $this->assertSame(20, config('contexico.documents.max_files'));
        $this->assertSame(20, config('contexico.documents.uploads_per_minute'));
        $this->assertSame(['pdf', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'png', 'jpg', 'txt'], config('contexico.documents.allowed_types'));
    }

    public function test_missing_or_non_file_input_is_rejected(): void
    {
        $this->postJson("/api/documents/{$this->document->id}/files", [])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson("/api/documents/{$this->document->id}/files", ['file' => 'not a file'])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson("/api/documents/{$this->document->id}/files", ['file' => ['x']])->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_path_traversal_in_name_is_neutralised_and_never_used_on_disk(): void
    {
        foreach (['../../../etc/passwd.txt', '..\\..\\windows\\evil.txt', '/var/www/public/x.txt'] as $i => $name) {
            $this->postFile($this->document, self::upload('sample.txt', $name))->assertCreated();
        }

        $this->assertSame(['passwd.txt', 'evil.txt', 'x.txt'], DocumentFile::orderBy('id')->pluck('original_name')->all());
        foreach (DocumentFile::all() as $file) {
            $this->assertStringNotContainsString('..', $file->storage_key);
            $this->assertStringNotContainsString($file->original_name, $file->storage_key);
        }
        $this->assertFileDoesNotExist(public_path('x.txt'));
    }

    public function test_null_byte_and_control_characters_are_removed_from_the_name(): void
    {
        $this->postFile($this->document, self::upload('sample.pdf', "evil\0.php\x01.pdf"))->assertCreated()->assertJsonPath('data.name', 'evil.php.pdf');
    }

    public function test_very_long_name_is_shortened_but_keeps_its_extension(): void
    {
        $this->postFile($this->document, self::upload('sample.pdf', str_repeat('ř', 400).'.pdf'))->assertCreated();

        $name = $this->onlyFile()->original_name;
        $this->assertSame(255, mb_strlen($name));
        $this->assertStringEndsWith('.pdf', $name);
    }

    public function test_attachment_count_limit_comes_from_configuration(): void
    {
        config(['contexico.documents.max_files' => 2]);

        $this->postFile($this->document, self::upload('sample.txt'))->assertCreated();
        $this->postFile($this->document, self::upload('sample.txt'))->assertCreated();
        $this->postFile($this->document, self::upload('sample.txt'))->assertUnprocessable()->assertJsonPath('errors.file.0', __('dms.validation.too_many_files'));

        DocumentFile::query()->first()?->forceFill(['removed_at' => now()])->save();
        $this->postFile($this->document, self::upload('sample.txt'))->assertCreated();
        $this->assertSame(2, $this->document->activeFiles()->count());
    }

    public function test_same_file_twice_gets_two_separate_storage_objects(): void
    {
        $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated();
        $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated();

        $first = DocumentFile::query()->orderBy('id')->firstOrFail();
        $second = DocumentFile::query()->orderByDesc('id')->firstOrFail();
        $this->assertNotSame($first->storage_key, $second->storage_key);
        $this->assertSame($first->sha256, $second->sha256);
        $this->assertCount(2, Storage::disk('documents')->allFiles());
    }

    public function test_download_returns_the_content_as_attachment_with_safe_headers(): void
    {
        $this->postFile($this->document, self::upload('sample.pdf', 'Faktura "leden" ř.pdf'))->assertCreated();
        $file = $this->onlyFile();

        $response = $this->get("/api/documents/{$this->document->id}/files/{$file->id}")->assertOk();

        $this->assertInstanceOf(StreamedResponse::class, $response->baseResponse);
        $this->assertSame((string) file_get_contents(self::fixture('sample.pdf')), $response->streamedContent());
        $response->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Length', (string) $file->size);
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment;', $disposition);
        $this->assertStringContainsString("filename*=utf-8''", $disposition);
        $this->assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_text_file_containing_html_is_still_served_as_plain_text_attachment(): void
    {
        $this->postFile($this->document, UploadedFile::fake()->createWithContent('notes.txt', "Poznámka: 5 < 6 a 7 > 3\n"))->assertCreated();

        $response = $this->get("/api/documents/{$this->document->id}/files/{$this->onlyFile()->id}")->assertOk();

        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_removed_attachment_cannot_be_downloaded_and_removal_is_logical(): void
    {
        $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated();
        $file = $this->onlyFile();

        $this->deleteJson("/api/documents/{$this->document->id}/files/{$file->id}")->assertNoContent();

        $this->assertNotNull($file->fresh()?->removed_at);
        Storage::disk('documents')->assertExists($file->storage_key);
        $this->get("/api/documents/{$this->document->id}/files/{$file->id}", ['Accept' => 'application/json'])->assertNotFound();
        $this->getJson("/api/documents/{$this->document->id}")->assertJsonCount(0, 'data.files');
    }

    public function test_removing_twice_returns_404_and_records_one_event(): void
    {
        $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated();
        $file = $this->onlyFile();

        $this->deleteJson("/api/documents/{$this->document->id}/files/{$file->id}")->assertNoContent();
        $this->deleteJson("/api/documents/{$this->document->id}/files/{$file->id}")->assertNotFound();

        $this->assertSame(1, DB::table('audit_events')->where('event', 'document.file_removed')->count());
    }

    public function test_attachment_can_be_removed_only_from_a_draft(): void
    {
        $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated();
        DB::table('documents')->where('id', $this->document->id)->update(['status' => 'archived']);

        $this->deleteJson("/api/documents/{$this->document->id}/files/{$this->onlyFile()->id}")->assertStatus(409);

        $this->assertNull($this->onlyFile()->removed_at);
    }

    public function test_uploaded_file_is_not_reachable_by_a_direct_url(): void
    {
        $this->postFile($this->document, self::upload('sample.txt'))->assertCreated();
        $key = $this->onlyFile()->storage_key;

        foreach (["/storage/$key", "/$key", "/documents/$key", "/storage/documents/$key", "/storage/app/documents/$key", '/storage/'.basename($key)] as $uri) {
            $this->get($uri)->assertNotFound();
        }
        $this->assertFileDoesNotExist(public_path('storage/'.$key));
        $this->assertFileDoesNotExist(public_path($key));
    }

    public function test_storage_outage_on_upload_returns_503_and_stores_nothing(): void
    {
        $this->app->instance(DocumentStorage::class, new FailingDocumentStorage);

        $this->postFile($this->document, self::upload('sample.pdf'))->assertStatus(503)->assertExactJson(['message' => 'File storage is unavailable.']);

        $this->assertDatabaseCount('document_files', 0);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_storage_outage_on_download_returns_503_without_audit_event(): void
    {
        $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated();
        $this->app->instance(DocumentStorage::class, new FailingDocumentStorage);

        $this->getJson("/api/documents/{$this->document->id}/files/{$this->onlyFile()->id}")->assertStatus(503);

        $this->assertSame(0, DB::table('audit_events')->where('event', 'document.file_downloaded')->count());
    }

    public function test_a_missing_stored_file_answers_410_with_its_code_and_head_without_body_audit_or_log(): void
    {
        Exceptions::fake();
        $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated();
        Storage::disk('documents')->delete($this->onlyFile()->storage_key);
        $uri = "/api/documents/{$this->document->id}/files/{$this->onlyFile()->id}";

        $head = $this->call('HEAD', $uri)->assertStatus(410);
        $this->assertSame('', $head->getContent(), 'HEAD has no body: the page decides by the status alone.');
        $this->getJson($uri)->assertStatus(410)->assertExactJson(['message' => 'The stored file is missing.', 'code' => 'file_missing']);
        $this->get($uri, ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'])->assertStatus(410)->assertJsonPath('code', 'file_missing');

        $this->assertSame(0, DB::table('audit_events')->where('event', 'document.file_downloaded')->count());
        Exceptions::assertNotReported(StoredFileMissing::class);
        Exceptions::assertNothingReported();
    }

    public function test_a_storage_outage_stays_503_and_is_reported_to_the_log(): void
    {
        Exceptions::fake();
        $this->postFile($this->document, self::upload('sample.pdf'))->assertCreated();
        $this->app->instance(DocumentStorage::class, new FailingDocumentStorage);
        $uri = "/api/documents/{$this->document->id}/files/{$this->onlyFile()->id}";

        $this->assertSame('', $this->call('HEAD', $uri)->assertStatus(503)->getContent());
        $this->getJson($uri)->assertStatus(503)->assertExactJson(['message' => 'File storage is unavailable.']);

        Exceptions::assertReported(StorageUnavailableException::class);
        Exceptions::assertNotReported(StoredFileMissing::class);
    }

    public function test_concurrent_upload_cannot_exceed_the_attachment_limit(): void
    {
        config(['contexico.documents.max_files' => 1]);
        $this->app->instance(DocumentStorage::class, $storage = new RecordingDocumentStorage);
        $this->app->afterResolving(UploadDocumentFileRequest::class, fn () => $this->document->files()->create([
            'original_name' => 'concurrent.pdf', 'storage_key' => 'cc/concurrent', 'sha256' => str_repeat('c', 64), 'size' => 1, 'mime_type' => 'application/pdf', 'uploaded_by' => $this->user->id,
        ]));

        $this->postFile($this->document, self::upload('sample.pdf'))->assertUnprocessable()->assertJsonPath('errors.file.0', __('dms.validation.too_many_files'));

        $this->assertSame(['concurrent.pdf'], $this->document->activeFiles()->pluck('original_name')->all());
        $this->assertSame($storage->written, $storage->deleted);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_stored_object_is_discarded_when_the_database_write_fails(): void
    {
        $this->app->instance(DocumentStorage::class, $storage = new RecordingDocumentStorage);
        DocumentFile::creating(fn () => throw new RuntimeException('database down'));

        $this->postFile($this->document, self::upload('sample.pdf'))->assertServerError();

        $this->assertCount(1, $storage->written);
        $this->assertSame($storage->written, $storage->deleted);
        $this->assertDatabaseCount('document_files', 0);
        $this->assertDatabaseCount('audit_events', 0);
    }
}
