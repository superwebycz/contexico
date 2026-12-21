<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Milestone 23, parts B, C3 and U11: the Dokumenty list page is a thin client with the panel Další filtry, the chips,
 * the address and the Back button of the detail; the assistant button shows only with meta.filter_assistant and its
 * privacy sentence names exactly what the catalog holds — the same list as the help of the switch in the AI module,
 * its README and the guide.
 */
class DocumentListPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_page_has_the_panel_the_chips_the_address_and_the_assistant(): void
    {
        $user = User::factory()->create();
        $html = (string) $this->actingAs($user)->get('/documents')->assertOk()->getContent();

        foreach ([
            'id="documents-more-filters"', 'aria-controls="documents-filters-panel"', 'id="documents-filters-panel"', 'id="filter-created"',
            'id="filter-counterparty" role="combobox"', 'id="active-filters"', 'id="documents-empty-filtered"', 'id="documents-empty-reset"',
            'id="documents-assistant" x-show="filterAssistant"', 'id="assistant-question" maxlength="300"', 'id="assistant-apply"', 'id="assistant-discard"',
            'Další filtry', 'Filtrům neodpovídá žádný doklad.', 'Zrušit všechny filtry', 'Asistent filtrů', 'Navrhnout filtry', 'Použít filtry',
            e(__('dms.documents.assistant.privacy')), 'contexico.documents.last-list.'.$user->id,
            'dmsNav.tabKeep(lastListKey, window.location.search)', 'window.dmsNumber',
        ] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringNotContainsString('sessionStorage', $html, 'Browser storage only through dmsNav (P-9).');
        $this->assertStringNotContainsString('x-html', $html, 'User content only through x-text.');

        $this->actingAs(User::factory()->create(['locale' => 'en']))->get('/documents')->assertOk()
            ->assertSee('More filters')->assertSee('No document matches the filters.')->assertSee('Filter assistant')
            ->assertSee(__('dms.documents.assistant.privacy', [], 'en'));
    }

    public function test_the_detail_back_button_uses_only_a_query_of_the_last_list_of_this_user(): void
    {
        $user = User::factory()->create();
        $html = (string) $this->actingAs($user)->get('/documents/1')->getContent();

        $this->assertStringContainsString('id="document-back" href="'.route('documents.index').'"', $html, 'Without a stored list the Back button leads to the plain list.');
        $this->assertStringContainsString("dmsNav.tabText('contexico.documents.last-list.{$user->id}', '')", $html);
        $this->assertStringContainsString("last.startsWith('?')", $html, 'A stored value is only ever a query after the fixed address of the list.');
    }

    public function test_the_privacy_sentence_the_switch_the_readme_and_the_guide_name_the_same_catalog(): void
    {
        $czech = (string) __('dms.documents.assistant.privacy');
        $english = (string) __('dms.documents.assistant.privacy', [], 'en');
        foreach (['typů', 'polí', 'voleb výběrových polí', 'oddělení', 'stavů', 'Registr obchodních partnerů se modelu neposílá', 'Obsah dokladů se neposílá'] as $part) {
            $this->assertStringContainsString($part, $czech);
        }
        foreach (['types', 'fields', 'options of choice fields', 'departments', 'statuses', 'register of business partners is not sent', 'content of documents is not sent'] as $part) {
            $this->assertStringContainsString($part, $english);
        }

        $manifest = (array) json_decode((string) file_get_contents(base_path('modules/ai-suggest/manifest.json')), true);
        $switch = collect((array) ($manifest['settings'] ?? []))->firstWhere('key', 'filter_assistant');
        $this->assertIsArray($switch);
        $this->assertStringContainsString('názvy typů, polí, voleb, oddělení a stavy', (string) $switch['help']);
        $this->assertStringContainsString('names of types, fields, options, departments and statuses', (string) $switch['help_en']);
        $this->assertStringContainsString('seznam typů, polí (i voleb výběrových polí), oddělení a stavů', (string) preg_replace('/\s+/u', ' ', (string) file_get_contents(base_path('modules/ai-suggest/README.cs.md'))));
        $this->assertStringContainsString('typů, polí (i voleb výběrových polí), oddělení a stavů', (string) preg_replace('/\s+/u', ' ', (string) file_get_contents(base_path('docs/administrace.md'))));
        foreach (['modules/ai-suggest/README.md', 'docs/administration.md'] as $document) {
            $this->assertStringContainsString('types, fields (including the options of choice fields), departments and statuses', (string) preg_replace('/\s+/u', ' ', (string) file_get_contents(base_path($document))), $document);
        }
    }
}
