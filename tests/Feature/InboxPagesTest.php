<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InboxPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_require_login(): void
    {
        foreach (['/inbox', '/inbox/1', '/inbox/import'] as $uri) {
            $this->get($uri)->assertRedirect('/login');
        }
    }

    public function test_every_user_has_the_incoming_list_and_detail_pages(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/inbox')->assertOk()->assertSee('Příchozí')->assertSee("'/inbox?status='", false)->assertSee('x-text="item.original_name"', false);
        $this->actingAs($user)->get('/inbox/7')->assertOk()->assertSee('inboxItem(7)', false)->assertSee('Zatřídit do dokladu')->assertSee("'/inbox/' + id + '/convert'", false);
        $this->actingAs($user)->get('/inbox/abc')->assertNotFound();
    }

    public function test_the_filing_form_can_submit_for_approval_and_the_list_confirms_it(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/inbox/7')->assertOk()
            ->assertSeeInOrder(['>Zatřídit</button>', 'data-submit="1"', 'Zatřídit a odeslat ke schválení'], false)
            ->assertSee('Schvalovatele dokladu tím nevybíráte', false)
            ->assertSee('...(submit ? {submit: true} : {})', false);
        $this->actingAs($user)->get('/inbox?submitted=12')->assertOk()->assertSee('id="inbox-submitted"', false)->assertSee("get('submitted')", false)->assertSee(route('approvals.index'), false);
    }

    public function test_filing_form_uses_the_same_metadata_component_as_the_new_document_form(): void
    {
        $user = User::factory()->create();
        $component = (string) file_get_contents(resource_path('views/documents/_metadata-fields.blade.php'));

        foreach (['/inbox/7', '/documents/create'] as $uri) {
            $html = $this->actingAs($user)->get($uri)->assertOk()->getContent();
            $this->assertStringContainsString('function metadataEditor(t)', (string) $html, $uri);
            $this->assertStringContainsString('x-model="values[field.key]"', (string) $html, $uri);
            foreach (['text', 'number', 'date', 'amount', 'select', 'department_ref', 'user_ref'] as $type) {
                $this->assertStringContainsString("field.data_type === '$type'", (string) $html, "$uri lacks the $type field");
            }
        }
        $this->assertStringContainsString("@include('documents._metadata-fields')", (string) file_get_contents(resource_path('views/inbox/show.blade.php')));
        $this->assertStringContainsString("@include('documents._metadata-fields')", (string) file_get_contents(resource_path('views/documents/form.blade.php')));
        $this->assertStringContainsString('field.data_type', $component);
    }

    public function test_import_page_is_admin_only_and_the_admin_navigation_links_it(): void
    {
        $this->actingAs(User::factory()->create())->get('/inbox/import')->assertForbidden();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/inbox/import')->assertOk()->assertSee('Skenovat nyní')->assertSee("'/admin/inbox/status'", false);
        $this->actingAs($admin)->get('/dashboard')->assertSee(route('inbox.import'), false);
    }

    public function test_navigation_has_the_incoming_item_with_a_count_and_the_dashboard_has_a_real_card(): void
    {
        $html = (string) $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()->getContent();

        $this->assertStringContainsString('id="nav-inbox"', $html);
        $this->assertStringContainsString('inboxCount', $html);
        $this->assertStringContainsString('data-card="inbox-pending"', $html);
        $this->assertStringContainsString('Příchozí k zatřídění', $html);
        $this->assertStringNotContainsString("'/inbox?status=new&per_page=1'", $html, 'The count comes from /api/me, pages spend no extra throttled request.');
        $this->assertStringContainsString('me.meta.inbox_new', $html);
        $this->assertStringContainsString('@dms-me.window', $html);
    }

    public function test_user_content_is_rendered_only_as_text(): void
    {
        foreach (['index', 'show', 'import'] as $view) {
            $code = (string) file_get_contents(resource_path("views/inbox/$view.blade.php"));
            $this->assertStringNotContainsString('x-html', $code);
            $this->assertMatchesRegularExpression('/x-text="[^"]*original_name/', $code, $view);
        }
    }
}
