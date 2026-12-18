<?php

namespace Tests\Feature;

use App\Models\User;
use App\Search\DocumentSearch;
use App\Users\UserAccounts;
use App\View\Icons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\SeparatesThemeQuery;
use Tests\TestCase;

/**
 * Milestone 22, parts B3 and B4: the panel Protistrana in the detail of a document (GET and PUT
 * /api/documents/{id}/counterparty, a combobox over /api/counterparties for the manual choice) with the source of a link
 * check, and the list of documents filtered by counterparty_id from the address with the column of counterparties
 * (with=related,counterparty). The pages are thin clients (P-1): these tests check the contracts of the rendered HTML
 * and scripts and the texts in both languages; the answers themselves belong to the API tests of parts A5 and A7.
 */
class DocumentCounterpartyPagesTest extends TestCase
{
    use BuildsCounterparties, RefreshDatabase, SeparatesThemeQuery;

    private function userWith(?string $locale, bool $admin = false): User
    {
        $user = $admin ? User::factory()->admin()->create()->load('role') : User::factory()->create();

        return app(UserAccounts::class)->setLocale($user, $locale);
    }

    private function page(User $user, string $uri): string
    {
        $this->app['auth']->forgetGuards();

        return (string) $this->actingAs($user)->get($uri)->assertOk()->getContent();
    }

    private static function between(string $html, string $start, string $end): string
    {
        $from = strpos($html, $start);
        self::assertIsInt($from, "Missing: $start");
        $to = strpos($html, $end, $from + strlen($start));
        self::assertIsInt($to, "Missing after $start: $end");

        return substr($html, $from, $to - $from);
    }

    /**
     * A text of a script as @js writes it: "key":"text" with the quotes escaped.
     */
    private static function entry(string $key, string $text): string
    {
        return str_replace('"', chr(92).'u0022', '"'.$key.'":"'.$text.'"');
    }

    private function detail(?User $user = null): string
    {
        $user ??= User::factory()->create();

        return $this->page($user, '/documents/'.$this->partyDocument($this->partyType('Faktura'), $user)->id);
    }

    public function test_the_panel_follows_the_metadata_and_shows_the_counterparties_of_the_api_by_their_state(): void
    {
        $html = $this->detail();
        $panel = self::between($html, '<div class="form-panel" id="document-counterparty"', '<form class="counterparty-editor"');
        $script = self::between($html, 'function documentCounterparty(documentId)', '</script>');

        $metadata = strpos($html, 'id="document-metadata"');
        $counterparty = strpos($html, 'id="document-counterparty"');
        $related = strpos($html, 'id="related-panel"');
        $this->assertIsInt($metadata);
        $this->assertTrue($metadata < $counterparty && $counterparty < $related, 'The panel Protistrana sits right after the metadata.');
        $this->assertStringContainsString('x-data="documentCounterparty(doc.id)" x-show="shown()" x-cloak tabindex="-1">', $panel);
        $this->assertStringContainsString('const limits = '.Js::from(['min' => DocumentSearch::minTokenSize(), 'max' => 5]).';', $script, 'The page hands over the shortest word of the full text and the most counterparties.');
        $this->assertStringContainsString('<h3 class="section-title"><svg class="icon"', $panel);
        $this->assertStringContainsString('#corporate_fare"></use></svg>Obchodní partner</h3>', $panel);

        $this->assertStringContainsString("const r = await dms.request('GET', '/documents/' + documentId + '/counterparty');", $script);
        $this->assertStringContainsString("active() { return this.state !== null && this.state !== 'off' && this.state !== 'our_company_missing'; }", $script, 'Switched off and without Naše firma the panel is not shown.');
        $this->assertStringContainsString("shown() { return this.loaded && (this.error !== '' || this.active()); }", $script);

        $this->assertStringContainsString('<template x-if="party.visible"><a class="chip related-chip counterparty-chip" :href="partyUrl(party.id)"', $panel, 'A name links to the page of the counterparty only when the user sees it.');
        $this->assertStringContainsString('<template x-if="!party.visible"><span class="chip counterparty-chip"', $panel);
        $this->assertStringContainsString('const partyTemplate = '.Js::from(route('counterparties.show', ['counterpartyId' => '__ID__'])).';', $script);
        $this->assertStringContainsString('label(party) { return party.name !== null ? party.name : (party.identifiers.length > 0 ? this.identifierLabel(party.identifiers[0]) : t.unnamed); }', $script, 'An unnamed one reads as "IČO 12345678".');
        $this->assertStringContainsString('<span class="chip review-chip name-proposed" x-show="party.name_proposed" :title="t.proposedHint">', $panel, 'A name only proposed by a document has the badge (decision of the user, A3b).');
        $this->assertStringContainsString('<span>Návrh jména — potvrdit</span>', $panel);

        $this->assertStringContainsString('<p class="hint" id="document-counterparty-source" x-show="state === \'auto\' || state === \'manual\'" x-text="sourceLine()"></p>', $panel);
        $this->assertStringContainsString("if (this.state === 'auto') return t.auto;", $script);
        $this->assertStringContainsString("return t.manual.replace(':name', () => this.setBy ? this.setBy.name : '–').replace(':date', () => this.setAt ? new Date(this.setAt).toLocaleDateString(document.documentElement.lang) : '–');", $script, 'Chosen by hand names who and when.');
        $this->assertStringContainsString(self::entry('auto', 'podle dokladu'), $script);
        $this->assertStringContainsString(self::entry('manual', 'vybráno ručně · :name · :date'), $script);
        $this->assertStringContainsString('<p class="hint" id="document-counterparty-none" x-show="state === \'none\'">Doklad obchodního partnera neuvádí.</p>', $panel);
        $this->assertStringContainsString('<p class="hint" id="document-counterparty-pending" x-show="state === \'pending\'">Obchodní partner se ještě nepočítal.</p>', $panel);

        $this->assertStringContainsString('<div class="row-actions" x-show="canChange && active() && !editing">', $panel, 'Changes only with can_change.');
        $this->assertStringContainsString('id="document-counterparty-change" :disabled="busy" @click="openEditor()"', $panel);
        $this->assertStringContainsString('</svg>Změnit</button>', $panel);
        $this->assertStringContainsString('id="document-counterparty-restore" x-show="state === \'manual\'" :disabled="busy" @click="restore()"', $panel, 'Vrátit automatiku only at a manual choice.');
        $this->assertStringContainsString('</svg>Vrátit automatiku</button>', $panel);
        $this->assertStringContainsString('this.canChange = data.can_change;', $script);
    }

    public function test_the_manual_choice_is_a_keyboard_combobox_over_the_register_with_at_most_five(): void
    {
        $html = $this->detail();
        $editor = self::between($html, '<form class="counterparty-editor" id="document-counterparty-editor"', '</form>');
        $script = self::between($html, 'function documentCounterparty(documentId)', '</script>');

        $this->assertStringContainsString('<label for="document-counterparty-query">Hledat obchodního partnera</label>', $editor);
        $input = self::between($editor, '<input type="text" id="document-counterparty-query"', '@blur="open = false">');
        foreach (['role="combobox"', 'aria-autocomplete="list"', 'aria-controls="document-counterparty-options"', ':aria-expanded="open ? \'true\' : \'false\'"', ':aria-activedescendant="open && cursor >= 0 ? optionId(cursor) : null"', 'aria-describedby="document-counterparty-max"', 'maxlength="100"',
            '@input.debounce.300ms="lookup()"', '@keydown.arrow-down.prevent="move(1)"', '@keydown.arrow-up.prevent="move(-1)"', '@keydown.enter.prevent="pickCursor()"', '@keydown.escape.prevent.stop="escape()"'] as $attribute) {
            $this->assertStringContainsString($attribute, $input);
        }
        $this->assertStringContainsString('<ul class="combobox-options" id="document-counterparty-options" role="listbox" :aria-label="t.search" x-show="open" x-cloak>', $editor);
        $this->assertStringContainsString('<li role="option" :id="optionId(index)" :data-hit="hit.id" :aria-selected="index === cursor ? \'true\' : \'false\'"', $editor);
        $this->assertStringContainsString('@mousedown.prevent @mousemove="cursor = index" @click="pick(hit)"', $editor, 'A click picks without losing the focus of the field.');

        $this->assertStringContainsString('if (q.length < limits.min || this.full()) { this.hits = []; this.open = false; return; }', $script, 'Asks only from the shortest word of the full text.');
        $this->assertStringContainsString("const r = await dms.request('GET', '/counterparties?per_page=10&q=' + encodeURIComponent(q));", $script, 'Results come from the register.');
        $this->assertStringContainsString("if (r.status === 422 && r.data && r.data.error && r.data.error.code === 'query_too_short') { this.hits = []; this.open = false; return; }", $script, 'A query without a usable word is ignored silently.');
        $this->assertStringContainsString('this.hits = r.data.data.filter(hit => !this.chosen.some(party => party.id === hit.id));', $script);
        $this->assertStringContainsString('full() { return this.chosen.length >= limits.max; }', $script);
        $this->assertStringContainsString('if (this.full() || this.chosen.some(party => party.id === hit.id)) return;', $script, 'Several choices, at most five.');
        $this->assertStringContainsString(self::entry('max', 'Vybrat jde nejvýš 5 obchodních partnerů.'), $script);
        $this->assertStringContainsString('<p class="hint" id="document-counterparty-max" aria-live="polite" :class="{warning: full()}" x-text="t.max"></p>', $editor);
        $this->assertStringContainsString(':aria-label="$dms.fill(t.remove, \'name\', label(party))"', $editor, 'Every chosen counterparty can be taken away by the keyboard.');
        $this->assertStringContainsString('this.chosen = this.parties.filter(party => party.visible);', $script, 'The editor starts from the counterparties the user may choose.');

        $this->assertStringContainsString('<button type="submit" class="small" id="document-counterparty-save" :disabled="busy || chosen.length === 0">', $editor);
        $this->assertStringContainsString('</svg>Uložit</button>', $editor);
        $this->assertStringContainsString('id="document-counterparty-cancel" :disabled="busy" @click="closeEditor()"', $editor);
        $this->assertStringContainsString('</svg>Zrušit</button>', $editor);
        $this->assertStringContainsString('save() { return this.send(this.chosen.map(party => party.id)); }', $script);
        $this->assertStringContainsString('restore() { return this.send([]); }', $script, 'An empty list brings the automatic counterparties back.');
        $this->assertStringContainsString("const r = await dms.request('PUT', '/documents/' + documentId + '/counterparty', {counterparty_ids: ids});", $script);

        $this->assertStringContainsString('if (r.status === 422 && r.data && r.data.errors) return Object.values(r.data.errors).flat()[0];', $script, '422 shows the message of the API.');
        $this->assertStringContainsString('if (r.data && r.data.error && r.data.error.message) return r.data.error.message;', $script, '409 shows its message.');
        $this->assertStringContainsString('if (r.status === 422 && this.editing) { this.editError = message; return; }', $script);
        $this->assertStringContainsString('if (r.status === 403 || r.status === 409) await this.load();', $script, 'After a refusal the panel shows what holds now.');
        $this->assertStringContainsString('<div class="field-error" role="alert" id="document-counterparty-error" x-show="editError" x-text="editError" x-cloak></div>', $editor);
        $this->assertStringContainsString("window.dispatchEvent(new CustomEvent('document-counterparty-changed'));", $script);
        $this->assertStringContainsString('id="history-panel" x-data="documentHistory(doc.id)" @document-files-changed.window="reload()" @document-related-changed.window="reload()" @document-counterparty-changed.window="reload()" @document-summary-changed.window="reload()">', $html, 'The history shows the new record at once.');
        $this->assertStringNotContainsString('dms.confirm(', $script, 'The brief asks no confirmation here: the choice and its revert are both a click away.');
    }

    public function test_a_link_check_names_the_chosen_counterparty_and_the_line_from_the_document_stays(): void
    {
        $html = $this->detail();
        $related = self::between($html, '<div class="form-panel" id="related-panel"', '<dialog');
        $script = self::between($html, 'function documentRelated(documentId, typeId)', '</script>');

        $this->assertStringContainsString('@document-counterparty.window="choose($event.detail)" @document-counterparty-changed.window="load()">', $related, 'The checks are read again after a manual choice.');
        $this->assertStringContainsString("return (checks.counterparty_source === 'manual' ? t.checksSidesChosen : t.checksSides).replace(':document', () => this.identifiersText(checks.identifiers.document)).replace(':other', () => this.identifiersText(checks.identifiers.other));", $script);
        $this->assertStringContainsString("if (!checks || checks.counterparty_source !== 'manual') return null;", $script);
        $this->assertStringContainsString("choose(detail) { this.chosen = detail.state === 'manual' ? detail.counterparties : []; }", $script);
        $this->assertStringContainsString('<span class="chip check-chip" data-check="same" x-show="link.checks.counterparty === \'same\'" :title="checkSource(link.checks)">', $related);
        $this->assertStringContainsString('<span class="chip check-chip" data-check="different" x-show="link.checks.counterparty === \'different\'" :title="checkSides(link.checks)">', $related);
        $this->assertStringContainsString(self::entry('checksSides', 'Tento doklad: :document · Druhý doklad: :other'), $script);
        $this->assertStringContainsString(self::entry('checksSidesChosen', 'Zvolený obchodní partner: :document · Druhý doklad: :other'), $script);
        $this->assertStringContainsString(self::entry('checksChosen', 'Zvolený obchodní partner: :names'), $script);

        $this->assertStringContainsString('<p class="hint related-counterparty" id="related-counterparty" x-show="counterparty !== null" x-text="counterpartyLine()" x-cloak></p>', $related, 'The line from the document stays as it is.');
        $this->assertStringContainsString(self::entry('counterparty', 'Obchodní partner podle dokladu: :identifiers'), $script);
    }

    public function test_the_list_filters_by_the_counterparty_of_the_address_and_shows_the_column(): void
    {
        $html = $this->page(User::factory()->create(), '/documents?counterparty_id=7');
        $script = self::between($html, 'function documentsPage()', '</script>');

        $this->assertStringContainsString("counterpartyId: address.params.counterparty_id === 'none' ? 'none' : digits(address.params.counterparty_id), counterparty: null,", $script, 'The partner of the address: an id or none (milestone 23).');
        $this->assertStringContainsString("api.push(['page', String(this.page)], ['with', 'related,counterparty']);", $script, 'One request carries the related documents and the counterparties.');
        $this->assertStringContainsString('if (this.counterpartyId) params.counterparty_id = String(this.counterpartyId);', $script);
        $this->assertStringNotContainsString("with: 'related'}", $script);

        $chip = self::between($html, '<p class="related-filter-chip" id="counterparty-filter"', '</p>');
        $this->assertStringContainsString('x-show="shown().counterpartyId" x-cloak>', $chip);
        $this->assertStringContainsString('x-text="counterpartyChip()"', $chip);
        $this->assertStringContainsString("return list.counterpartyId === 'none' ? t.filters.no_counterparty : t.counterpartyFilter.replace(':name', () => list.counterparty ? this.partyLabel(list.counterparty) : '…');", $script);
        $this->assertStringContainsString('<span class="chip review-chip name-proposed" x-show="shown().counterparty && shown().counterparty.name_proposed"', $chip);
        $this->assertStringContainsString('id="counterparty-filter-clear" :aria-label="t.counterpartyClear" :title="t.counterpartyClear" @click="clearCounterparty()"', $chip);
        $this->assertStringContainsString("this.counterpartyId = ''; this.counterparty = null; this.page = 1; this.missing = false; this.error = '';", $script, '× takes the filter off; the address follows the state after the load (milestone 23, B4).');
        $this->assertStringContainsString("window.history.replaceState(null, '', listUrl + (list.length ? '?' + query(list) : ''));", $script);
        $this->assertStringContainsString("const c = await dms.request('GET', '/counterparties/' + this.counterpartyId);", $script);
        $this->assertStringContainsString('this.error = c.status === 404 ? t.counterpartyMissing : t.loadFailed;', $script);
        $this->assertStringContainsString(self::entry('counterpartyFilter', 'Obchodní partner: :name'), $script);
        $this->assertStringContainsString(self::entry('counterpartyMissing', 'Obchodní partner neexistuje nebo k němu nemáte přístup.'), $script);

        $this->assertStringContainsString('<th>Typ dokumentu</th><th>Partner</th><th>Oddělení</th>', $html, 'The column follows the type.');
        $cell = self::between($html, '<td class="counterparty-cell"', '</td>');
        $this->assertStringContainsString('<template x-for="party in (item.counterparties || []).slice(0, 2)" :key="party.id">', $cell, 'At most two chips.');
        $this->assertStringContainsString(':href="counterpartyUrl(party.id)"', $cell);
        $this->assertStringContainsString('x-show="party.name_proposed"', $cell, 'A proposed name is marked in the column too.');
        $this->assertStringContainsString('<template x-if="(item.counterparties || []).length > 2"><a class="chip related-more"', $cell, '… and +N.');
        $this->assertStringContainsString("counterpartyUrl(id) { return listUrl + '?counterparty_id=' + encodeURIComponent(id); }", $script);
        $this->assertStringContainsString("partyTitle(party) { return this.partyLabel(party) + (party.name_proposed ? ' · ' + t.proposed : ''); }", $script);

        $filters = self::between($html, '<form class="filters"', '</form>');
        $this->assertStringContainsString('id="filter-counterparty" role="combobox"', $filters, 'Milestone 23: the business partner is chosen in the panel Další filtry of the form.');
    }

    public function test_the_links_of_the_counterparty_pages_really_filter_the_list(): void
    {
        $this->ours();
        $user = User::factory()->create();
        $invoice = $this->partyType('Faktura');
        $order = $this->partyType('Objednávka');
        $first = $this->partyDocument($invoice, $user, 'FV 1');
        $second = $this->partyDocument($invoice, $user, 'FV 2');
        $third = $this->partyDocument($order, $user, 'OBJ 1');
        $other = $this->partyDocument($invoice, $user, 'FV jiná');
        $this->counterparties()->sync([$first->id => self::party('company 41862739'), $second->id => self::party('company 41862739'), $third->id => self::party('company 41862739'), $other->id => self::party('company 52714069')]);
        $id = (int) $this->holder('company 41862739');
        Sanctum::actingAs($user);

        $byType = $this->getJson("/api/counterparties/$id")->assertOk()->json('data.by_type');
        $this->assertSame([[$invoice->id, 2], [$order->id, 1]], array_map(fn (array $group) => [$group['document_type']['id'], $group['count']], $byType));

        $list = $this->getJson("/api/documents?page=1&with=related,counterparty&counterparty_id=$id&document_type_id={$invoice->id}")->assertOk();
        $this->assertEqualsCanonicalizing([$first->id, $second->id], array_column($list->json('data'), 'id'), 'Documents by type: the count of the page of the counterparty.');
        $this->assertSame(2, $list->json('meta.total'));
        $this->assertSame([$id], array_unique(array_merge(...array_map(fn (array $row) => array_column($row['counterparties'], 'id'), $list->json('data')))));
        $this->assertArrayHasKey('related', $list->json('data.0'));

        $all = $this->getJson("/api/documents?page=1&with=related,counterparty&counterparty_id=$id")->assertOk();
        $this->assertEqualsCanonicalizing([$first->id, $second->id, $third->id], array_column($all->json('data'), 'id'), 'All documents.');

        $this->getJson('/api/documents?page=1&with=related,counterparty&counterparty_id='.($id + 1000))->assertNotFound();
        $this->getJson('/api/counterparties/'.($id + 1000))->assertNotFound();
    }

    public function test_texts_come_in_the_language_of_the_user(): void
    {
        $english = $this->userWith('en');
        $detail = $this->detail($english);
        $this->assertStringContainsString('<html lang="en"', $detail);
        $panel = self::between($detail, '<div class="form-panel" id="document-counterparty"', '</form>');
        foreach (['</svg>Business partner</h3>', '</svg>Change</button>', '</svg>Revert to automatic</button>', 'The document gives no business partner.', 'The business partner has not been worked out yet.', '<span>Name suggested — confirm</span>',
            '<label for="document-counterparty-query">Search business partners</label>', '</svg>Save</button>', '</svg>Cancel</button>'] as $text) {
            $this->assertStringContainsString($text, $panel);
        }
        $script = self::between($detail, 'function documentCounterparty(documentId)', '</script>');
        foreach ([self::entry('auto', 'from the document'), self::entry('manual', 'chosen manually · :name · :date'), self::entry('max', 'You can choose at most 5 business partners.'), self::entry('remove', 'Remove :name')] as $text) {
            $this->assertStringContainsString($text, $script);
        }
        $this->assertStringContainsString('const kinds = '.Js::from(['company' => 'Company ID', 'vat' => 'VAT']).';', $script);
        $this->assertStringContainsString(self::entry('checksSidesChosen', 'Chosen business partner: :document · Other document: :other'), $detail);
        $this->assertStringContainsString(self::entry('checksChosen', 'Chosen business partner: :names'), $detail);

        $list = $this->page($english, '/documents?counterparty_id=7');
        $this->assertStringContainsString('<th>Document type</th><th>Partner</th><th>Department</th>', $list);
        foreach ([self::entry('counterpartyFilter', 'Business partner: :name'), self::entry('counterpartyClear', 'Clear the business partner filter'), self::entry('counterpartyMissing', 'The business partner does not exist or you do not have access to it.'), self::entry('counterpartyMore', 'More business partners: :count')] as $text) {
            $this->assertStringContainsString($text, $list);
        }
        foreach ([$panel, $script, $list] as $page) {
            foreach (['Obchodní partner', 'Změnit', 'Vrátit', 'ručně', 'Zvolený', 'IČO', 'DIČ', 'Návrh jména'] as $czech) {
                $this->assertStringNotContainsString($czech, $page);
            }
        }

        $czech = $this->detail($this->userWith(null));
        $this->assertStringContainsString('<html lang="cs"', $czech);
        $this->assertStringContainsString('</svg>Obchodní partner</h3>', $czech);
        $this->assertStringContainsString('const kinds = '.Js::from(['company' => 'IČO', 'vat' => 'DIČ']).';', self::between($czech, 'function documentCounterparty(documentId)', '</script>'));
    }

    public function test_the_pages_render_no_data_and_get_it_through_the_api(): void
    {
        $this->ours();
        $user = User::factory()->create()->load('role');
        $document = $this->partyDocument($this->partyType('Faktura'), $user, 'FV 1');
        $this->counterparties()->sync([$document->id => self::party('company 86420137')]);
        $this->counterparties()->nameByIdentifier('company', '86420137', 'Tajná dodávka s.r.o.');
        $id = (int) $this->holder('company 86420137');

        foreach (['/documents?counterparty_id='.$id, '/documents/'.$document->id] as $uri) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $html = $this->page($user, $uri);
            $other = array_values(array_diff(array_column(self::queriesOtherThanTheme(), 'query'), ['select @@innodb_ft_min_token_size as size']));
            $this->assertSame([], $other, "$uri gets its data through the API only (P-1); the detail may read the shortest word of the full text, a variable of the server.");
            $this->assertSame(1, self::themeQueryCount());
            DB::disableQueryLog();

            $this->assertStringNotContainsString('Tajná dodávka', $html, 'No data of a counterparty is rendered on the server.');
            $this->assertStringNotContainsString('86420137', $html);
        }
    }

    public function test_the_sprite_has_every_icon_the_panel_and_the_list_ask_for(): void
    {
        $code = '';
        foreach (['_counterparty', 'index', '_related'] as $view) {
            $code .= (string) file_get_contents(resource_path("views/documents/$view.blade.php"));
        }
        preg_match_all('/<x-icon\s+name="([a-z_]+)"/', $code, $components);
        $asked = array_values(array_unique($components[1]));
        foreach (['corporate_fare', 'edit', 'refresh', 'check', 'close', 'help'] as $icon) {
            $this->assertContains($icon, $asked);
        }
        $this->assertSame([], array_values(array_diff($asked, Icons::all())), 'Every icon of the panel and the list is in the sprite.');
    }
}
