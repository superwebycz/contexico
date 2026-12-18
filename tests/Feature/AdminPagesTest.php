<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeparatesThemeQuery;
use Tests\TestCase;

class AdminPagesTest extends TestCase
{
    use RefreshDatabase, SeparatesThemeQuery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create()->load('role'));
    }

    public function test_dashboard_navigation_links_to_administration_pages(): void
    {
        $this->get('/dashboard')
            ->assertOk()
            ->assertSee(['Katalog', 'Lidé', 'Systém'])
            ->assertSee('href="'.route('document-types.index').'"', false)
            ->assertSee('href="'.route('departments.index').'"', false)
            ->assertSee('href="'.route('settings.index').'"', false);
    }

    public function test_navigation_shows_admin_links_only_to_admin_role_in_client(): void
    {
        $this->get('/dashboard')->assertSee('x-if="user && user.is_admin"', false);
    }

    public function test_document_types_list_page_uses_api_and_translations(): void
    {
        $this->get('/document-types')
            ->assertOk()
            ->assertSee('Typy dokumentů')
            ->assertSee('Nový typ dokumentu')
            ->assertSee("dms.request('GET', '/document-types')", false)
            ->assertSee("'/deactivate'", false)
            ->assertSee('Deaktivovat')
            ->assertDontSee('sessionStorage', false);
    }

    public function test_document_type_form_page_for_create_has_dynamic_field_editor(): void
    {
        $this->get('/document-types/create')
            ->assertOk()
            ->assertSee('Nový typ dokumentu')
            ->assertSee('documentTypeForm(null)', false)
            ->assertSee('Přidat pole')
            ->assertSee('Klíč pole')
            ->assertSee('Možnosti (jedna na řádek)')
            ->assertSee('Odebrat')
            ->assertSee('Nahoru')
            ->assertSee('Dolů')
            ->assertSee("dms.request('POST', '/document-types'", false);
    }

    public function test_document_type_form_lists_every_data_type(): void
    {
        $response = $this->get('/document-types/create');

        foreach (['text', 'number', 'date', 'amount', 'select', 'department_ref', 'user_ref'] as $type) {
            $response->assertSee('<option value="'.$type.'">', false);
        }
    }

    public function test_document_type_edit_page_passes_only_the_id_to_the_client(): void
    {
        $this->get('/document-types/42/edit')->assertOk()->assertSee('Úprava typu dokumentu')->assertSee('documentTypeForm(42)', false)->assertSee("'PUT'", false);
    }

    public function test_edit_page_with_non_numeric_id_returns_404(): void
    {
        $this->get('/document-types/abc/edit')->assertNotFound();
    }

    public function test_departments_page_uses_api_and_translations(): void
    {
        $this->get('/departments')
            ->assertOk()
            ->assertSee('Nové oddělení')
            ->assertSee("dms.request('GET', '/departments')", false)
            ->assertSee("'POST', '/departments'", false)
            ->assertSee("'PUT', '/departments/'", false)
            ->assertSee('Deaktivovat');
    }

    public function test_pages_do_not_query_the_database(): void
    {
        DB::enableQueryLog();
        DB::flushQueryLog();

        foreach (['/document-types', '/document-types/create', '/document-types/1/edit', '/departments'] as $uri) {
            $this->get($uri)->assertOk();
        }

        $this->assertSame([], self::queriesOtherThanTheme(), 'Admin pages must get data through the API only (P-1).');
        $this->assertSame(4, self::themeQueryCount(), 'The only exception: the layout reads the appearance theme and the default language in one query per page (milestones 17 and 21).');
    }

    public function test_pages_use_the_session_csrf_token_and_confirm_deactivation(): void
    {
        foreach (['/document-types', '/departments'] as $uri) {
            $this->get($uri)->assertSee('name="csrf-token"', false)->assertSee('confirm(', false);
        }
    }

    public function test_pages_follow_the_application_locale(): void
    {
        App::setLocale('en');

        $this->get('/departments')->assertSee('New department')->assertDontSee('Nové oddělení');
        $this->get('/document-types')->assertSee('Document types');
    }

    public function test_pages_do_not_leak_secrets(): void
    {
        foreach (['/document-types', '/document-types/create', '/departments'] as $uri) {
            $content = (string) $this->get($uri)->getContent();
            $this->assertStringNotContainsString((string) config('database.connections.mariadb.password'), $content);
            $this->assertStringNotContainsString((string) config('app.key'), $content);
        }
    }

    public function test_pages_do_not_accept_post(): void
    {
        $this->post('/document-types')->assertStatus(405);
        $this->post('/departments')->assertStatus(405);
    }
}
