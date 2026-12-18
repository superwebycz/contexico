<?php

namespace Tests\Feature;

use App\Documents\DocumentBatchSettings;
use App\Models\User;
use App\View\Icons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\TestCase;

/**
 * Milestone 31, part D: the pages of the bulk changes are thin clients of /api/document-batches. The Dokumenty list has
 * the column of ticks, the bar, the progress strip, the dialog of a change and the dialog of the last changes; the
 * card ticks only in the list, never on the dashboard; the history, the audit of a document and Administrace → Audit
 * show the label of a bulk change; Administrace → Nastavení has the panel of the limit. The behaviour in the browser
 * is covered by tests/e2e/document-batches.spec.ts.
 */
class DocumentBatchPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_has_the_ticks_the_bar_the_strip_and_both_dialogs_in_both_languages(): void
    {
        $html = (string) $this->actingAs(User::factory()->create())->get('/documents')->assertOk()->getContent();

        foreach ([
            'id="documents-batches" aria-haspopup="dialog"', '>Hromadné změny</button>', 'id="documents-select-page" aria-label="Vybrat celou stránku"', 'class="batch-pick"',
            'id="documents-batch-bar"', 'id="documents-batch-count-status" role="status" aria-atomic="true"', 'id="documents-batch-progress"', 'id="batch-dialog"', 'id="batches-dialog"',
            'colspan="9"', 'class="doc-card-select"', 'Změnit oddělení', 'Změnit hodnotu pole', 'Zrušit výběr',
            "dms.request('GET', '/document-batches')", "dms.request('POST', '/document-batches/preview', body)", "'/document-batches/' + this.bd.undoOf + '/undo'",
            "'/document-batches/' + detail.id + '/stop'", "'/items?outcome=skipped&page=' + number",
        ] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertSame(9, preg_match_all('/<th[\s>]/', $html), 'Nine columns of the table, the ticks first.');
        $this->assertLessThan(strpos($html, 'id="documents-batch-bar"'), strpos($html, 'id="documents-batch-count-status"'), 'The live region of the count is outside the bar, which is hidden until the first tick.');
        $this->assertStringNotContainsString('id="documents-batch-count" role="status"', $html);
        $this->assertSame(2, preg_match_all('/<dialog[^>]*id="batch(es)?-dialog"/', $html));
        $this->assertDoesNotMatchRegularExpression('/<dialog[^>]*id="batch(es)?-dialog"[^>]*>(?:(?!<\/dialog>).)*<(table|thead|tbody)\b/s', $html, 'The dialogs render lists, never a table (the e2e locators thead th and tbody tr are not scoped).');

        $this->actingAs(User::factory()->create(['locale' => 'en']))->get('/documents')->assertOk()
            ->assertSee('Bulk changes')->assertSee('Select the whole page')->assertSee('Change department')->assertSee('Change field value')->assertSee('Clear selection');
    }

    public function test_the_dashboard_cards_have_no_ticks(): void
    {
        $html = (string) $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()->getContent();

        $this->assertStringContainsString('class="doc-card"', $html);
        $this->assertStringNotContainsString('batch-pick', $html);
        $this->assertStringNotContainsString('doc-card-select', $html);
    }

    public function test_the_confirmations_name_the_count_and_the_severity_warning(): void
    {
        $script = (string) file_get_contents(resource_path('views/documents/_batch-script.blade.php'));

        $this->assertSame(2, preg_match_all("/dms\.confirm\((.*?), 'warning'\)/", $script), 'Starting or undoing a change and stopping it ask through the dialog of the application (P-25).');
        $this->assertStringContainsString("dms.confirm(this.batchText(pick(ask, preview.change), {count: preview.change}), 'warning')", $script);
        $this->assertStringNotContainsString('innerHTML', $script);
        $this->assertSame(['Změnit oddělení u 1 dokladu?', 'Změnit oddělení u 3 dokladů?'], [trans_choice('dms.document_batches.ui.ask.department', 1, [], 'cs'), trans_choice('dms.document_batches.ui.ask.department', 3, [], 'cs')]);
        $this->assertSame('Change the department of 3 documents?', trans_choice('dms.document_batches.ui.ask.department', 3, [], 'en'));
        foreach (['department', 'field', 'counterparty_set', 'counterparty_restore', 'undo'] as $action) {
            foreach (['cs', 'en'] as $locale) {
                $this->assertStringContainsString(':count', (string) __('dms.document_batches.ui.ask.'.$action, [], $locale), "$locale $action");
            }
        }
        $this->assertSame(['1 doklad', '3 doklady', '5 dokladů'], array_map(fn (int $count): string => trans_choice('dms.document_batches.ui.documents', $count, [], 'cs'), [1, 3, 5]));
        $this->assertSame(['1 document', '3 documents'], array_map(fn (int $count): string => trans_choice('dms.document_batches.ui.documents', $count, [], 'en'), [1, 3]));
    }

    public function test_the_texts_of_the_pages_have_the_same_keys_in_both_languages_and_the_icons_are_in_the_sprite(): void
    {
        foreach (['dms.document_batches.ui', 'dms.settings.document_batches'] as $group) {
            $czech = __($group, [], 'cs');
            $english = __($group, [], 'en');
            $this->assertIsArray($czech);
            $this->assertIsArray($english);
            $this->assertSame(array_keys(Arr::dot($czech)), array_keys(Arr::dot($english)), $group);
        }
        $this->assertSame(['Hromadná změna', 'Vrácení hromadné změny'], [__('dms.document_batches.ui.label', [], 'cs'), __('dms.document_batches.ui.label_undo', [], 'cs')]);
        $this->assertSame(['Bulk change', 'Undo of a bulk change'], [__('dms.document_batches.ui.label', [], 'en'), __('dms.document_batches.ui.label_undo', [], 'en')]);

        $code = '';
        foreach (['_batch', '_batch-script'] as $view) {
            $code .= (string) file_get_contents(resource_path("views/documents/$view.blade.php"));
        }
        preg_match_all('/<x-icon\s+name="([a-z_]+)"/', $code, $components);
        preg_match_all("/'(schedule|sync|done_all|block|error|playlist_add_check)'/", $code, $dynamic);
        $this->assertSame([], array_values(array_diff(array_unique([...$components[1], ...$dynamic[1]]), Icons::all())), 'Every icon of the bulk changes is in the sprite.');
    }

    public function test_the_history_the_audit_of_a_document_and_the_audit_show_the_label(): void
    {
        foreach (['documents/show', 'audit/index'] as $view) {
            $code = (string) file_get_contents(resource_path("views/$view.blade.php"));
            $this->assertStringContainsString("<template x-if=\"row.batch\"><span class=\"chip batch-chip\" :data-batch=\"row.batch.id\" x-text=\"row.batch.undo ? @js(__('dms.document_batches.ui.label_undo')) : @js(__('dms.document_batches.ui.label'))\"></span></template>", $code, $view);
        }
        $this->assertSame(2, substr_count((string) file_get_contents(resource_path('views/documents/show.blade.php')), 'class="chip batch-chip"'), 'The history for everyone and the audit of a document for administrators.');
    }

    public function test_the_settings_have_the_panel_of_the_limit(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get('/settings')->assertOk()
            ->assertSee('id="setting-document-batches"', false)->assertSee('Nejvýš dokladů v jedné změně')
            ->assertSee('id="document-batches-limit" class="batch-limit-input" min="1" max="'.DocumentBatchSettings::MAX_LIMIT.'"', false)
            ->assertSee("dms.request('PUT', '/admin/document-batches/settings', {limit:", false);
    }
}
