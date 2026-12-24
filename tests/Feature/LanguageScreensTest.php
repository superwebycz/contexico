<?php

namespace Tests\Feature;

use App\Models\User;
use App\Settings\Locales;
use App\Users\UserAccounts;
use App\View\Icons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SeparatesThemeQuery;
use Tests\TestCase;

/**
 * Milestone 21, part B: the screens of the language — the switcher in the top bar (B1), the languages on the sign-in
 * page and the cookie written after a sign-in (B2), the default language in the settings (B3) and numbers written in
 * the format of the language (B4). The pages are thin clients: these tests check the contracts of the rendered HTML
 * and scripts; the language itself is decided by SetRequestLocale (LocaleResolutionTest).
 */
class LanguageScreensTest extends TestCase
{
    use RefreshDatabase, SeparatesThemeQuery;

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
     * @param  list<string>  $needles
     */
    private static function assertInOrder(string $haystack, array $needles, string $message = ''): void
    {
        $at = -1;
        foreach ($needles as $needle) {
            $found = strpos($haystack, $needle, $at + 1);
            self::assertIsInt($found, "$message: missing or out of order: $needle");
            $at = $found;
        }
    }

    /**
     * The button of one language in the menu of the top bar.
     */
    private static function menuItem(string $html, string $code): string
    {
        return self::between($html, '<button type="button" role="menuitemradio" lang="'.$code.'" data-locale="'.$code.'"', '</button>');
    }

    public function test_the_top_bar_has_the_language_button_between_the_name_and_the_logout(): void
    {
        $html = $this->page($this->userWith(null), '/dashboard');

        $this->assertInOrder($html, ['<span class="user-text">', 'id="locale-button"', 'href="'.route('logout').'"'], 'The switcher sits between the name and the logout (1A)');
        $button = self::between($html, '<button type="button" id="locale-button"', '</button>');
        foreach (['aria-haspopup="menu"', 'aria-expanded="false"', ':aria-expanded="open ? \'true\' : \'false\'"', 'aria-controls="locale-menu"', 'aria-label="Jazyk"', 'title="Jazyk: Čeština"', '@click="toggle()"', '@keydown.arrow-down.prevent="show()"'] as $attribute) {
            $this->assertStringContainsString($attribute, $button);
        }
        $this->assertStringContainsString('#translate"></use></svg><span class="locale-code">CS</span>', $button, 'The translate icon and the code of the current language.');
        $this->assertContains('translate', Icons::all(), 'The translate icon is in the sprite.');
        $this->assertContains('check', Icons::all());
    }

    public function test_the_menu_lists_every_configured_language_from_the_server_and_checks_the_current_one(): void
    {
        $html = $this->page($this->userWith(null), '/dashboard');

        $menu = self::between($html, '<span id="locale-menu"', '<span id="locale-error"');
        $this->assertStringContainsString('role="menu" aria-label="Jazyk"', $menu);
        $this->assertStringContainsString('x-ref="menu" hidden :hidden="!open"', $menu, 'Closed until the button opens it.');
        $this->assertSame(count(Locales::codes()), substr_count($menu, 'role="menuitemradio"'), 'One item for each language of config/contexico.php.');
        foreach (Locales::codes() as $code) {
            $item = self::menuItem($menu, $code);
            $current = $code === 'cs';
            $this->assertStringContainsString('aria-checked="'.($current ? 'true' : 'false').'"', $item, $code);
            $this->assertStringContainsString('tabindex="-1" @click="choose('.Js::from($code)->toHtml().')"', $item, $code);
            $this->assertStringContainsString('<span>'.Locales::name($code).'</span>', $item, 'Each language is named in itself.');
            $this->assertSame($current, str_contains($item, '#check"></use></svg>'), "Only the current language has the check icon ($code).");
        }
        $this->assertSame(1, substr_count($menu, 'aria-checked="true"'));
        $this->assertStringContainsString('<span>Čeština</span>', $menu);
        $this->assertStringContainsString('<span>English</span>', $menu);

        $rule = self::between((string) file_get_contents(public_path('css/app.css')), "\n.locale-menu{", '}');
        foreach (['background:var(--color-surface)', 'box-shadow:var(--shadow-2)', 'border-radius:var(--radius-m)'] as $token) {
            $this->assertStringContainsString($token, $rule, 'A Material menu: surface, elevation 2 and the medium radius (P-24).');
        }

        config(['contexico.locales' => ['cs']]);
        $single = self::between($this->page($this->userWith(null), '/dashboard'), '<span id="locale-menu"', '<span id="locale-error"');
        $this->assertSame(1, substr_count($single, 'role="menuitemradio"'), 'The items are rendered by the server from Locales::codes().');
    }

    public function test_the_switcher_follows_the_language_of_the_request(): void
    {
        $html = $this->page($this->userWith('en'), '/dashboard');

        $this->assertStringContainsString('<html lang="en"', $html);
        $button = self::between($html, '<button type="button" id="locale-button"', '</button>');
        $this->assertStringContainsString('aria-label="Language"', $button);
        $this->assertStringContainsString('title="Language: English"', $button);
        $this->assertStringContainsString('<span class="locale-code">EN</span>', $button);
        $this->assertStringContainsString('aria-checked="true"', self::menuItem($html, 'en'));
        $this->assertStringContainsString('#check"></use></svg>', self::menuItem($html, 'en'));
        $this->assertStringContainsString('aria-checked="false"', self::menuItem($html, 'cs'));
        $this->assertStringContainsString('<span>Čeština</span>', self::menuItem($html, 'cs'), 'Czech stays named in Czech in the English interface.');
        $this->assertStringContainsString('if (code === '.Js::from('en')->toHtml().') { this.close(true); return; }', $html, 'Choosing the current language only closes the menu.');
    }

    public function test_the_switcher_is_on_every_signed_in_page_also_with_a_temporary_password(): void
    {
        $admin = $this->userWith(null, true);
        $login = (string) $this->get('/login')->assertOk()->getContent();
        $this->assertStringNotContainsString('id="locale-button"', $login, 'The sign-in page has its own links.');

        foreach (['/dashboard', '/documents', '/documents/create', '/settings', '/password'] as $uri) {
            $this->assertStringContainsString('id="locale-button"', $this->page($admin, $uri), $uri);
        }

        $temporary = $this->userWith(null);
        $temporary->forceFill(['must_change_password' => true])->save();
        $this->assertStringContainsString('id="locale-button"', $this->page($temporary, '/password'), 'Also on the forced password change.');
        Sanctum::actingAs($temporary);
        $this->putJson('/api/me/locale', ['locale' => 'en'])->assertOk()->assertJsonPath('data.locale', 'en');
    }

    public function test_choosing_a_language_saves_it_to_the_account_then_writes_the_cookie_and_reloads(): void
    {
        $html = $this->page($this->userWith(null), '/dashboard');
        $choose = self::between($html, 'async choose(code) {', 'escape() {');

        $this->assertInOrder($choose, [
            'if (this.busy) return;',
            "const r = await dms.request('PUT', '/me/locale', {locale: code});",
            'if (!r.ok) { this.error = '.Js::from('Jazyk se nepodařilo změnit. Zkuste to prosím znovu.')->toHtml().'; this.close(this.open); return; }',
            'dms.setLocaleCookie(code);',
            'window.location.reload();',
        ], 'Account first, then the cookie, then a reload (texts are rendered by the server)');
        $this->assertStringContainsString('} catch (e) { this.error = '.Js::from(__('dms.locale.save_failed'))->toHtml().'; this.close(this.open); }', $choose, 'A failed change takes the focus back only while the menu is still open.');

        $error = self::between($html, '<span id="locale-error"', '</span>');
        $this->assertStringContainsString('class="locale-error" role="alert" x-show="error" x-text="error" x-cloak', $error);
        $this->assertStringNotContainsString('class="error', $error, 'Pages keep a single .error element for their own messages (locators of e2e and scenarios).');
    }

    public function test_the_menu_closes_with_escape_or_a_click_outside_and_returns_the_focus(): void
    {
        $html = $this->page($this->userWith(null), '/dashboard');
        $switch = self::between($html, '<span class="locale-switch"', '<button type="button" id="locale-button"');
        $script = self::between($html, 'function localeSwitch() {', 'dms.register(');

        $this->assertStringContainsString('x-data="localeSwitch" @click.outside="outside()" @keydown.escape="escape()"', $switch);
        $this->assertStringContainsString("escape() { this.error = ''; if (this.open) this.close(true); },", $script);
        $this->assertStringContainsString('close(focus) { this.open = false; if (focus) this.$refs.button.focus(); }', $script);
        $this->assertStringContainsString('if (document.activeElement === document.body || this.$root.contains(document.activeElement)) this.$refs.button.focus();', $script, 'A click outside returns the focus unless it went to another control.');
        $this->assertStringContainsString("this.items().find((item) => item.getAttribute('aria-checked') === 'true')", $script, 'Opening focuses the current language.');
        $menu = self::between($html, '<span id="locale-menu"', '>');
        foreach (['@keydown.arrow-down.prevent="move(1)"', '@keydown.arrow-up.prevent="move(-1)"', '@keydown.home.prevent', '@keydown.end.prevent', '@keydown.tab="close(false)"'] as $key) {
            $this->assertStringContainsString($key, $menu);
        }
    }

    public function test_the_menu_is_shown_before_the_focus_moves_into_it(): void
    {
        $html = $this->page($this->userWith(null), '/dashboard');
        $menu = self::between($html, '<span id="locale-menu"', '>');

        $this->assertStringContainsString(' hidden :hidden="!open"', $menu, 'The attribute changes with the state, before $nextTick focuses an item.');
        $this->assertStringNotContainsString('x-show', $menu, 'x-show reveals an element only in the next animation frame, so the focus would stay on the button.');
        $this->assertStringContainsString('this.$nextTick(() => (this.items().find(', self::between($html, 'show() {', 'close(focus) {'));
        $this->assertStringContainsString("\n.locale-menu[hidden]{display:none}\n", (string) file_get_contents(public_path('css/app.css')), 'The display of .locale-menu would override the hidden attribute.');
    }

    public function test_the_message_of_a_failed_change_goes_away_with_escape_or_a_click(): void
    {
        $html = $this->page($this->userWith(null), '/dashboard');
        $switch = self::between($html, '<span class="locale-switch"', '<button type="button" id="locale-button"');
        $script = self::between($html, 'function localeSwitch() {', 'dms.register(');

        $this->assertInOrder(self::between($script, 'outside() {', 'move(step) {'), ["this.error = '';", 'if (!this.open) return;'], 'A click outside clears the message also when the menu is closed');
        $this->assertStringContainsString('@keydown.escape="escape()"', $switch);
        $this->assertStringContainsString("escape() { this.error = ''; if (this.open) this.close(true); },", $script, 'Esc clears the message also when the menu is closed.');
        $error = self::between($html, '<span id="locale-error"', '</span>');
        $this->assertStringContainsString('@click="error = \'\'"', $error, 'The message lies over the page: a click on it removes it.');
        $this->assertStringContainsString('class="locale-error" role="alert"', $error);
    }

    public function test_a_page_load_never_writes_the_cookie(): void
    {
        $html = $this->page($this->userWith('en'), '/dashboard');

        $this->assertStringContainsString('<div x-data="appShell" x-cloak x-show="user">', $html);
        $init = self::between($html, 'async init() {', 'function localeSwitch() {');
        $this->assertStringContainsString("fetch(dms.api + '/me'", $init, 'This is the init() of the layout.');
        foreach (['setLocaleCookie', 'document.cookie', 'localeCookie', '/me/locale'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $init, 'Loading a page never changes the cookie (2C): scenarios change the language of accounts for a while.');
        }
        $this->assertSame(2, substr_count($html, 'setLocaleCookie('), 'The helper of window.dms and the one call after a choice in the top bar.');
        $this->assertSame(2, substr_count($html, 'document.cookie'), 'Only the helpers of window.dms touch the cookie.');
        $this->assertStringNotContainsString('x-init', self::between($html, '<header class="topbar">', '</header>'));
    }

    public function test_the_cookie_helper_writes_only_a_supported_code_with_the_agreed_properties(): void
    {
        User::factory()->create();
        $html = (string) $this->get('/login')->assertOk()->getContent();
        $dms = self::between($html, 'window.dms = {', "\n    };\n    document.addEventListener('alpine:init'");

        $this->assertStringContainsString('locales: '.json_encode(Locales::codes()).',', $dms);
        $this->assertStringContainsString('localeCookieName: '.Js::from(Locales::COOKIE)->toHtml().',', $dms);
        $this->assertSame("localeCookieName: 'contexico_locale',", self::between($dms, 'localeCookieName:', "\n"), 'The name comes from Locales::COOKIE.');
        $set = self::between($dms, 'setLocaleCookie(code) {', '},');
        $this->assertInOrder($set, [
            'if (!this.locales.includes(code)) return false;',
            "document.cookie = this.localeCookieName + '=' + code + '; Path=/; Max-Age=31536000; SameSite=Lax' + (window.location.protocol === 'https:' ? '; Secure' : '');",
            'return true;',
        ], 'Only the code, Path=/, one year, SameSite=Lax, Secure only on HTTPS');
        $this->assertStringNotContainsString('HttpOnly', $set, 'The cookie is written by the browser.');
        $this->assertStringNotContainsString('Expires', $set);
        $read = self::between($dms, 'localeCookie() {', '},');
        $this->assertStringContainsString('return this.locales.includes(code) ? code : null;', $read, 'An unsupported value reads as no choice.');
    }

    public function test_the_sign_in_page_offers_the_other_languages_and_marks_the_current_one(): void
    {
        User::factory()->create();
        $html = (string) $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('<button type="submit" id="login-submit" :disabled="busy">Přihlásit</button>', $html);
        $this->assertInOrder($html, ['</form>', '<nav class="login-languages" aria-label="Jazyk">', '</nav>'], 'The languages are under the form');
        $nav = self::between($html, '<nav class="login-languages"', '</nav>');
        $this->assertStringContainsString('<span class="login-language-current" lang="cs" aria-current="true">Čeština</span>', $nav);
        $this->assertStringContainsString('<button type="button" class="login-language" lang="en" data-locale="en" @click="chooseLocale('.Js::from('en')->toHtml().')">English</button>', $nav);
        $this->assertSame(count(Locales::codes()) - 1, substr_count($nav, 'data-locale="'), 'A button for each other language.');
        $this->assertStringNotContainsString('data-locale="cs"', $nav);

        $english = (string) $this->withUnencryptedCookie(Locales::COOKIE, 'en')->get('/login')->assertOk()->getContent();
        $nav = self::between($english, '<nav class="login-languages"', '</nav>');
        $this->assertStringContainsString('aria-label="Language"', $nav);
        $this->assertStringContainsString('<span class="login-language-current" lang="en" aria-current="true">English</span>', $nav);
        $this->assertStringContainsString('<button type="button" class="login-language" lang="cs" data-locale="cs" @click="chooseLocale('.Js::from('cs')->toHtml().')">Čeština</button>', $nav);
        $this->assertStringContainsString('id="login-submit" :disabled="busy">Sign in</button>', $english);
    }

    public function test_a_language_link_writes_only_the_cookie_and_reloads(): void
    {
        User::factory()->create();
        $html = (string) $this->get('/login')->assertOk()->getContent();

        $choose = self::between($html, 'chooseLocale(code) {', 'dms.register({loginForm});');
        $this->assertInOrder($choose, ['dms.setLocaleCookie(code);', 'window.location.reload();']);
        foreach (['fetch(', 'dms.request', '/me/locale'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $choose, 'The choice on the sign-in page never reaches an account (2C).');
        }
        $this->assertSame(3, substr_count($html, 'setLocaleCookie('), 'The helper, the language link and the sign-in.');
    }

    public function test_after_a_sign_in_the_own_language_of_the_account_goes_into_the_cookie_before_the_redirect(): void
    {
        User::factory()->create();
        $html = (string) $this->get('/login')->assertOk()->getContent();

        $submit = self::between($html, 'async submit() {', 'chooseLocale(code) {');
        $this->assertInOrder($submit, [
            "fetch(dms.api + '/login'",
            'if (!r.ok) {',
            'return;',
            'const body = await r.json().catch(() => null);',
            'const locale = body && body.user ? body.user.locale : null;',
            'if (locale) dms.setLocaleCookie(locale);',
            'window.location = '.Js::from(route('dashboard'))->toHtml().';',
        ], 'user.locale of the answer (no data envelope), only when the account has an own choice, then the redirect');
    }

    public function test_the_settings_offer_the_default_language_after_the_appearance(): void
    {
        $html = $this->page($this->userWith(null, true), '/settings');

        $this->assertInOrder($html, ['id="setting-appearance"', 'id="setting-locale"', 'id="setting-four-eyes"'], 'The panel follows the appearance');
        $panel = self::between($html, 'id="setting-locale"', 'id="setting-four-eyes"');
        $this->assertStringContainsString('<h3>Výchozí jazyk</h3>', $panel);
        $this->assertStringContainsString(e(__('dms.settings.locale.intro')), $panel);
        $this->assertStringContainsString('pro odpovědi modulům', $panel);
        $this->assertStringContainsString('<p class="hint" id="default-locale-cli-note">Výpisy příkazů na serveru (php artisan) zůstávají v jazyce instalace (APP_LOCALE).</p>', $panel);
        $this->assertStringContainsString('<input type="radio" name="default-locale" id="default-locale-install" value="" x-model="localeSelected" :disabled="busy"> <span x-text="installLabel()"></span>', $panel);
        foreach (Locales::codes() as $code) {
            $this->assertStringContainsString('<input type="radio" name="default-locale" id="default-locale-'.$code.'" value="'.$code.'" x-model="localeSelected" :disabled="busy"> <span lang="'.$code.'">'.Locales::name($code).'</span>', $panel);
        }
        $this->assertStringContainsString('<button type="button" id="default-locale-save" :disabled="busy" @click="saveLocale()">Uložit výchozí jazyk</button>', $panel);
        $this->assertSame(1, substr_count($html, 'class="success"'), 'One message of the page (e2e locators expect a single .success).');
    }

    public function test_the_settings_panel_reads_and_saves_through_the_existing_api(): void
    {
        $html = $this->page($this->userWith(null, true), '/settings');

        $this->assertStringContainsString('const locales = '.Js::from([['code' => 'cs', 'name' => 'Čeština'], ['code' => 'en', 'name' => 'English']])->toHtml().';', $html);
        $this->assertStringContainsString('Podle instalace (:name)', $html, 'The label of the language of the installation, its name from meta.install_locale.');
        $this->assertInOrder($html, ["const r = await dms.request('GET', '/admin/settings');", 'this.fillLocale(r.data);'], 'Loaded with the other settings');
        $this->assertStringContainsString('fillLocale(response) { this.defaultLocale = response.data.default_locale; this.localeSelected = this.defaultLocale || \'\'; this.installLocale = response.meta.install_locale; }', $html);
        $this->assertStringContainsString("installLabel() { return t.locale.install.replace(':name', () => this.localeName(this.installLocale)); }", $html);
        $save = self::between($html, 'async saveLocale() {', 'fillCompany(rows) {');
        $this->assertInOrder($save, [
            "dms.request('PUT', '/admin/settings', {default_locale: this.localeSelected === '' ? null : this.localeSelected})",
            'if (r.status === 422)',
            'this.fillLocale(r.data); this.message = t.locale.saved;',
        ], '"As installed" is saved as null');

        $admin = $this->userWith(null, true);
        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/settings')->assertOk()->assertJsonPath('data.default_locale', null)->assertJsonPath('meta.install_locale', 'cs');
        $this->putJson('/api/admin/settings', ['default_locale' => 'en'])->assertOk()->assertJsonPath('data.default_locale', 'en')->assertJsonPath('meta.install_locale', 'cs');
        $this->putJson('/api/admin/settings', ['default_locale' => null])->assertOk()->assertJsonPath('data.default_locale', null);
    }

    public function test_the_settings_page_gets_the_languages_without_the_database(): void
    {
        $admin = $this->userWith(null, true);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $response = $this->actingAs($admin)->get('/settings')->assertOk();

        $this->assertSame([['code' => 'cs', 'name' => 'Čeština'], ['code' => 'en', 'name' => 'English']], $response->viewData('locales'));
        $this->assertSame([], self::queriesOtherThanTheme(), 'The languages come from config and lang (P-1).');
        $this->assertSame(1, self::themeQueryCount());
    }

    public function test_the_settings_panel_in_english(): void
    {
        $html = $this->page($this->userWith('en', true), '/settings');
        $panel = self::between($html, 'id="setting-locale"', 'id="setting-four-eyes"');

        $this->assertStringContainsString('<h3>Default language</h3>', $panel);
        $this->assertStringContainsString('<span lang="cs">Čeština</span>', $panel, 'Each language named in itself.');
        $this->assertStringContainsString('>Save default language</button>', $panel);
        $this->assertStringContainsString('As installed (:name)', $html);
        $this->assertStringContainsString('(APP_LOCALE)', $panel);
    }

    public function test_the_fields_of_the_language_are_named_in_messages(): void
    {
        $user = $this->userWith(null);
        Sanctum::actingAs($user);
        $this->assertStringContainsString('jazyk', (string) $this->putJson('/api/me/locale', ['locale' => 'de'])->assertUnprocessable()->json('errors.locale.0'));

        Sanctum::actingAs($this->userWith(null, true));
        $this->assertStringContainsString('výchozí jazyk', (string) $this->putJson('/api/admin/settings', ['default_locale' => 'de'])->assertUnprocessable()->json('errors.default_locale.0'));

        Sanctum::actingAs(app(UserAccounts::class)->setLocale($user, 'en'));
        $this->assertStringContainsString('language', (string) $this->putJson('/api/me/locale', ['locale' => 'de'])->assertUnprocessable()->json('errors.locale.0'));
        $this->assertSame(__('validation.attributes.default_locale', [], 'en'), 'default language');
    }

    public function test_number_fields_show_a_placeholder_in_the_format_of_the_language(): void
    {
        foreach (['/documents/create', '/inbox/7'] as $uri) {
            $czech = $this->page($this->userWith(null, true), $uri);
            $this->assertSame(2, substr_count($czech, 'placeholder="1 250,50"'), "$uri: the number and the amount field");

            $english = $this->page($this->userWith('en', true), $uri);
            $this->assertSame(2, substr_count($english, 'placeholder="1,250.50"'), $uri);
            $this->assertStringNotContainsString('placeholder="1 250,50"', $english);
        }
        $this->assertStringContainsString('inputmode="decimal" autocomplete="off" placeholder="1 250,50" :aria-label="t.amountValue"', $this->page($this->userWith(null), '/documents/create'));
    }

    public function test_numbers_are_read_by_the_separators_of_the_language(): void
    {
        $czech = $this->page($this->userWith(null), '/documents/create');
        $english = $this->page($this->userWith('en'), '/documents/create');

        $this->assertStringContainsString('const numberFormat = '.Js::from(['decimal' => ',', 'thousands' => ' '])->toHtml().';', $czech);
        $this->assertStringContainsString('const numberFormat = '.Js::from(['decimal' => '.', 'thousands' => ','])->toHtml().';', $english);
        foreach ([$czech, $english] as $html) {
            $number = self::between($html, 'number(raw) {', 'metadata() {');
            $this->assertInOrder($number, [
                "let text = String(raw ?? '').trim().replace(/[\\s\\u00a0\\u202f']/g, '');",
                "if (numberFormat.decimal === ',') {",
                "const comma = text.lastIndexOf(','), dot = text.lastIndexOf('.');",
                "if (comma > -1 && dot > -1) text = comma > dot ? text.replace(/\\./g, '').replace(',', '.') : text.replace(/,/g, '');",
                "else if (comma > -1) text = text.replace(',', '.');",
                '} else {',
                'if (thousands !== \'\' && text.includes(thousands)) {',
                'if (!grouped.test(text)) return String(raw);',
                "text = text.split(thousands).join('');",
                'return text !== \'\' && Number.isFinite(value) ? value : String(raw);',
            ], 'A decimal comma keeps the rule of milestone 3; a decimal point allows the thousands separator only in groups of three');
            $this->assertStringContainsString("const grouped = new RegExp('^-?\\\\d{1,3}(' + escaped(numberFormat.thousands) + '\\\\d{3})+(' + escaped(numberFormat.decimal) + '\\\\d+)?$');", $html);
        }
    }
}
