<?php

namespace Tests\Feature;

use App\Documents\DocumentFilterLibrary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Js;
use Tests\TestCase;

/**
 * Milestone 26, part B5–B6: the block Moje filtry in the menu under Dokumenty (links only, in the stored order, the
 * names only through x-text) and the dialog Spravovat filtry of the Dokumenty page (↑ ↓, one reorder, Zrušit).
 */
class DocumentFilterMenuTest extends TestCase
{
    use RefreshDatabase;

    private function nav(string $html): string
    {
        $start = (int) strpos($html, '<nav class="sidebar"');

        return substr($html, $start, (int) strpos($html, '</nav>', $start) - $start);
    }

    public function test_the_menu_lists_the_own_filters_after_the_groups_in_the_foldable_part_as_links_only(): void
    {
        $user = User::factory()->create();
        app(DocumentFilterLibrary::class)->create($user, 'Koncepty nikoho jiného', ['status' => 'draft'], null);
        $html = (string) $this->actingAs($user)->get('/documents')->assertOk()->getContent();
        $nav = $this->nav($html);

        $groups = (int) strpos($nav, '<div id="nav-document-groups" x-show="nav.documentsOpen && !nav.collapsed">');
        $block = (int) strpos($nav, '<div class="nav-filters" id="nav-document-filters"');
        $this->assertGreaterThan(0, $groups);
        $this->assertGreaterThan(strpos($nav, 'x-for="group in navGroups()"'), $block, 'Moje filtry come after the groups.');
        $this->assertLessThan(strpos($nav, '<div class="nav-section">', $groups), $block, 'The block is in the same foldable part as the groups.');
        $part = substr($nav, $block, (int) strpos($nav, '</div>', (int) strpos($nav, '</template>', $block)) - $block);
        foreach ([
            'role="group" aria-labelledby="nav-document-filters-title" x-show="myFilters.length > 0"',
            '<div class="nav-subheading" id="nav-document-filters-title">Moje filtry</div>',
            '<template x-for="filter in myFilters" :key="filter.id">',
            '<a class="sub" :href="filterUrl(filter)" :data-filter="filter.id" :title="filter.name" :class="{active: filterActive(filter)}" :aria-current="filterActive(filter) ? \'page\' : null">',
            '#filter_list"></use></svg><span class="nav-label" x-text="filter.name"></span></a>',
        ] as $needle) {
            $this->assertStringContainsString($needle, $part);
        }
        $this->assertSame(1, substr_count($part, '<a '), 'Only links, one per filter (decision 6).');
        $this->assertStringNotContainsString('count', $part, 'No counts of documents in the menu (decision 5).');
        $this->assertStringNotContainsString('warning', $part, 'No marks of problems in the menu (refinement 8).');
        $this->assertStringNotContainsString('Koncepty nikoho jiného', $html, 'The names come from /api/me and are shown only through x-text.');

        $this->assertStringContainsString('filterUrl(filter) { return '.Js::from(route('documents.index')).' + \'?filter=\' + encodeURIComponent(filter.id); }', $html);
        $this->assertStringContainsString('this.myFilters = me.meta && Array.isArray(me.meta.document_filters) ? me.meta.document_filters : [];', $html, 'The list comes from meta.document_filters of /api/me.');
        $this->assertStringContainsString('@dms-list-filter.window="listFilter($event.detail)" @dms-document-filters.window="filtersChanged($event.detail)"', $html, 'The menu follows the open filter and every change of the list without a reload.');
        $this->assertStringContainsString('x-show="(navGroups().length > 0 || myFilters.length > 0) && !nav.collapsed"', $nav, 'The arrow of the section shows with groups or filters.');
        $this->assertStringContainsString(':aria-label="toggleLabel()"', $nav);
        $this->assertStringContainsString('id="nav-documents" :class="{active: true && !subActive()}"', $nav, 'Dokumenty only when no other highlighted link is visible.');
        $this->assertStringContainsString(':class="{active: groupActive(group)}"', $nav);
        $this->assertStringNotContainsString('x-html', $html);
    }

    public function test_only_one_link_of_the_documents_is_highlighted_by_the_rules_of_refinement_7(): void
    {
        $html = (string) $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()->getContent();
        $layout = substr($html, (int) strpos($html, 'filterUrl(filter)'), (int) strpos($html, 'async init()') - (int) strpos($html, 'filterUrl(filter)'));

        foreach ([
            'groupActive(group) { return false && !this.activeFilter && this.activeGroup === String(group.id); }',
            'filterActive(filter) { return false && this.activeFilter === String(filter.id); }',
            'if (!this.nav.documentsOpen || this.nav.collapsed) return false;',
            'if (this.activeFilter) return this.myFilters.some((filter) => String(filter.id) === this.activeFilter);',
            "return this.activeGroup !== '' && this.navGroups().some((group) => String(group.id) === this.activeGroup);",
            "this.activeFilter = detail && detail.filter ? String(detail.filter) : '';",
            "this.activeGroup = detail && detail.group ? String(detail.group) : '';",
            'if (Array.isArray(detail.filters)) { this.myFilters = detail.filters.map',
            "if (detail.action === 'deleted') this.myFilters = this.myFilters.filter((filter) => filter.id !== changed.id);",
            "else if (detail.action === 'created') this.myFilters = [...this.myFilters.filter((filter) => filter.id !== changed.id), {id: changed.id, name: changed.name}];",
        ] as $needle) {
            $this->assertStringContainsString($needle, $layout);
        }
        $this->assertStringContainsString('id="nav-documents" :class="{active: false && !subActive()}"', $this->nav($html), 'Outside the documents nothing under Dokumenty is highlighted.');
        $this->assertStringContainsString("myFilters: [], activeFilter: ((values) => values.length === 1 ? values[0].replace(/\\D/g, '').replace(/^0+/, '') : '')(new URLSearchParams(window.location.search).getAll('filter')),", $html, 'Like the page: digits only, a doubled filter is none.');
    }

    public function test_the_texts_of_the_menu_are_in_both_languages_under_the_same_keys(): void
    {
        $keys = ['my_filters', 'show_filters', 'hide_filters', 'show_groups_filters', 'hide_groups_filters'];
        foreach ($keys as $key) {
            $this->assertNotSame('dms.nav.'.$key, __('dms.nav.'.$key, [], 'cs'));
            $this->assertNotSame('dms.nav.'.$key, __('dms.nav.'.$key, [], 'en'));
        }
        $this->assertSame('Moje filtry', __('dms.nav.my_filters', [], 'cs'));
        $this->assertSame('My filters', __('dms.nav.my_filters', [], 'en'));

        $english = (string) $this->actingAs(User::factory()->create(['locale' => 'en']))->get('/documents')->assertOk()->getContent();
        $this->assertStringContainsString('<div class="nav-subheading" id="nav-document-filters-title">My filters</div>', $english);
        foreach (['hide', 'show'] as $state) {
            $labels = ['groups' => __("dms.nav.{$state}_groups", [], 'en'), 'filters' => __("dms.nav.{$state}_filters", [], 'en'), 'both' => __("dms.nav.{$state}_groups_filters", [], 'en')];
            $this->assertStringContainsString((string) Js::from($labels), $english, 'The arrow of the section names what it folds: groups, My filters or both.');
        }
        $this->assertSame('Show document groups and My filters', __('dms.nav.show_groups_filters', [], 'en'));
        $this->assertStringNotContainsString('Moje filtry', $english);
    }

    public function test_the_list_page_has_the_manage_button_next_to_the_view_switch_and_the_dialog(): void
    {
        $html = (string) $this->actingAs(User::factory()->create())->get('/documents')->assertOk()->getContent();
        $toolbar = substr($html, (int) strpos($html, '<span class="toolbar-actions">'), 1500);
        $this->assertStringContainsString('id="documents-manage-filters" x-show="myFilters.length >= 2" x-cloak aria-haspopup="dialog" @click="openManage()"', $toolbar, 'From two own filters on, opened filter or not.');
        $this->assertLessThan(strpos($toolbar, 'class="view-toggle"'), strpos($toolbar, 'id="documents-manage-filters"'), 'Next to the view switch.');
        $this->assertStringContainsString('Spravovat filtry</button>', $toolbar);

        $dialog = substr($html, (int) strpos($html, '<dialog class="confirm-dialog related-dialog" id="filters-manage-dialog"'), (int) strpos($html, '</dialog>', (int) strpos($html, 'id="filters-manage-dialog"')) - (int) strpos($html, '<dialog class="confirm-dialog related-dialog" id="filters-manage-dialog"'));
        foreach ([
            'x-ref="manageDialog" aria-labelledby="filters-manage-title" aria-describedby="filters-manage-hint" @close="focusOn(\'documents-title\')"',
            '<form method="dialog" @submit.prevent="saveOrder()">',
            '<ol class="manage-filters" id="filters-manage-list" role="list" aria-label="Moje filtry v pořadí menu" x-show="manage.items.length > 0">',
            '<li class="manage-filter" role="listitem" :data-filter="filter.id">',
            '<template x-for="(filter, index) in manage.items" :key="filter.id">',
            '<span class="manage-filter-name" x-text="filter.name"></span>',
            'class="icon-button manage-up" :disabled="index === 0 || manage.busy || manage.loading" :aria-label="manageLabel(\'up\', filter)"',
            'class="icon-button manage-down" :disabled="index === manage.items.length - 1 || manage.busy || manage.loading" :aria-label="manageLabel(\'down\', filter)"',
            '#arrow_upward"></use></svg></button>', '#arrow_downward"></use></svg></button>',
            '<p class="visually-hidden" id="filters-manage-status" role="status" x-text="manage.status"></p>',
            '<div class="field-error" role="alert" id="filters-manage-error" x-show="manage.error" x-text="manage.error" x-cloak></div>',
            'id="filters-manage-save" :disabled="manage.busy || manage.loading || manage.items.length < 2"', 'Uložit pořadí</button>',
            '<button type="button" class="secondary" id="filters-manage-cancel" @click="$refs.manageDialog.close()">Zrušit</button>',
        ] as $needle) {
            $this->assertStringContainsString($needle, $dialog);
        }
        $this->assertStringContainsString('focusOn(id) { this.moveFocus(() => document.getElementById(id)); },', $html, 'Closing the dialog returns the focus to the title.');
        $this->assertStringNotContainsString('x-html', $html);

        $english = (string) $this->actingAs(User::factory()->create(['locale' => 'en']))->get('/documents')->assertOk()->getContent();
        foreach (['Manage filters</button>', 'Save order</button>', 'aria-label="My filters in the order of the menu"', '>Cancel</button>'] as $needle) {
            $this->assertStringContainsString($needle, $english);
        }
    }

    public function test_the_dialog_reads_the_list_from_the_api_saves_one_order_and_tells_the_menu(): void
    {
        $view = (string) file_get_contents(resource_path('views/documents/index.blade.php'));
        $this->assertSame(1, substr_count($view, "dms.request('GET', '/document-filters')"), 'The dialog reads the own filters on opening and after a 422 (T9).');
        $this->assertSame(1, substr_count($view, "dms.request('POST', '/document-filters/reorder', {ids})"), 'Uložit pořadí is one reorder with every id.');
        $this->assertStringContainsString('if (JSON.stringify(ids) === this.manage.original) { this.$refs.manageDialog.close(); return; }', $view, 'An unchanged order sends nothing.');
        $this->assertStringContainsString('if (await this.readOrder()) this.manage.error = this.manage.items.length < 2 ? t.saved.manage.too_few : t.saved.manage.changed;', $view, 'T9: 422 reads the list again and keeps the dialog open.');
        $this->assertStringContainsString('if (await this.readOrder() && this.manage.items.length < 2) this.manage.error = t.saved.manage.too_few;', $view, 'A stale tab whose filters were deleted elsewhere gets no empty dialog.');
        $this->assertStringContainsString('detail: {action, filter: null, filters: filters.map(filter => ({id: filter.id, name: filter.name}))}', $view);
        $this->assertStringContainsString("this.announceOrder('reordered', r.data.data);", $view, 'After Uložit pořadí the menu takes the order of the answer.');
        $this->assertStringContainsString("this.announceOrder('listed', this.manage.items);", $view, 'The list read by the dialog refreshes the menu too, so both show the same filters.');
        $this->assertStringContainsString('fill(t.saved.manage.moved, {name: moved.name, position: target + 1, count: items.length})', $view, 'The new position is announced; the name goes in through one pass.');
        $this->assertStringContainsString('return fill(t.saved.manage[key], {name: filter.name});', $view);

        $czech = __('dms.document_filters.page.manage', [], 'cs');
        $english = __('dms.document_filters.page.manage', [], 'en');
        $this->assertIsArray($czech);
        $this->assertIsArray($english);
        $this->assertSame(array_keys(Arr::dot($czech)), array_keys(Arr::dot($english)));
        $this->assertSame(['Spravovat filtry', 'Uložit pořadí'], [$czech['button'], $czech['save']]);
        $this->assertSame(['Manage filters', 'Save order'], [$english['button'], $english['save']]);
        $this->assertStringStartsWith('Seznam filtrů se mezitím změnil', $czech['changed']);
        $this->assertSame('Seznam filtrů se mezitím změnil. Pořadí jde měnit, až budete mít aspoň dva filtry.', $czech['too_few']);
        $this->assertSame('The list of filters has changed in the meantime. You can change the order once you have at least two filters.', $english['too_few']);
    }
}
