<?php

namespace Tests\Feature;

use App\Models\User;
use App\View\Icons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Milestone 17, part C: local Material icons, the grouped and collapsible side panel, the header with the avatar,
 * breadcrumbs and empty states.
 */
class NavigationAndIconsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_icon_sprite_is_local_attributed_and_covers_every_icon_the_templates_use(): void
    {
        $sprite = (string) file_get_contents(public_path(Icons::SPRITE));
        $this->assertStringContainsString('Material Icons by Google', $sprite);
        $this->assertStringContainsString('Apache License 2.0', $sprite);
        $this->assertStringNotContainsString('http-equiv', $sprite);
        $icons = Icons::all();
        $this->assertGreaterThanOrEqual(40, count($icons), 'Several dozen icons (spec C).');
        $this->assertSame($icons, array_values(array_unique($icons)));
        $this->assertSame([], array_values(array_diff(Icons::DOCUMENT_TYPE, $icons)), 'Every icon offered for a document type is in the sprite.');

        $used = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            preg_match_all('/<x-icon\s+name="([a-z_]+)"/', (string) file_get_contents((string) $file), $found);
            $used = [...$used, ...$found[1]];
        }
        $this->assertNotSame([], $used);
        $this->assertSame([], array_values(array_diff(array_unique($used), $icons)), 'Every <x-icon> name exists in the sprite.');
    }

    public function test_the_icon_component_is_hidden_from_screen_readers_unless_it_has_a_label(): void
    {
        $decorative = Blade::render('<x-icon name="search" class="big" />');
        $this->assertStringContainsString('class="icon big"', $decorative);
        $this->assertStringContainsString('aria-hidden="true"', $decorative);
        $this->assertStringContainsString('focusable="false"', $decorative);
        $this->assertStringContainsString('href="'.asset(Icons::SPRITE).'#search"', $decorative);

        $labelled = Blade::render('<x-icon name="delete" label="Smazat" />');
        $this->assertStringContainsString('role="img" aria-label="Smazat"', $labelled);
        $this->assertStringNotContainsString('aria-hidden', $labelled);
    }

    public function test_the_side_panel_keeps_every_item_and_address_in_named_groups(): void
    {
        $html = (string) $this->actingAs(User::factory()->admin()->create()->load('role'))->get('/dashboard')->assertOk()->getContent();
        $nav = substr($html, (int) strpos($html, '<nav class="sidebar"'), (int) strpos($html, '</nav>') - (int) strpos($html, '<nav class="sidebar"'));

        $this->assertStringNotContainsString('href="'.route('search.index').'"', $nav, 'The search lives in the Dokumenty list (milestone 24).');
        foreach (['dashboard', 'documents.index', 'counterparties.index', 'approvals.index', 'inbox.index', 'password.edit', 'document-types.index', 'departments.index', 'classification.index', 'users.index', 'roles.index', 'indexing.index', 'inbox.import', 'audit.index', 'modules.index', 'reports.index', 'system.index', 'settings.index'] as $route) {
            $this->assertStringContainsString('href="'.route($route).'"', $nav, "The side panel still links to $route.");
        }
        foreach (['Zpracování', 'Katalog', 'Lidé', 'Systém', 'Účet'] as $heading) {
            $this->assertStringContainsString('<div class="nav-heading">'.$heading.'</div>', $nav);
        }
        foreach (['id="nav-documents"', 'id="nav-counterparties"', 'id="nav-inbox"', 'id="nav-approvals"', 'id="nav-password"', 'id="nav-audit"', 'id="nav-users"', 'id="nav-roles"', 'id="nav-modules"', 'id="nav-reports"', 'id="nav-system"'] as $id) {
            $this->assertStringContainsString($id, $nav, 'Element ids used by tests and scenarios stay.');
        }
        $this->assertStringContainsString('aria-controls="nav-document-groups"', $nav, 'The Documents group can be folded.');
        $this->assertStringContainsString('class="nav-collapse" @click="nav.toggle()"', $nav, 'The panel collapses to icons.');
        $this->assertStringContainsString('x-text="inboxCount"', $nav);
        $this->assertStringContainsString('x-text="approvalsCount"', $nav);
        $this->assertSame(substr_count($nav, '<a '), substr_count($nav, '<svg class="icon"') - 2, 'Every link has an icon (plus the two buttons).');
        $this->assertMatchesRegularExpression('/<script nonce="[^"]+" src="[^"]*js\/navigation\.js"><\/script>/', $html);
        $this->assertStringContainsString("'/approvals/pending?per_page=1'", $html, 'The approvals count comes from the existing API.');
        $this->assertStringContainsString('if (!me.data.must_change_password) {', $html, 'A user with a temporary password may call only /api/me; the count would send the password page into a reload loop.');
        $this->assertStringContainsString('</use></svg><span class="nav-label"', $nav, 'Components print no whitespace, so link texts have no stray line breaks (scenario selectors compare them exactly).');
        $this->assertStringNotContainsString("</svg>\n<span class=\"nav-label\"", $nav);
    }

    public function test_the_header_shows_avatar_name_role_and_logout(): void
    {
        $html = (string) $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()->getContent();

        $this->assertStringContainsString('<span class="avatar" :data-accent="user && $dms.accent(user.name)" x-text="user && $dms.initials(user.name)" aria-hidden="true"></span>', $html);
        $this->assertStringContainsString('class="user-role" x-text="user && user.role ? user.role.name : \'\'"', $html);
        $this->assertStringContainsString('#exit_to_app"></use></svg>', $html);
        $this->assertStringContainsString('Odhlásit</a>', $html);
    }

    public function test_lists_and_search_have_empty_states_and_documents_have_breadcrumbs(): void
    {
        $user = User::factory()->create();
        $documents = $this->actingAs($user)->get('/documents')->assertOk();
        $documents->assertSee('<nav class="breadcrumb"', false)->assertSee('id="documents-empty"', false)->assertSee('Zatím nemáte žádné doklady.')->assertSee('Založit doklad');
        $this->actingAs(User::factory()->admin()->create()->load('role'))->get('/inbox')->assertOk()->assertSee('id="inbox-empty"', false)->assertSee('Žádné příchozí položky.');
        $this->actingAs($user)->get('/documents?q=nic')->assertOk()->assertSee('class="empty-state search-empty" id="documents-empty-search"', false)->assertSee('<p class="empty-title">Hledanému textu neodpovídá žádný doklad</p>', false);
        $this->actingAs($user)->get('/approvals')->assertOk()->assertSee('id="approvals-empty"', false);
        $this->actingAs($user)->get('/documents/1')->assertSee('<nav class="breadcrumb"', false)->assertSee('get crumbGroup()', false);
    }
}
