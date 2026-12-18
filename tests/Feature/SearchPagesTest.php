<?php

namespace Tests\Feature;

use App\Enums\ExtractionError;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_and_indexing_pages_require_login(): void
    {
        $this->get('/search')->assertRedirect('/login');
        $this->get('/indexing')->assertRedirect('/login');
    }

    public function test_the_old_search_page_leads_to_the_list_with_what_it_read_from_its_address(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/search?q=smlouva+Netkraj&document_type_id=3&department_id=4&status=draft&literal=1&only_type=5&context_document=6&related_to=7&page=2&type_words=1&per_page=50&foo=bar')
            ->assertRedirect(route('documents.index').'?q=smlouva%20Netkraj&document_type_id=3&department_id=4&status=draft&literal=1&only_type=5&context_document=6&related_to=7&page=2');
        $this->actingAs($user)->get('/search')->assertRedirect(route('documents.index'));
        $this->actingAs($user)->get('/search?related_to=7')->assertRedirect(route('documents.index').'?related_to=7');
        $this->actingAs($user)->get('/search?q=%20&type_words=1')->assertRedirect(route('documents.index'));
    }

    public function test_the_list_searches_as_a_thin_client_of_the_api(): void
    {
        $response = $this->actingAs(User::factory()->create())->get('/documents?q=smlouva')->assertOk();

        $response->assertSee('id="topsearch-q"', false)->assertSee('maxlength="200"', false)->assertSee("'/documents?'", false)
            ->assertSee('Hledanému textu neodpovídá žádný doklad')->assertSee('href="'.route('documents.index').'"', false)
            ->assertDontSee("'/search?", false);
    }

    public function test_the_list_has_no_field_of_its_own_and_searches_from_the_header(): void
    {
        $html = (string) $this->actingAs(User::factory()->create())->get('/documents?q=smlouva')->assertOk()->getContent();

        foreach (['id="documents-q"', 'id="documents-search"', 'id="documents-search-submit"', 'id="documents-q-clear"', 'qInput'] as $removed) {
            $this->assertStringNotContainsString($removed, $html, 'Version 0.24.1: the list has no search field of its own, only the header has one.');
        }
        $this->assertSame(1, substr_count($html, 'type="search"'));
        $this->assertSame(1, substr_count($html, 'role="search"'));
        $this->assertStringContainsString('role="search" data-list-search x-data="listSearch"', $html);
        $this->assertStringContainsString('dms.register({listSearch});', $html);
        $this->assertStringContainsString('@submit="submit($event)" @dms-list-q.window="show($event.detail.q)"', $html);
        $this->assertStringContainsString("const search = new CustomEvent('dms-list-search', {detail: {q}, cancelable: true});", $html);
        $this->assertStringContainsString('x-model="text" autocomplete="off" spellcheck="false" :aria-describedby="applied !== \'\' ? \'documents-q-hint\' : null"', $html);
        $this->assertStringContainsString('id="topsearch-clear" x-show="text !== \'\' || applied !== \'\'"', $html);
        $this->assertStringContainsString('aria-label="'.__('dms.search.clear').'"', $html);
        $this->assertStringContainsString('<div x-data="documentsPage()" @dms-list-search.window="headerSearch($event)">', $html);
        $this->assertStringContainsString('headerSearch(event) { if (this.missing || this.problems.length) return; event.preventDefault(); this.searchText(event.detail.q); },', $html);
        $this->assertStringContainsString("showText() { window.dispatchEvent(new CustomEvent('dms-list-q', {detail: {q: this.q}})); },", $html);
        $this->assertStringContainsString('<input id="search-literal" type="checkbox"', $html);
        $this->assertStringContainsString('<p class="hint" id="documents-q-hint" x-show="q" x-cloak>', $html);
    }

    public function test_the_results_come_before_the_linked_blocks(): void
    {
        $html = (string) $this->actingAs(User::factory()->create())->get('/documents')->getContent();
        $positions = array_map(fn (string $needle) => strpos($html, $needle), ['id="documents-search-total"', '<table class="documents-table"', 'class="pager"', 'x-for="block in (q ? search.linked : [])"', 'id="search-through"']);

        $this->assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'Milestone 23, point 5: the count, the results, the pages, then Propojené s and Nalezeno přes souvislost.');
    }

    public function test_snippets_are_rendered_as_text_with_client_side_marks(): void
    {
        $html = (string) $this->actingAs(User::factory()->create())->get('/documents')->getContent();

        $this->assertStringContainsString('<mark x-show="fragment.match" x-text="fragment.text"></mark>', $html);
        $this->assertStringNotContainsString('x-html', $html, 'User content is never inserted as HTML.');
        $this->assertStringContainsString('x-text="item.name"', $html);
    }

    public function test_header_search_box_leads_to_the_list_on_every_page(): void
    {
        $user = User::factory()->create();

        foreach (['/dashboard', '/documents', '/approvals', '/documents/7'] as $uri) {
            $this->actingAs($user)->get($uri)->assertOk()
                ->assertSee('<form class="topsearch" action="'.route('documents.index').'" method="get" role="search"', false)->assertSee('name="q"', false)->assertSee('maxlength="200"', false);
        }
        foreach (['/dashboard', '/approvals', '/documents/7'] as $uri) {
            $this->actingAs($user)->get($uri)->assertOk()->assertDontSee('data-list-search', false)->assertDontSee('topsearch-clear', false)->assertDontSee('dms-list-search', false);
        }
        $this->actingAs($user)->get('/documents/7')->assertSee('<input type="hidden" name="context_document" value="7">', false);
        $this->actingAs($user)->get('/documents')->assertDontSee('name="context_document"', false);
    }

    public function test_indexing_page_is_for_admins_only(): void
    {
        $this->actingAs(User::factory()->create())->get('/indexing')->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())->get('/indexing')->assertOk()
            ->assertSee('Indexace')->assertSee('Zopakovat neúspěšné')->assertSee("'/admin/indexing'", false)
            ->assertSee('href="'.route('indexing.index').'" class="active"', false);
    }

    public function test_indexing_navigation_item_is_shown_only_inside_the_admin_block(): void
    {
        $html = (string) $this->actingAs(User::factory()->create())->get('/dashboard')->getContent();

        $adminBlock = (string) strstr($html, 'user && user.is_admin');
        $this->assertStringContainsString(route('indexing.index'), $adminBlock);
        $this->assertStringNotContainsString(route('indexing.index'), (string) strstr($html, 'user && user.is_admin', true));
    }

    public function test_document_detail_shows_the_text_column_and_reindex_action(): void
    {
        $this->actingAs(User::factory()->create())->get('/documents/1')->assertOk()
            ->assertSee('Znovu zpracovat')->assertSee('Bez rozpoznatelného textu')->assertSee('soubor je poškozený')->assertSee('data-text-status', false);
    }

    public function test_pages_follow_the_locale_and_have_no_untranslated_keys(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (['cs', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach (['/documents?q=nic', '/indexing', '/documents/1'] as $uri) {
                $html = (string) $this->actingAs($admin)->get($uri)->assertOk()->getContent();
                $this->assertDoesNotMatchRegularExpression('/["\']dms\.[a-z_]+\.[a-z_.]+["\']/', $html, "$uri ($locale)");
            }
        }

        app()->setLocale('en');
        $this->actingAs($admin)->get('/documents?q=nic')->assertSee('No document matches the search text')->assertDontSee('Hledanému textu neodpovídá žádný doklad');
    }

    public function test_translations_cover_every_status_and_error_code(): void
    {
        foreach (['cs', 'en'] as $locale) {
            foreach (['pending', 'processing', 'done', 'done_empty', 'failed', 'skipped', 'removed'] as $status) {
                $this->assertNotSame("dms.files.text_statuses.$status", __("dms.files.text_statuses.$status", [], $locale));
            }
            foreach (ExtractionError::cases() as $error) {
                $this->assertNotSame("dms.files.error_codes.{$error->value}", __("dms.files.error_codes.{$error->value}", [], $locale));
            }
        }
    }
}
