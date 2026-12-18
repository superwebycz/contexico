<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DocumentUploadPageTest extends TestCase
{
    use RefreshDatabase;

    private function customLimits(): void
    {
        config(['contexico.documents.allowed_types' => ['pdf', 'jpg', 'png'], 'contexico.documents.max_file_size_kb' => 2048, 'contexico.documents.max_files' => 7]);
    }

    private function uploadBlock(string $page): string
    {
        $this->assertSame(1, preg_match('#<form class="upload".*?</form>#s', $page, $block), 'The detail has one upload form.');

        return $block[0] ?? '';
    }

    private function formBlock(string $page): string
    {
        $this->assertSame(1, preg_match('#<div class="upload".*?id="upload-live"#s', $page, $block), 'The form of a new document has one upload block.');

        return $block[0] ?? '';
    }

    private function uploadStatus(Document $document, string $name): int
    {
        return $this->postJson("/api/documents/{$document->id}/files", ['file' => UploadedFile::fake()->createWithContent($name, "Text of the attachment.\n")])->getStatusCode();
    }

    public function test_both_pages_render_with_the_translated_hint_of_scalar_limits(): void
    {
        $this->customLimits();
        $this->actingAs(User::factory()->create());

        foreach (['/documents/create', '/documents/1/edit', '/documents/1'] as $uri) {
            $this->get($uri)->assertOk()
                ->assertViewHas('limits', ['types' => 'pdf, png, jpg', 'size' => 2.0, 'count' => 7])
                ->assertSee('Povolené typy: pdf, png, jpg. Velikost nejvýše 2 MB, nejvýše 7 příloh.');
        }
    }

    public function test_both_pages_get_machine_limits_from_the_configuration(): void
    {
        $this->customLimits();
        $this->actingAs(User::factory()->create());

        foreach (['/documents/create', '/documents/1/edit', '/documents/1'] as $uri) {
            $this->get($uri)->assertOk()->assertViewHas('uploadLimits', ['extensions' => ['pdf', 'png', 'jpg', 'jpeg'], 'max_bytes' => 2048 * 1024, 'count' => 7]);
        }
    }

    public function test_jpeg_is_offered_only_when_jpg_is_allowed(): void
    {
        config(['contexico.documents.allowed_types' => ['pdf', 'txt']]);
        $this->actingAs(User::factory()->create());

        $response = $this->get('/documents/1')->assertOk()->assertViewHas('uploadLimits', fn (array $limits): bool => $limits['extensions'] === ['pdf', 'txt']);
        $this->assertStringContainsString('<input id="upload-files" type="file" multiple accept=".pdf,.txt"', $this->uploadBlock((string) $response->getContent()));
    }

    public function test_the_detail_holds_the_shared_block_that_the_tests_and_screens_rely_on(): void
    {
        $this->customLimits();
        $response = $this->actingAs(User::factory()->create())->get('/documents/1')->assertOk();
        $block = $this->uploadBlock((string) $response->getContent());

        $this->assertSame(1, preg_match('#<input id="upload-files" type="file" multiple accept="\.pdf,\.png,\.jpg,\.jpeg"[^>]*>#', $block, $input));
        $input = $input[0] ?? '';
        $this->assertStringNotContainsString('required', $input);
        $this->assertStringContainsString('@change="upPick($event)"', $input);
        $this->assertSame(1, substr_count($block, 'class="hint"'), 'form.upload .hint is read as one element.');
        $this->assertSame(1, substr_count($block, 'type="submit"'), 'form.upload has one submit button.');
        $this->assertStringContainsString('<button type="submit" :disabled="up.busy" x-text="up.busy ? ut.uploading : ut.upload"></button>', $block);
        $this->assertStringContainsString('<ul class="upload-list"', $block);
        $this->assertStringNotContainsString('<table', $block);
        $this->assertStringNotContainsString('<tr', $block);
        $this->assertStringContainsString('x-show="upEditable()"', $block);
        $this->assertSame(1, substr_count($block, 'aria-live="polite" x-text="up.announce"'));
        $this->assertStringContainsString('<div class="field-error" x-text="upFailure(item)"></div>', $block);

        $response->assertSee('function documentUpload(page)', false)
            ->assertSee('...documentUpload({', false)
            ->assertSee('@document-files-changed.window="reload()"', false)
            ->assertSee("'/files'", false)
            ->assertSee('Přetáhněte soubory sem nebo')
            ->assertSee('Vybrat soubory');
    }

    public function test_the_detail_in_english_names_the_block_in_english(): void
    {
        $response = $this->actingAs(User::factory()->create(['locale' => 'en']))->get('/documents/1')->assertOk();

        $response->assertSee('Drag files here or')->assertSee('Choose files')->assertSee('Remove from list')->assertSee('Retry')
            ->assertDontSee('Přetáhněte')->assertDontSee('Nahrát')->assertDontSee('Přílohy')->assertDontSee('Doklad');
    }

    public function test_the_form_of_a_new_document_holds_the_shared_block_confirmed_by_save(): void
    {
        $this->customLimits();
        $response = $this->actingAs(User::factory()->create())->get('/documents/create')->assertOk();
        $content = (string) $response->getContent();
        $block = $this->formBlock($content);

        $this->assertSame(1, preg_match('#<input id="document-files" type="file" multiple accept="\.pdf,\.png,\.jpg,\.jpeg"[^>]*>#', $block, $input));
        $this->assertStringContainsString('@change="upPick($event)"', $input[0] ?? '');
        $this->assertStringContainsString('x-show="upEditable() || up.items.length > 0"', $block);
        $this->assertStringNotContainsString('type="submit"', $block, 'The document is confirmed by Uložit of the form, the block has no own button.');
        $this->assertStringNotContainsString('upload-files', $content);
        $this->assertStringNotContainsString('<form class="upload"', $content);
        $this->assertSame(1, substr_count($block, 'class="hint"'));
        $this->assertStringContainsString('<ul class="upload-list"', $block);
        $this->assertStringContainsString('upInline()"><div class="field-error" x-text="upFailure(item)"></div>', $block);
        $this->assertSame(1, substr_count($content, 'dms.upload('), 'The form uploads only through the shared script (P-33).');
        $this->assertSame(1, substr_count($content, '<template x-for="message in uploadErrors"><div x-text="message"></div></template>'), 'One element per failed file in the message of the form.');

        $response->assertSee('function documentUpload(page)', false)
            ->assertSee('...documentUpload({', false)
            ->assertSee('editable: (vm) => !vm.id && !vm.savedId', false)
            ->assertSee('inline: (vm) => !vm.savedId', false)
            ->assertSee("'/files'", false)
            ->assertSee('Přetáhněte soubory sem nebo')
            ->assertSee('Povolené typy: pdf, png, jpg. Velikost nejvýše 2 MB, nejvýše 7 příloh.');
    }

    public function test_the_form_of_a_new_document_in_english_names_the_block_in_english(): void
    {
        $response = $this->actingAs(User::factory()->create(['locale' => 'en']))->get('/documents/create')->assertOk();

        $response->assertSee('Drag files here or')->assertSee('Choose files')->assertSee('Remove from list')->assertSee('Retry')
            ->assertDontSee('Přetáhněte')->assertDontSee('Nahrát')->assertDontSee('Přílohy')->assertDontSee('Doklad');
    }

    public function test_the_page_sends_attachments_through_one_helper_on_xml_http_request(): void
    {
        $content = (string) $this->actingAs(User::factory()->create())->get('/documents/1')->assertOk()->getContent();

        $this->assertSame(1, substr_count($content, 'dms.upload('), 'One call of the helper, in the shared script (P-33).');
        $this->assertSame(1, substr_count($content, 'new XMLHttpRequest()'));
        $this->assertSame(1, substr_count($content, 'new FormData()'));
        $this->assertSame(1, substr_count($content, "delete headers['Content-Type']"));
        $this->assertStringContainsString("xhr.getResponseHeader('Retry-After')", $content);
        $this->assertStringContainsString('xhr.onloadend = () => {', $content);
        $this->assertStringContainsString('resolve({ok: false, status: 0, data: null, retryAfter: null})', $content);
        $this->assertStringContainsString("if (xhr.status === 403 && data && data.code === 'password_change_required') window.location = this.passwordUrl;", $content, 'The upload treats a forced password change like dms.request.');
    }

    public function test_the_upload_limit_answers_429_with_retry_after_in_whole_seconds_and_lets_through_after_the_wait(): void
    {
        config(['contexico.documents.uploads_per_minute' => 2]);
        $user = User::factory()->create();
        $document = Document::factory()->ownedBy($user)->create();
        Sanctum::actingAs($user);

        $this->assertSame(201, $this->uploadStatus($document, 'first.txt'));
        $this->assertSame(201, $this->uploadStatus($document, 'second.txt'));
        $refused = $this->postJson("/api/documents/{$document->id}/files", ['file' => UploadedFile::fake()->createWithContent('third.txt', "Text of the attachment.\n")])
            ->assertTooManyRequests()->assertHeader('Retry-After');

        $wait = (string) $refused->headers->get('Retry-After');
        $this->assertMatchesRegularExpression('/^\d+$/', $wait);
        $this->assertGreaterThanOrEqual(1, (int) $wait);
        $this->assertLessThanOrEqual(60, (int) $wait);
        $this->assertSame('Too Many Attempts.', $refused->json('message'));
        $this->assertNull($refused->json('errors'));
        $this->assertSame(2, $document->files()->count());

        $this->travel((int) $wait + 1)->seconds();
        $this->assertSame(201, $this->uploadStatus($document, 'third.txt'));
        $this->assertSame(3, $document->files()->count());
    }

    public function test_the_upload_limit_counts_files_the_server_rejects_but_not_requests_refused_by_the_limit(): void
    {
        config(['contexico.documents.uploads_per_minute' => 2]);
        $user = User::factory()->create();
        $document = Document::factory()->ownedBy($user)->create();
        Sanctum::actingAs($user);
        $key = md5('uploads'.$user->getAuthIdentifier());

        $this->assertSame(422, $this->uploadStatus($document, 'program.exe'));
        $this->assertSame(1, RateLimiter::attempts($key), 'A file the server rejects counts toward the limit.');
        $this->assertSame(201, $this->uploadStatus($document, 'first.txt'));
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(429, $this->uploadStatus($document, 'second.txt'));
        }
        $this->assertSame(2, RateLimiter::attempts($key), 'A request refused by the limit does not count, so waiting for the limit does not extend it.');
        $this->assertSame(1, $document->files()->count());
    }

    public function test_the_twenty_first_upload_within_a_minute_answers_429_with_retry_after(): void
    {
        $this->assertSame(20, (int) config('contexico.documents.uploads_per_minute'));
        config(['contexico.documents.max_files' => 30]);
        $user = User::factory()->create();
        $document = Document::factory()->ownedBy($user)->create();
        Sanctum::actingAs($user);

        for ($i = 1; $i <= 20; $i++) {
            $this->assertSame(201, $this->uploadStatus($document, "file-{$i}.txt"));
        }
        $this->postJson("/api/documents/{$document->id}/files", ['file' => UploadedFile::fake()->createWithContent('file-21.txt', "Text of the attachment.\n")])
            ->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertSame(20, $document->files()->count());
    }
}
