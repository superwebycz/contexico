<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class DocumentPagesTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function pages(): array
    {
        return [
            'list' => ['/documents', 'documentsPage'],
            'create' => ['/documents/create', 'documentForm'],
            'detail' => ['/documents/1', 'documentDetail'],
            'edit' => ['/documents/1/edit', 'documentForm'],
        ];
    }

    #[DataProvider('pages')]
    public function test_guest_is_redirected_to_login_without_content(string $uri, string $component): void
    {
        $this->get($uri)->assertRedirect('/login')->assertDontSee($component, false);
    }

    #[DataProvider('pages')]
    public function test_regular_user_gets_the_page_shell_that_loads_data_from_the_api(string $uri, string $component): void
    {
        $this->actingAs(User::factory()->create())->get($uri)->assertOk()->assertSee($component, false)->assertSee('dms.request', false);
    }

    public function test_page_shell_does_not_render_any_document_data_on_the_server(): void
    {
        $owner = User::factory()->create();
        $document = $this->makeDocument($owner, null, ['invoice_number' => 'TAJNE-CISLO']);
        $document->update(['name' => 'Tajný doklad']);

        foreach (["/documents/{$document->id}", "/documents/{$document->id}/edit", '/documents'] as $uri) {
            $this->actingAs(User::factory()->create())->get($uri)->assertOk()->assertDontSee('Tajný doklad')->assertDontSee('TAJNE-CISLO');
        }
    }

    public function test_pages_use_the_api_endpoints_of_the_milestone(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/documents')->assertSee("'/documents?'", false)->assertSee("'/document-types'", false)->assertSee("'/users'", false);
        $this->get('/documents/create')->assertSee("'/documents'", false)->assertSee("'/files'", false)->assertSee("'/currencies'", false)->assertSee('type="file" multiple', false);
        $this->get('/documents/5')->assertSee("'/files/'", false)->assertSee("'?version='", false)->assertSee("'DELETE'", false);
    }

    public function test_create_page_shows_upload_limits_from_configuration(): void
    {
        config(['contexico.documents.allowed_types' => ['pdf', 'png'], 'contexico.documents.max_file_size_kb' => 10240, 'contexico.documents.max_files' => 5]);

        $this->actingAs(User::factory()->create())->get('/documents/create')->assertSee('pdf, png')->assertSee('10 MB')->assertSee('5 příloh');
    }

    public function test_upload_helper_sends_multipart_with_csrf_token(): void
    {
        $this->actingAs(User::factory()->create())->get('/documents/create')
            ->assertSee('new FormData()', false)
            ->assertSee("delete headers['Content-Type']", false)
            ->assertSee('X-CSRF-TOKEN', false);
    }

    public function test_navigation_links_to_documents_and_has_no_placeholders_left(): void
    {
        $response = $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk();

        $response->assertSee('href="'.route('documents.index').'"', false);
        $response->assertSee('href="'.route('approvals.index').'"', false)->assertDontSee('soon = ', false)->assertSee('href="'.route('modules.index').'"', false);
    }

    public function test_dashboard_card_counts_real_documents_through_the_api(): void
    {
        $response = $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk();

        $response->assertSee('Dokumenty celkem')->assertSee("'/documents?per_page=1'", false)->assertSee('meta.total', false)->assertDontSee('1 284');
    }

    public function test_document_pages_have_no_hardcoded_czech_text_in_english(): void
    {
        app()->setLocale('en');
        $this->actingAs(User::factory()->create());

        foreach (['/documents', '/documents/create', '/documents/1', '/documents/1/edit'] as $uri) {
            $this->get($uri)->assertOk()->assertDontSee('Doklad')->assertDontSee('Přílohy')->assertDontSee('Nahrát');
        }
        $this->get('/documents/1')->assertSee('Attachments')->assertSee('Download');
    }

    public function test_unknown_document_pages_return_404(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (['/documents/abc', '/documents/1/delete', '/documents/1/files'] as $uri) {
            $this->get($uri)->assertNotFound();
        }
    }
}
