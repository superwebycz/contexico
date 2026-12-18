<?php

namespace Tests\Feature;

use App\Documents\Thumbnails;
use App\Extraction\FileTextProcessor;
use App\Extraction\ToolRunner;
use App\Jobs\ExtractFileText;
use App\Jobs\GenerateThumbnail;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\TestCase;

/**
 * Milestone 17, part F: first-page thumbnails rendered in the queue after the text of an attachment, kept on a private
 * disk and served only through routes that check the visibility of the document (P-23).
 */
class ThumbnailsTest extends TestCase
{
    use BuildsDocuments, BuildsFileTexts, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('thumbnails');
        $this->owner = User::factory()->create();
    }

    private function requireTool(string $binary): void
    {
        if (ToolRunner::resolve($binary) !== null) {
            return;
        }
        if (getenv('CONTEXICO_REQUIRE_BINARIES') === '1') {
            $this->fail("Missing tool $binary");
        }
        $this->markTestSkipped("Missing tool $binary");
    }

    private function fileWith(string $fixture, string $mime, string $name, ?Document $document = null): DocumentFile
    {
        return $this->storedFile($document ?? $this->makeDocument($this->owner), (string) file_get_contents(base_path('tests/Fixtures/extraction/'.$fixture)), $mime, $name);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function sizeOf(string $png): array
    {
        $size = getimagesizefromstring($png);
        $this->assertNotFalse($size);
        $this->assertSame('image/png', $size['mime']);

        return [$size[0], $size[1]];
    }

    #[Group('extraction-binaries')]
    public function test_a_pdf_gets_a_first_page_thumbnail_after_its_text_and_the_route_serves_it_privately(): void
    {
        $this->requireTool((string) config('contexico.extraction.pdftoppm'));
        $file = $this->fileWith('text.pdf', 'application/pdf', 'faktura.pdf');
        Bus::fake([GenerateThumbnail::class]);

        $this->fakeExtractor();
        (new ExtractFileText($file->id))->handle(app(FileTextProcessor::class));
        Bus::assertDispatched(GenerateThumbnail::class, fn (GenerateThumbnail $job) => $job->kind === GenerateThumbnail::FILE && $job->id === $file->id);

        (new GenerateThumbnail(GenerateThumbnail::FILE, $file->id))->handle(app(Thumbnails::class));
        $file->refresh();
        $this->assertSame('files/'.$file->id.'.png', $file->thumbnail);
        [$width, $height] = $this->sizeOf((string) Storage::disk('thumbnails')->get((string) $file->thumbnail));
        $this->assertSame(680, max($width, $height), 'The longer side is 680 px (A4 portrait: about 480 × 680, sharp on high-resolution screens).');

        Sanctum::actingAs($this->owner);
        foreach (["/api/documents/{$file->document_id}/thumbnail" => 'no-cache, private', "/api/documents/{$file->document_id}/files/{$file->id}/thumbnail" => 'max-age=300, private'] as $uri => $cache) {
            $response = $this->get($uri)->assertOk()->assertHeader('Content-Type', 'image/png');
            $this->assertSame($cache, $response->headers->get('Cache-Control'), 'The address of the document shows another image after the first attachment is removed, so it is never reused unchecked.');
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        }
        $this->getJson('/api/documents')->assertOk()->assertJsonPath('data.0.first_file.has_thumbnail', true)->assertJsonPath('data.0.first_file.mime_type', 'application/pdf');
        $this->getJson("/api/documents/{$file->document_id}")->assertOk()->assertJsonPath('data.files.0.has_thumbnail', true);
    }

    #[Group('extraction-binaries')]
    public function test_an_image_is_scaled_with_imagemagick_and_never_exceeds_the_box(): void
    {
        $this->requireTool((string) config('contexico.thumbnails.convert'));
        $file = $this->fileWith('scan.png', 'image/png', 'sken.png');

        $this->assertTrue(app(Thumbnails::class)->forFile($file));
        [$width, $height] = $this->sizeOf((string) Storage::disk('thumbnails')->get((string) $file->refresh()->thumbnail));
        $this->assertLessThanOrEqual(480, $width);
        $this->assertLessThanOrEqual(680, $height);
    }

    public function test_text_and_office_files_get_no_thumbnail_but_a_file_type_for_the_icon(): void
    {
        $text = $this->storedFile($this->makeDocument($this->owner), 'jen text', 'text/plain', 'poznamka.txt');
        $this->assertFalse(app(Thumbnails::class)->forFile($text));
        $this->assertNull($text->refresh()->thumbnail);
        Storage::disk('thumbnails')->assertDirectoryEmpty('/');

        Sanctum::actingAs($this->owner);
        $this->get("/api/documents/{$text->document_id}/thumbnail")->assertNotFound();
        $this->getJson('/api/documents')->assertOk()->assertJsonPath('data.0.first_file.has_thumbnail', false)->assertJsonPath('data.0.first_file.mime_type', 'text/plain');
    }

    public function test_a_document_the_user_may_not_see_answers_exactly_like_a_missing_one(): void
    {
        $invoice = DocumentType::factory()->create(['name' => 'Faktura']);
        $contract = DocumentType::factory()->create(['name' => 'Smlouva']);
        $referent = Role::query()->create(['name' => 'Referent', 'name_key' => 'referent']);
        $referent->documentTypes()->sync([$invoice->id]);
        $stranger = User::factory()->create(['role_id' => $referent->id]);
        $document = $this->makeDocument($this->owner, $contract);
        $file = $this->storedFile($document, 'x', 'application/pdf', 'smlouva.pdf');
        Storage::disk('thumbnails')->put('files/'.$file->id.'.png', (string) file_get_contents(public_path('favicon.ico')));
        $file->forceFill(['thumbnail' => 'files/'.$file->id.'.png'])->save();

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->get("/api/documents/{$document->id}/thumbnail")->assertOk();
        Sanctum::actingAs($this->owner);
        $this->get("/api/documents/{$document->id}/files/{$file->id}/thumbnail")->assertOk();

        Sanctum::actingAs($stranger);
        config(['app.debug' => false]);
        $hidden = $this->getJson("/api/documents/{$document->id}/thumbnail")->assertNotFound();
        $missing = $this->getJson('/api/documents/'.($document->id + 1000).'/thumbnail')->assertNotFound();
        $withoutId = fn ($response) => preg_replace('/\] \d+/', '] N', (string) $response->getContent());
        $this->assertSame($withoutId($missing), $withoutId($hidden), 'A foreign document looks like a missing one (the body only repeats the requested id).');
        $this->getJson("/api/documents/{$document->id}/files/{$file->id}/thumbnail")->assertNotFound();
        $other = $this->makeDocument($stranger, $invoice);
        $this->getJson("/api/documents/{$other->id}/files/{$file->id}/thumbnail")->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/documents/{$document->id}/thumbnail")->assertUnauthorized();
    }

    #[Group('extraction-binaries')]
    public function test_the_thumbnail_tools_run_with_a_memory_cap(): void
    {
        $this->requireTool((string) config('contexico.extraction.pdftoppm'));
        $this->requireTool('prlimit');
        $file = $this->fileWith('text.pdf', 'application/pdf', 'faktura.pdf');

        config(['contexico.thumbnails.memory_mb' => 1]);
        $this->assertFalse(app(Thumbnails::class)->forFile($file), 'Under a 1 MB cap the tool cannot even start: the cap is applied.');
        $this->assertNull($file->refresh()->thumbnail);

        config(['contexico.thumbnails.memory_mb' => 512]);
        $this->assertTrue(app(Thumbnails::class)->forFile($file), 'The default cap leaves room for an ordinary page.');
        $this->assertNotNull($file->refresh()->thumbnail);
    }

    public function test_the_thumbnail_tools_run_with_lower_priority_and_one_openmp_thread(): void
    {
        $this->requireTool('nice');
        $base = (int) trim((new ToolRunner(10))->run('nice', [])['stdout']);
        $directory = storage_path('framework/testing/thumbnail-tools-'.getmypid().'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($directory);
        $log = $directory.'/environment.log';
        $image = base_path('tests/Fixtures/files/sample.png');
        $tool = function (string $name, string $copy) use ($directory, $log, $image): string {
            file_put_contents($directory.'/'.$name, "#!/bin/sh\necho \"$name threads=\$OMP_THREAD_LIMIT nice=\$(nice)\" >> '$log'\n$copy '$image' \"\$output\"\n");
            chmod($directory.'/'.$name, 0755);

            return $directory.'/'.$name;
        };
        config([
            'contexico.extraction.pdftoppm' => $tool('pdftoppm', 'output="${10}.png"; cp'),
            'contexico.thumbnails.convert' => $tool('convert', 'for last; do :; done; output="${last#png:}"; cp'),
        ]);

        try {
            $this->assertSame([10, 1], [config('contexico.thumbnails.nice'), config('contexico.extraction.threads')], 'Constants without env (milestone 28, T7).');
            $this->assertTrue(app(Thumbnails::class)->forFile($this->fileWith('text.pdf', 'application/pdf', 'faktura.pdf')));
            $this->assertTrue(app(Thumbnails::class)->forFile($this->fileWith('scan.png', 'image/png', 'sken.png')));

            $nice = min(19, $base + 10);
            $this->assertSame(["pdftoppm threads=1 nice=$nice", "convert threads=1 nice=$nice"], explode("\n", trim((string) file_get_contents($log))), 'pdftoppm for PDF, convert (OpenMP) for images.');
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_a_failed_new_attempt_keeps_the_existing_thumbnail_unless_its_image_is_lost(): void
    {
        $file = $this->fileWith('text.pdf', 'application/pdf', 'faktura.pdf');
        Storage::disk('thumbnails')->put('files/'.$file->id.'.png', 'png');
        $file->forceFill(['thumbnail' => 'files/'.$file->id.'.png'])->save();
        config(['contexico.extraction.pdftoppm' => '/bin/false']);

        $this->assertFalse(app(Thumbnails::class)->forFile($file));
        $this->assertSame('files/'.$file->id.'.png', $file->refresh()->thumbnail);
        Storage::disk('thumbnails')->assertExists('files/'.$file->id.'.png');

        Storage::disk('thumbnails')->delete('files/'.$file->id.'.png');
        $this->assertFalse(app(Thumbnails::class)->forFile($file));
        $this->assertNull($file->refresh()->thumbnail, 'A lost image is not advertised any more.');
    }

    #[Group('extraction-binaries')]
    public function test_an_attachment_removed_while_its_thumbnail_renders_keeps_no_thumbnail(): void
    {
        $this->requireTool((string) config('contexico.extraction.pdftoppm'));
        $file = $this->fileWith('text.pdf', 'application/pdf', 'faktura.pdf');
        DocumentFile::query()->whereKey($file->id)->update(['removed_at' => now()]);

        $this->assertFalse(app(Thumbnails::class)->forFile($file), 'The model was loaded before the removal.');

        $this->assertNull($file->refresh()->thumbnail);
        Storage::disk('thumbnails')->assertMissing('files/'.$file->id.'.png');
    }

    public function test_tests_never_write_thumbnails_to_the_disk_of_the_dev_instance(): void
    {
        $this->assertFalse(str_starts_with(Storage::disk('thumbnails')->path(''), storage_path('app/thumbnails')), 'tests/TestCase fakes the disk for every test (a synchronous queue renders thumbnails).');
    }

    public function test_removing_the_attachment_deletes_its_thumbnail(): void
    {
        $document = $this->makeDocument($this->owner);
        $file = $this->storedFile($document, 'x', 'application/pdf', 'priloha.pdf');
        Storage::disk('thumbnails')->put('files/'.$file->id.'.png', 'png');
        $file->forceFill(['thumbnail' => 'files/'.$file->id.'.png'])->save();

        Sanctum::actingAs($this->owner);
        $this->deleteJson("/api/documents/{$document->id}/files/{$file->id}")->assertNoContent();

        Storage::disk('thumbnails')->assertMissing('files/'.$file->id.'.png');
        $this->assertNull($file->refresh()->thumbnail);
        $this->get("/api/documents/{$document->id}/files/{$file->id}/thumbnail")->assertNotFound();
    }

    public function test_a_failing_tool_leaves_no_thumbnail_and_no_error(): void
    {
        config(['contexico.extraction.pdftoppm' => '/bin/false', 'contexico.thumbnails.convert' => '/nonexistent/convert']);
        $pdf = $this->fileWith('text.pdf', 'application/pdf', 'faktura.pdf');
        $png = $this->fileWith('scan.png', 'image/png', 'sken.png');
        $broken = $this->storedFile($this->makeDocument($this->owner), 'not a pdf at all', 'application/pdf', 'rozbite.pdf');

        foreach ([$pdf, $png, $broken] as $file) {
            (new GenerateThumbnail(GenerateThumbnail::FILE, $file->id))->handle(app(Thumbnails::class));
            $this->assertNull($file->refresh()->thumbnail);
        }
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/documents')->assertOk()->assertJsonPath('data.0.first_file.has_thumbnail', false);
        $this->get('/documents')->assertOk();
    }

    public function test_switched_off_thumbnails_are_neither_rendered_nor_served(): void
    {
        $file = $this->storedFile($this->makeDocument($this->owner), 'x', 'application/pdf', 'priloha.pdf');
        Storage::disk('thumbnails')->put('files/'.$file->id.'.png', 'png');
        $file->forceFill(['thumbnail' => 'files/'.$file->id.'.png'])->save();
        config(['contexico.thumbnails.enabled' => false]);
        Bus::fake([GenerateThumbnail::class]);

        $this->fakeExtractor();
        (new ExtractFileText($file->id))->handle(app(FileTextProcessor::class));
        Bus::assertNotDispatched(GenerateThumbnail::class);
        Sanctum::actingAs($this->owner);
        $this->get("/api/documents/{$file->document_id}/thumbnail")->assertNotFound();
        $this->getJson('/api/documents')->assertOk()->assertJsonPath('data.0.first_file.has_thumbnail', false);
        $this->getJson("/api/documents/{$file->document_id}/files")->assertOk()->assertJsonPath('data.0.has_thumbnail', false);
        $this->assertSame(0, Artisan::call('contexico:thumbnails'));
        $this->assertStringContainsString('switched off', Artisan::output());
    }

    #[Group('extraction-binaries')]
    public function test_the_command_fills_missing_thumbnails_and_a_second_run_does_nothing(): void
    {
        $this->requireTool((string) config('contexico.extraction.pdftoppm'));
        $document = $this->makeDocument($this->owner);
        $first = $this->fileWith('text.pdf', 'application/pdf', 'a.pdf', $document);
        $second = $this->fileWith('text.pdf', 'application/pdf', 'b.pdf', $document);
        $this->storedFile($document, 'text', 'text/plain', 'c.txt');

        $this->assertSame(0, Artisan::call('contexico:thumbnails', ['--limit' => 1]));
        $this->assertStringContainsString('Thumbnails created: 1;', Artisan::output(), 'A trial run on one file.');
        $this->assertSame(0, Artisan::call('contexico:thumbnails', ['--missing' => true]));
        $this->assertStringContainsString('Thumbnails created: 1;', Artisan::output());
        $this->assertNotNull($first->refresh()->thumbnail);
        $this->assertNotNull($second->refresh()->thumbnail);
        $this->assertSame(0, Artisan::call('contexico:thumbnails'));
        $this->assertStringContainsString('Thumbnails created: 0;', Artisan::output(), 'Idempotent: nothing is left to do.');

        Storage::disk('thumbnails')->delete((string) $first->thumbnail);
        $this->assertSame(0, Artisan::call('contexico:thumbnails', ['--missing' => true]));
        $this->assertStringContainsString('Thumbnails created: 1;', Artisan::output(), 'An image lost from the disk counts as missing.');
        Storage::disk('thumbnails')->assertExists((string) $first->refresh()->thumbnail);
    }

    public function test_the_documents_list_does_not_query_per_document(): void
    {
        Sanctum::actingAs($this->owner);
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/documents?per_page=50')->assertOk();

            return count(DB::getQueryLog());
        };
        foreach (range(1, 3) as $i) {
            $this->storedFile($this->makeDocument($this->owner), 'x', 'application/pdf', "p$i.pdf");
        }
        $count();
        $few = $count();
        foreach (range(1, 47) as $i) {
            $this->storedFile($this->makeDocument($this->owner), 'x', 'application/pdf', "q$i.pdf");
        }
        $many = $count();

        $this->assertSame($few, $many, 'Fifty documents with their first file take as many queries as three (no N+1).');
        $this->assertCount(50, $this->getJson('/api/documents?per_page=50')->json('data'));
    }

    public function test_the_inbox_thumbnail_follows_the_inbox_visibility(): void
    {
        $assignee = User::factory()->create();
        $item = InboxItem::query()->forceCreate(['status' => 'new', 'original_name' => 'sken.pdf', 'source_name' => 'sken.pdf', 'source_fingerprint' => str_repeat('a', 64), 'assigned_to' => $assignee->id, 'mime_type' => 'application/pdf', 'thumbnail' => 'inbox/1.png']);
        Storage::disk('thumbnails')->put('inbox/1.png', 'png');

        Sanctum::actingAs($assignee);
        $this->get("/api/inbox/{$item->id}/thumbnail")->assertOk()->assertHeader('Content-Type', 'image/png');
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/inbox/{$item->id}/thumbnail")->assertNotFound();
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->get("/api/inbox/{$item->id}/thumbnail")->assertOk();
    }
}
