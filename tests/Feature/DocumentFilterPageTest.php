<?php

namespace Tests\Feature;

use App\Documents\DocumentListCriteria;
use App\Models\User;
use App\View\Icons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\TestCase;

/**
 * Milestone 26, part B1–B4: the Dokumenty page opens a personal filter from ?filter=ID, offers Uložit tento filtr,
 * shows the bar of the opened filter and the struck-out conditions of a filter that cannot run now. The page stays a
 * thin client over /api/document-filters and /api/documents; the names of filters only through x-text.
 */
class DocumentFilterPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_page_has_the_save_button_the_bar_the_struck_conditions_and_the_name_dialog(): void
    {
        $html = (string) $this->actingAs(User::factory()->create())->get('/documents')->assertOk()->getContent();

        foreach ([
            'id="documents-save-filter" x-show="!saved && canSave()"', 'id="saved-filter-bar"', 'id="saved-filter-name" x-text="saved ? saved.name : \'\'"',
            'id="saved-filter-changed" x-show="changed()"', 'id="saved-filter-update" x-show="canSave() && changed()"', 'id="saved-filter-save-as" x-show="canSave()"',
            'id="saved-filter-rename"', 'id="saved-filter-delete"', 'id="saved-filter-error"', 'id="saved-filter-note" role="status"', 'id="saved-filter-only-type" role="status"',
            'id="saved-filter-problems" x-show="problems.length > 0"', 'class="chip filter-chip struck-chip"', '<s x-text="problem.label"></s>', 'class="struck-note" role="alert" x-text="problem.message"',
            '@click="removeProblem(problem.key)"', '<dialog class="confirm-dialog related-dialog" id="filter-name-dialog"', 'id="filter-name" maxlength="60"',
            'id="filter-name-error" x-show="naming.error" x-text="naming.error"', 'id="filter-name-not-stored"', 'id="filter-name-pending"',
            'x-text="saved ? saved.name : (group ? group.name : t.title)"', 'x-show="group || saved"', 'x-text="saved ? saved.name : (group && group.name)"',
            'Uložit tento filtr', 'Uložit změny', 'Uložit jako nový', 'Přejmenovat', 'Smazat', 'neuložené změny', 'Tento filtr teď nejde použít',
            e(__('dms.document_filters.page.form_pending')), '#bookmark_add"></use></svg>',
        ] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringNotContainsString('x-html', $html, 'The name of a filter only through x-text.');
        $this->assertStringContainsString('<p class="visually-hidden" id="saved-filter-status" role="status" x-text="filterStatus"></p>', $html, 'Saved, renamed and deleted are announced politely.');
        $this->assertStringContainsString(':aria-describedby="\'filter-name-error filter-name-not-stored\' + (naming.mode !== \'rename\' && naming.pending ? \' filter-name-pending\' : \'\')"', $html, 'The hidden warning about the form never describes the name field.');
        $this->assertStringNotContainsString('aria-describedby="filter-name-error filter-name-not-stored filter-name-pending"', $html);
        $this->assertSame(3, substr_count($html, '&& !filterUnread()" x-cloak>'), 'No empty state while the opened filter could not be read.');
        $this->assertMatchesRegularExpression('/<p class="hint" id="search-context-needed"[^\n]*\n\s*<p class="hint" id="saved-filter-only-type"/', $html);
        $this->assertLessThan(strpos($html, '<form class="filters"'), strpos($html, 'id="saved-filter-problems"'), 'The struck-out conditions stand above the form.');
        $this->assertLessThan(strpos($html, 'id="filter-type"'), strpos($html, 'id="saved-filter-bar"'), 'The bar of the opened filter stands above the fields of the form.');
        $actions = substr($html, (int) strpos($html, '<div class="filter-actions">'), 1500);
        $this->assertStringContainsString('id="documents-save-filter"', $actions, 'Uložit tento filtr is in the row of the filter buttons.');

        $english = (string) $this->actingAs(User::factory()->create(['locale' => 'en']))->get('/documents')->assertOk()->getContent();
        foreach (['Save this filter', 'Save changes', 'Save as new', 'Rename', 'Delete', 'unsaved changes', 'This filter cannot be used now', e(__('dms.document_filters.page.form_pending', [], 'en'))] as $needle) {
            $this->assertStringContainsString($needle, $english);
        }
        foreach (['Uložit tento filtr', 'neuložené změny', 'Tento filtr teď nejde použít'] as $czech) {
            $this->assertStringNotContainsString($czech, $english);
        }
    }

    public function test_the_page_gives_its_scripts_the_texts_of_both_languages_under_the_same_keys(): void
    {
        $czech = __('dms.document_filters.page', [], 'cs');
        $english = __('dms.document_filters.page', [], 'en');
        $this->assertIsArray($czech);
        $this->assertIsArray($english);
        $keys = fn (array $texts): array => array_keys(Arr::dot($texts));
        $this->assertSame($keys($czech), $keys($english));
        $this->assertSame('Uložit tento filtr', $czech['save_this']);
        $this->assertSame('Save this filter', $english['save_this']);
        $this->assertSame('Uložený filtr už neexistuje.', $czech['missing']);
        $this->assertSame('Filtr mezitím zmizel. Uložte ho jako nový.', $czech['gone_save_new']);
        foreach (['missing', 'gone', 'gone_save_new', 'confirm_delete', 'not_stored', 'only_type_missed', 'remove_problem', 'load_failed', 'status_saved', 'status_renamed', 'status_deleted'] as $key) {
            $this->assertNotSame('', $english[$key]);
        }

        $view = (string) file_get_contents(resource_path('views/documents/index.blade.php'));
        $this->assertStringContainsString("'saved' => __('dms.document_filters.page')", $view);
        $this->assertSame(1, substr_count($view, 'dms.confirm('), 'Smazat asks through the dialog of the application (P-25), the only confirmation of the list.');
        $this->assertStringContainsString("dms.confirm(t.saved.confirm_delete.replace(':name', () => saved.name), 'danger')", $view);
        foreach (['$dms.fill(t.saved.remove_problem, \'name\', problem.label)', ".replace(':type', () => type.name)", ".replace(':conditions', () =>"] as $needle) {
            $this->assertStringContainsString($needle, $view, 'Names are put into texts by a function, so "$&" in a name stays text.');
        }
        $this->assertStringContainsString("fill: (text, name, value) => text.replace(':' + name, () => value),", (string) file_get_contents(resource_path('views/layouts/base.blade.php')), '$dms.fill puts the name in by a function too.');
        $this->assertStringContainsString('const fill = (text, values) => text.replace(/:([a-z_]+)/g, (match, key) =>', $view, 'Values of chips go in through a function too, in one pass.');
        foreach ([".replace(':field', name)", ".replace(':value', ops.", ".replace(':value', show(", ".replace(':value', value)", ".replace(':currency', ops."] as $needle) {
            $this->assertStringNotContainsString($needle, $view);
        }
    }

    public function test_the_keys_the_page_never_saves_are_the_keys_of_the_criteria_layer(): void
    {
        $view = (string) file_get_contents(resource_path('views/documents/index.blade.php'));
        $this->assertSame(1, preg_match("/const NOT_STORED = \[([^\]]*)\];/", $view, $found));
        preg_match_all("/'([a-z_]+)'/", $found[1] ?? '', $keys);
        $this->assertSame(DocumentListCriteria::NOT_STORED, $keys[1], 'T9: the page leaves out exactly the keys a personal filter never keeps.');
    }

    public function test_the_page_opens_a_filter_before_the_list_and_keeps_filter_in_the_address(): void
    {
        $view = (string) file_get_contents(resource_path('views/documents/index.blade.php'));
        $init = substr($view, (int) strpos($view, 'async init() {'), (int) strpos($view, 'apply() {') - (int) strpos($view, 'async init() {'));
        $this->assertLessThan(strpos($init, 'await this.load()'), strpos($init, 'await this.fetchSaved()'), 'B1: the stored filter is read before the list runs.');
        $this->assertStringContainsString("if (!conditions && found === 'failed') { this.loading = false;", $init, 'T9: a filter that cannot be read leaves the list unrun.');
        $this->assertSame(4, substr_count($init, 'this.showFilter(); return;'), 'Every early exit of init() tells the menu which filter the title shows.');
        $this->assertStringContainsString("dms.request('GET', '/document-filters/' + this.filterId)", $view);
        $this->assertStringContainsString("else if (key === 'filter') filter.push(value);", $view, 'filter is a key of the page now, not an unknown one.');
        $this->assertStringContainsString("const filterOf = (values) => values.length === 1 ? digits(values[0]).replace(/^0+/, '') : '';", $view, 'T9: digits only; a doubled value is dropped.');
        $this->assertStringContainsString("...filter.map(id => ['filter', id]), ...current.unknown]", $view, 'filter is written after the conditions and before unknown keys.');
        $this->assertStringContainsString('if (this.problems.length) { this.loading = false; return; }', $view, 'T9: no list while a struck-out condition is left.');
        $this->assertStringContainsString('headerSearch(event) { if (this.missing || this.problems.length) return;', $view);
        $this->assertStringNotContainsString("'/document-groups/' + problem", $view);
        $this->assertStringNotContainsString("'/counterparties/' + problem", $view);
    }

    public function test_the_sprite_has_bookmark_add_and_every_icon_of_the_list_page(): void
    {
        $this->assertContains('bookmark_add', Icons::all());
        $sprite = (string) file_get_contents(public_path(Icons::SPRITE));
        $this->assertMatchesRegularExpression('/<symbol id="bookmark_add" viewBox="0 0 512 512"><path transform="matrix\(1 0 0 -1 0 512\)" d="M[0-9 .MLQZ]+"\/><\/symbol>/', $sprite);
        $view = (string) file_get_contents(resource_path('views/documents/index.blade.php'));
        preg_match_all('/<x-icon\s+name="([a-z_]+)"/', $view, $components);
        $this->assertContains('bookmark_add', $components[1]);
        $this->assertSame([], array_values(array_diff(array_unique($components[1]), Icons::all())));
    }
}
