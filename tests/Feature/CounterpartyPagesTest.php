<?php

namespace Tests\Feature;

use App\Models\User;
use App\Users\UserAccounts;
use App\View\Icons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\SeparatesThemeQuery;
use Tests\TestCase;

/**
 * Milestone 22, part B1 and B2: the menu item Counterparties, the register and the page of a counterparty. The pages are
 * thin clients of /api/counterparties (P-1): these tests check the routes, the contracts of the rendered HTML and
 * scripts and the texts in both languages; the answers themselves belong to the API tests of part A6.
 */
class CounterpartyPagesTest extends TestCase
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
     * @return array<string, array{string, string}>
     */
    public static function pages(): array
    {
        return [
            'register' => ['/counterparties', 'counterpartiesPage()'],
            'counterparty' => ['/counterparties/7', 'counterpartyPage(7)'],
        ];
    }

    #[DataProvider('pages')]
    public function test_a_guest_is_sent_to_the_sign_in_without_the_page(string $uri, string $component): void
    {
        $this->get($uri)->assertRedirect('/login')->assertDontSee($component, false);
    }

    #[DataProvider('pages')]
    public function test_any_signed_in_user_gets_a_shell_that_loads_from_the_api_without_the_database(string $uri, string $component): void
    {
        $this->ours();
        $this->counterparties()->nameByIdentifier('company', '86420137', 'Tajná dodávka s.r.o.');

        foreach ([User::factory()->create(), User::factory()->admin()->create()->load('role')] as $user) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $html = $this->page($user, $uri);
            $this->assertSame([], self::queriesOtherThanTheme(), "$uri gets its data through the API only (P-1).");
            $this->assertSame(1, self::themeQueryCount());
            DB::disableQueryLog();

            $this->assertStringContainsString($component, $html);
            $this->assertStringContainsString("dms.request('GET', '/counterparties", $html);
            $this->assertStringNotContainsString('Tajná dodávka', $html, 'No data of a counterparty is rendered on the server.');
            $this->assertStringNotContainsString('86420137', $html);
            $this->assertStringNotContainsString('x-html', $html);
        }
    }

    public function test_an_id_the_api_would_not_take_answers_404_like_an_unknown_page(): void
    {
        $user = User::factory()->create();

        foreach (['/counterparties/abc', '/counterparties/0', '/counterparties/012', '/counterparties/99999999999999999999', '/counterparties/7/edit'] as $uri) {
            $this->actingAs($user)->get($uri)->assertNotFound();
        }
        $this->post('/counterparties')->assertStatus(405);
    }

    public function test_the_menu_item_opens_the_processing_group_and_shows_for_the_administrator_always_and_for_others_when_counterparties_are_in_use(): void
    {
        $user = User::factory()->create();
        $html = $this->page($user, '/dashboard');
        $nav = self::between($html, '<nav class="sidebar"', '</nav>');
        $processing = self::between($nav, '<div class="nav-heading">Zpracování</div>', '</div>');

        $item = self::between($processing, '<a href="'.route('counterparties.index').'" id="nav-counterparties"', '</a>');
        $this->assertStringContainsString('x-show="user && (user.is_admin || counterpartiesAvailable)"', $item, 'The administrator always, others with counterparties in use.');
        $this->assertStringContainsString('#corporate_fare"></use></svg><span class="nav-label">Obchodní partneři</span>', $item);
        $this->assertFalse(strpos($processing, 'href="'.route('search.index').'"'), 'No Search item: the search lives in the Dokumenty list (milestone 24).');
        $counterparties = strpos($processing, 'id="nav-counterparties"');
        $approvals = strpos($processing, 'id="nav-approvals"');
        $this->assertIsInt($counterparties);
        $this->assertTrue($counterparties < $approvals, 'The first item of Zpracování.');
        $this->assertStringContainsString('counterpartiesAvailable: false,', $html, 'Hidden for a user until /api/me says otherwise.');
        $this->assertStringContainsString('this.counterpartiesAvailable = !!(me.meta && me.meta.counterparties_available);', $html);
        $this->assertStringNotContainsString('class="active"', self::between($html, 'id="nav-counterparties"', '>'));
        $this->assertStringContainsString('class="active"', self::between($this->page($user, '/counterparties'), 'id="nav-counterparties"', '>'), 'The item is marked on its pages.');
        $this->assertStringContainsString('class="active"', self::between($this->page($user, '/counterparties/7'), 'id="nav-counterparties"', '>'));

        Sanctum::actingAs($user);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.counterparties_available', false);
        $this->ours();
        $this->getJson('/api/me')->assertJsonPath('meta.counterparties_available', false);
        $this->partyType('Faktura');
        $this->getJson('/api/me')->assertJsonPath('meta.counterparties_available', true);
        $this->noOurs();
        $this->getJson('/api/me')->assertJsonPath('meta.counterparties_available', false);
    }

    public function test_the_register_searches_after_a_pause_and_shows_identifiers_counts_and_the_states(): void
    {
        $html = $this->page(User::factory()->create(), '/counterparties');
        $script = self::between($html, 'function counterpartiesPage()', '</script>');

        $this->assertStringContainsString('<input type="search" id="counterparties-q" maxlength="100"', $html);
        $this->assertStringContainsString('<label for="counterparties-q">Hledat obchodního partnera</label>', $html);
        $this->assertStringContainsString('@input.debounce.300ms="search()"', $html, 'The search waits 300 ms.');
        $this->assertStringContainsString("r.status === 422 && r.data && r.data.error && r.data.error.code === 'query_too_short'", $script);
        $this->assertStringContainsString('this.tooShort = r.data.error.message;', $script, 'A too short query is only a hint, no error.');
        $this->assertStringContainsString('aria-describedby="counterparties-search-hint"', $html);
        $this->assertStringContainsString('<p class="hint" id="counterparties-search-hint" aria-live="polite"', $html);
        $this->assertStringNotContainsString('per_page', $script, 'Pages of 25, the default of the API.');
        $this->assertStringContainsString('const params = new URLSearchParams({page: this.page});', $script);

        $this->assertStringContainsString('<label class="check" x-show="isAdmin" x-cloak><input type="checkbox" id="counterparties-without-documents"', $html, 'Only the administrator may ask for those without documents.');
        $this->assertStringContainsString('const without = this.isAdmin && this.withoutDocuments;', $script);
        $this->assertStringContainsString("if (without) params.set('without_documents', '1');", $script);
        $this->assertStringContainsString('this.isAdmin = !!(detail.data && detail.data.is_admin); this.available = !!(detail.meta && detail.meta.counterparties_available);', $script);

        $this->assertStringContainsString('<th>Obchodní partner</th><th>IČO / DIČ</th><th class="num">Doklady</th>', $html);
        $this->assertStringContainsString('const kinds = '.Js::from(['company' => 'IČO', 'vat' => 'DIČ']).';', $script, 'Kinds of dms.related.identifier_kinds.');
        $this->assertStringContainsString('label(item) { return item.name !== null ? item.name : (item.identifiers.length > 0 ? this.identifierLabel(item.identifiers[0]) : t.unnamed); }', $script, 'An unnamed one reads as "IČO 12345678".');
        $this->assertStringContainsString('<span class="chip unnamed-chip" x-show="item.name === null"><span>bez jména</span></span>', $html);
        $this->assertStringContainsString('<span class="chip review-chip name-proposed" x-show="item.name_proposed">', $html);
        $this->assertStringContainsString('<span>Návrh jména — potvrdit</span>', $html);
        $this->assertStringContainsString('<a class="counterparty-documents" x-show="item.documents_count > 0" :href="documentsUrl(item.id)"', $html);
        $this->assertStringContainsString('<span class="counterparty-documents" x-show="item.documents_count === 0">0</span>', $html, 'Zero documents without a link.');
        $this->assertStringContainsString("documentsUrl(id) { return documentsList + '?counterparty_id=' + encodeURIComponent(id); }", $script);
        $this->assertStringContainsString('const documentsList = '.Js::from(route('documents.index')).';', $script);

        $ourCompany = self::between($html, 'id="counterparties-our-company"', '</div>');
        $this->assertStringContainsString('x-show="ourCompanyMissing"', $ourCompany);
        $this->assertStringContainsString('href="'.route('settings.index').'#setting-our-company" x-show="isAdmin"', $ourCompany, 'The administrator is sent to fill in Naše firma.');
        $noTypes = self::between($html, 'id="counterparties-no-types"', '</div>');
        $this->assertStringContainsString('x-show="noTypes()"', $noTypes);
        $this->assertStringContainsString('href="'.route('document-types.index').'" x-show="isAdmin"', $noTypes);
        $this->assertStringContainsString('noTypes() { return this.loaded && !this.ourCompanyMissing && this.available === false; }', $script);
        $this->assertStringContainsString('this.ourCompanyMissing = !!r.data.meta.our_company_missing;', $script);
        $this->assertStringContainsString('id="counterparties-empty" x-show="loaded && !loading && !ourCompanyMissing && !noTypes() && items.length === 0"', $html);
    }

    public function test_the_page_of_a_counterparty_names_merges_and_manages_identifiers_through_the_api(): void
    {
        $html = $this->page(User::factory()->create(), '/counterparties/7');
        $script = self::between($html, 'function counterpartyPage(requestedId)', '</script>');

        $this->assertStringContainsString('x-text="cp ? (cp.name !== null ? cp.name : t.unnamedTitle) : t.title"', $html, 'The name, or "Bez jména".');
        $this->assertStringContainsString("const r = await dms.request('PUT', '/counterparties/' + this.id, {name});", $script);
        $this->assertStringContainsString('namingOpen() { return !!this.cp && ((this.cp.name === null && this.cp.can_name) || this.naming); }', $script, 'An unnamed one has the form open for whoever may name it.');
        $this->assertStringContainsString("this.nameValue = data.name !== null ? data.name : (data.other_names.length > 0 ? data.other_names[0].name : '');", $script, 'Prefilled with the first other name, a proposal with itself.');
        $this->assertStringContainsString('<label for="counterparty-name">Jméno</label>', $html);
        $this->assertStringContainsString('<div class="field-error" role="alert" id="counterparty-name-error"', $html);

        $proposal = self::between($html, '<span class="row-actions">', '</span>'."\n".'    </div>');
        $this->assertStringContainsString('id="counterparty-confirm-name" x-show="cp && cp.name_proposed && cp.can_name"', $proposal, 'A proposal is confirmed by whoever may name.');
        $this->assertStringContainsString('@click="confirmName()"', $proposal);
        $this->assertStringContainsString('async confirmName() { await this.sendName(this.cp.name); }', $script, 'Confirming sends the same name.');
        $this->assertStringContainsString('id="counterparty-edit-name" x-show="cp && cp.name_proposed && cp.can_name"', $proposal);
        $this->assertStringContainsString('id="counterparty-rename" x-show="cp && cp.can_rename"', $proposal, 'A confirmed name only with can_rename.');
        $this->assertStringContainsString('id="counterparty-merge" x-show="cp && cp.can_manage"', $proposal);
        $this->assertStringContainsString('<span>Návrh jména — potvrdit</span>', $html);

        $this->assertStringContainsString("dms.request('POST', '/admin/counterparties/' + this.id + '/identifiers', {kind: this.kind, value: this.value})", $script);
        $this->assertStringContainsString("dms.request('DELETE', '/admin/counterparties/' + this.id + '/identifiers/' + identifier.id)", $script);
        $this->assertStringContainsString("this.identifierLabel(identifier)), 'warning')", $script, 'Removing an identifier asks with a warning (P-25).');
        $this->assertStringContainsString("if (refusal && refusal.code === 'taken' && refusal.counterparty_id) await this.offerTaken(refusal.counterparty_id);", $script, 'taken offers a merge with the holder.');
        $this->assertStringContainsString('id="counterparty-merge-taken" x-show="taken"', $html);
        $this->assertStringContainsString('<option value="company">IČO</option>', $html);
        $this->assertStringContainsString('<option value="vat">DIČ</option>', $html);

        $this->assertStringContainsString('<dialog class="confirm-dialog related-dialog" id="counterparty-merge-dialog"', $html);
        $this->assertStringContainsString('this.mergeHits = r.data.data.filter((hit) => hit.id !== this.id);', $script, 'The target comes from the register, never the counterparty itself.');
        $this->assertStringContainsString("t.confirmMerge.replace(':source', () => source).replace(/:target/g, () => target.label), 'danger')", $script);
        $this->assertStringContainsString("dms.request('POST', '/admin/counterparties/' + this.id + '/merge', {into_id: target.id})", $script);
        $this->assertStringContainsString("if (r.data && r.data.error && r.data.error.code === 'merged') { window.location.reload(); return; }", $script, 'A page out of date reloads.');
        $this->assertStringContainsString("if (body.meta && body.meta.requested_id !== data.id) window.history.replaceState(null, '', showTemplate.replace('__ID__', data.id));", $script, 'A merged id shows the target under its own address.');
        $this->assertStringContainsString('if (!body || !body.data) { window.location = listUrl; return false; }', $script, 'A counterparty gone after removing an identifier sends back to the register.');
        $this->assertStringContainsString('const listUrl = '.Js::from(route('counterparties.index')).';', $script);
        $this->assertStringContainsString('if (r.status === 404) { this.gone(); return; }', $script);
        $this->assertStringContainsString('<p class="empty-title">Obchodní partner neexistuje nebo k němu nemáte přístup.</p>', $html);

        $this->assertStringContainsString("typeUrl(typeId) { return this.documentsUrl() + '&document_type_id=' + encodeURIComponent(typeId); }", $script);
        $this->assertStringContainsString("documentsUrl() { return documentsList + '?counterparty_id=' + encodeURIComponent(this.cp.id); }", $script);
        $this->assertStringContainsString('<td><span class="chip type-chip"', $html, 'Documents by type with the chip of the type.');
        $this->assertStringContainsString('id="counterparty-all-documents" x-show="cp.documents_count > 0" :href="documentsUrl()"', $html);
        $this->assertStringContainsString('<a id="counterparty-remembered-names" x-show="cp.can_manage" href="'.route('settings.index').'#setting-remembered-names">', $html, 'Other names link the administrator to the remembered names.');
    }

    public function test_texts_come_in_the_language_of_the_user(): void
    {
        $czech = $this->page($this->userWith(null, true), '/counterparties/7');
        $this->assertStringContainsString('<html lang="cs"', $czech);
        foreach (['<span class="nav-label">Obchodní partneři</span>', 'Sloučit do jiného obchodního partnera', 'IČO nebo DIČ', '<th>Typ dokumentu</th><th class="num">Doklady</th>', 'Doklady podle typu', 'Jiné názvy', 'Všechny doklady'] as $text) {
            $this->assertStringContainsString($text, $czech);
        }
        $this->assertStringContainsString('\u0022confirmMerge\u0022:\u0022Sloučit „:source“ do „:target“? Doklady, identifikátory a jiné názvy přejdou na „:target“. Sloučení nelze vrátit.\u0022', $czech, 'The text of the brief.');

        $user = $this->userWith('en');
        $register = $this->page($user, '/counterparties');
        $this->assertStringContainsString('<html lang="en"', $register);
        foreach (['<span class="nav-label">Business partners</span>', '<h2>Business partners</h2>', '<th>Business partner</th><th>Company ID / VAT</th><th class="num">Documents</th>', '<span>no name</span>', '<span>Name suggested — confirm</span>', 'Without documents only', 'Fill in Our company'] as $text) {
            $this->assertStringContainsString($text, $register);
        }
        $this->assertStringContainsString('const kinds = '.Js::from(['company' => 'Company ID', 'vat' => 'VAT']).';', $register);

        $page = $this->page($this->userWith('en', true), '/counterparties/7');
        foreach (['Merge into another business partner', '<label for="counterparty-identifier-kind">Company ID or VAT</label>', '<option value="company">Company ID</option>', '<option value="vat">VAT</option>', 'Documents by type', 'Other names', 'All documents', 'Remembered names in Settings'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $this->assertStringContainsString('\u0022confirmMerge\u0022:\u0022Merge “:source” into “:target”? Documents, identifiers and other names move to “:target”. A merge cannot be undone.\u0022', $page);
        foreach ([$register, $page] as $english) {
            foreach (['Obchodní partner', 'Doklady', 'IČO', 'DIČ', 'bez jména', 'Sloučit'] as $czechText) {
                $this->assertStringNotContainsString($czechText, $english);
            }
        }
    }

    public function test_the_sprite_has_the_corporate_fare_icon_and_every_icon_the_pages_ask_for(): void
    {
        $sprite = (string) file_get_contents(public_path(Icons::SPRITE));
        $this->assertContains('corporate_fare', Icons::all());
        $this->assertNotContains('domain', Icons::all(), 'The building of departments (business) is not drawn twice.');
        $this->assertStringContainsString("link, link_off, refresh, translate, corporate_fare, filter_list, auto_awesome,\n     bookmark_add and slideshow", $sprite, 'The header names where the glyph comes from.');
        $this->assertMatchesRegularExpression('/<symbol id="corporate_fare" viewBox="0 0 512 512"><path transform="matrix\(1 0 0 -1 0 512\)" d="M[0-9 .MLQZ]+"\/><\/symbol>/', $sprite, 'Converted like link, link_off, refresh and translate.');

        $code = (string) file_get_contents(resource_path('views/layouts/app.blade.php'));
        foreach (['index', 'show'] as $view) {
            $code .= (string) file_get_contents(resource_path("views/counterparties/$view.blade.php"));
        }
        preg_match_all('/<x-icon\s+name="([a-z_]+)"/', $code, $components);
        preg_match_all("/dms\.icon\('([a-z_]+)'\)/", $code, $scripts);
        $asked = array_values(array_unique([...$components[1], ...$scripts[1]]));
        $this->assertContains('corporate_fare', $asked);
        $this->assertSame([], array_values(array_diff($asked, Icons::all())), 'Every icon of the menu and the new pages is in the sprite.');
    }
}
