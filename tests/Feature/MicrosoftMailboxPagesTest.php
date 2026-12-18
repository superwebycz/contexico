<?php

namespace Tests\Feature;

use App\MailImport\MailboxErrors;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Tests\Concerns\SeparatesThemeQuery;
use Tests\TestCase;

class MicrosoftMailboxPagesTest extends TestCase
{
    use RefreshDatabase, SeparatesThemeQuery;

    private const REMOVED_IDS = ['mailbox-m365', 'mailbox-m365-server', 'mailbox-tenant', 'mailbox-client', 'mailbox-secret-expires', 'mailbox-help-m365', 'mailbox-address-hint'];

    private const RETURN_RESULTS = ['too_many', 'ms_sign_in_failed', 'ms_state_invalid', 'mailbox_gone', 'mailbox_changed', 'test_running', 'ms_cancelled', 'ms_consent_required', 'ms_redirect_mismatch', 'ms_app_not_found', 'ms_wrong_platform', 'timeout', 'server_error', 'connect_failed', 'tls_failed', 'secret_unreadable', 'ms_access_denied', 'login_failed', 'folder_missing'];

    private const KEYS = [
        'dms.dashboard.mailboxes_failing_label', 'dms.dashboard.mailboxes_failing_one', 'dms.dashboard.mailboxes_failing',
        'dms.inbox.import.mailboxes.fields.auth', 'dms.inbox.import.mailboxes.fields.auths.password', 'dms.inbox.import.mailboxes.fields.auths.microsoft',
        'dms.inbox.import.mailboxes.states.not_connected', 'dms.inbox.import.mailboxes.states.reconnect',
        'dms.inbox.import.mailboxes.row_labels.connect', 'dms.inbox.import.mailboxes.row_labels.reconnect',
        'dms.inbox.import.mailboxes.microsoft.client_id', 'dms.inbox.import.mailboxes.microsoft.tenant', 'dms.inbox.import.mailboxes.microsoft.mailbox', 'dms.inbox.import.mailboxes.microsoft.redirect_uri',
        'dms.inbox.import.mailboxes.microsoft.copy', 'dms.inbox.import.mailboxes.microsoft.copied', 'dms.inbox.import.mailboxes.microsoft.copy_failed',
        'dms.inbox.import.mailboxes.microsoft.steps.register', 'dms.inbox.import.mailboxes.microsoft.steps.ids', 'dms.inbox.import.mailboxes.microsoft.steps.connect', 'dms.inbox.import.mailboxes.microsoft.manual',
        'dms.inbox.import.mailboxes.microsoft.save_connect', 'dms.inbox.import.mailboxes.microsoft.connect', 'dms.inbox.import.mailboxes.microsoft.reconnect', 'dms.inbox.import.mailboxes.microsoft.connecting',
        'dms.inbox.import.mailboxes.microsoft.created', 'dms.inbox.import.mailboxes.microsoft.disconnected', 'dms.inbox.import.mailboxes.microsoft.disconnect_warning',
        'dms.inbox.import.mailboxes.microsoft.wrong_origin', 'dms.inbox.import.mailboxes.microsoft.open_origin', 'dms.inbox.import.mailboxes.microsoft.account', 'dms.inbox.import.mailboxes.microsoft.shared',
        'dms.inbox.import.mailboxes.microsoft.not_connected', 'dms.inbox.import.mailboxes.microsoft.reasons.expired', 'dms.inbox.import.mailboxes.microsoft.reasons.unreadable',
        'dms.inbox.import.mailboxes.microsoft.shared_anyone', 'dms.inbox.import.mailboxes.microsoft.shared_denied', 'dms.inbox.import.mailboxes.microsoft.connected',
        'dms.inbox.import.mailboxes.microsoft.connected_plain', 'dms.inbox.import.mailboxes.microsoft.connected_off', 'dms.inbox.import.mailboxes.microsoft.connected_off_plain',
        'dms.inbox.import.mailboxes.microsoft.support_code', 'dms.inbox.import.mailboxes.microsoft.delete_confirm',
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create()->load('role');
    }

    public function test_the_import_page_offers_the_sign_in_with_microsoft_365_without_the_database(): void
    {
        DB::enableQueryLog();
        DB::flushQueryLog();

        $response = $this->actingAs($this->admin)->get('/inbox/import')->assertOk();

        $this->assertSame([], self::queriesOtherThanTheme(), 'The import page gets its mailboxes, the redirect URI and the origin through the API (P-1).');
        $response->assertSee('<label for="mailbox-auth">Způsob přihlášení</label>', false)
            ->assertSee('<option value="password">Heslo</option>', false)
            ->assertSee('<option value="microsoft">Microsoft 365</option>', false)
            ->assertSee('<label for="mailbox-ms-client-id">ID aplikace (klienta)</label>', false)
            ->assertSee('<label for="mailbox-ms-tenant">ID adresáře (tenanta)</label>', false)
            ->assertSee('<label for="mailbox-ms-mailbox">Adresa schránky (nepovinné)</label>', false)
            ->assertSee('<label for="mailbox-redirect-uri">Adresa přesměrování</label>', false)
            ->assertSee('<input type="text" id="mailbox-redirect-uri" readonly spellcheck="false" :value="redirectUri" aria-describedby="mailbox-redirect-uri-hint">', false)
            ->assertSee('<span class="hint" id="mailbox-redirect-copied" role="status" aria-live="polite" x-text="copied"></span>', false)
            ->assertSee('<div id="mailbox-ms-result" role="status" aria-live="polite">', false)
            ->assertSee('id="mailbox-ms-result-reconnect"', false)
            ->assertSee('id="mailbox-ms-origin-link"', false)
            ->assertSee('id="mailbox-ms-https"', false)
            ->assertSee('id="mailbox-save-connect"', false)
            ->assertSee('data-action="connect"', false)
            ->assertSee('data-mailbox-account', false)
            ->assertSee('data-mailbox-connection', false)
            ->assertSee('Kopírovat')
            ->assertSee('Uložit a připojit')
            ->assertSee('Microsoft Entra')
            ->assertSee('docs/administrace.md');
        $content = (string) $response->getContent();
        if (preg_match('#<ol class="hint" id="mailbox-ms-steps">(.*?)</ol>#s', $content, $steps) !== 1) {
            $this->fail('The form has the guide of Microsoft 365.');
        }
        $this->assertSame(3, substr_count($steps[1], '<li>'), 'The guide has three steps.');
        foreach (self::REMOVED_IDS as $id) {
            $this->assertStringNotContainsString('id="'.$id.'"', $content, "#$id belonged to the removed variant of milestone 30; the form of milestone 33 uses other ids.");
        }
        foreach (['mailbox-ms-client-id', 'mailbox-ms-tenant', 'mailbox-ms-mailbox'] as $field) {
            $this->assertStringContainsString('<div class="field-error" id="'.$field.'-error"', $content, "The error of #$field is next to the field (T18).");
            $this->assertStringContainsString("'$field-error $field-hint'", $content, "#$field names its error and its hint for screen readers (T18).");
        }
        if (preg_match('#<form class="form-panel" id="mailbox-editor".*?</form>#s', $content, $form) !== 1 || preg_match('#<button type="submit"[^>]*>#', $form[0], $first) !== 1) {
            $this->fail('The form of the mailbox has a submit button.');
        }
        $this->assertStringContainsString('id="mailbox-save"', $first[0], 'Enter clicks the first submit button: it is the plain Save, which only a running request disables.');
        $this->assertStringContainsString(':disabled="busy"', $first[0]);
        $this->assertStringContainsString('id="mailbox-ms-mailbox" maxlength="255" autocomplete="off" spellcheck="false" x-model="editor.ms_mailbox"', $content, 'The address of a mailbox of Microsoft 365 is not the login of the password.');
        $this->assertStringContainsString('id="mailbox-username" maxlength="255" autocomplete="off" spellcheck="false" x-model="editor.username"', $content);
        $this->assertStringContainsString("window.addEventListener('pageshow', (event) => { if (event.persisted) this.resume(); });", $content, 'Back from the sign-in of Microsoft frees the page kept by the browser.');
    }

    public function test_the_page_runs_only_scripts_with_the_nonce_and_leaves_for_microsoft_only_by_navigation(): void
    {
        $response = $this->actingAs($this->admin)->get('/inbox/import')->assertOk();
        $content = (string) $response->getContent();

        preg_match_all('/<script\b[^>]*>/', $content, $scripts);
        $this->assertNotSame([], $scripts[0]);
        foreach ($scripts[0] as $tag) {
            $this->assertMatchesRegularExpression('/\bnonce="[^"]+"/', $tag, 'Every script carries the nonce of the CSP.');
        }
        $this->assertSame(1, substr_count($content, 'window.location.assign('), 'The page leaves for the sign-in with Microsoft only by navigation (connect-src and form-action stay self).');
        $this->assertStringContainsString("'/microsoft/start'", $content);
        $this->assertStringNotContainsString('login.microsoftonline.com', $content, 'The address of the sign-in comes from the API at the click, never from the page.');
        $this->assertStringNotContainsString('sessionStorage', $content);
        $this->assertStringNotContainsString('localStorage', $content);
        $this->assertStringNotContainsString('x-html', $content);
    }

    public function test_the_result_of_the_return_is_read_only_through_known_codes_and_cleared_from_the_address(): void
    {
        $content = (string) $this->actingAs($this->admin)->get('/inbox/import')->assertOk()->getContent();

        $start = strpos($content, 'const microsoftReturn');
        $this->assertNotFalse($start);
        $block = substr($content, $start, (int) strpos($content, 'function mailboxes()') - $start);
        $this->assertLessThan(strpos($block, 'query.get('), strpos($block, "window.history.replaceState(null, '', window.location.pathname);"), 'The address is cleared before any parameter is read.');
        if (preg_match("/const known = JSON\\.parse\\('([^']*)'\\);/", $block, $match) !== 1) {
            $this->fail('The page lists the known codes of the return.');
        }
        $known = json_decode((string) json_decode('"'.$match[1].'"'), true);
        $this->assertIsArray($known);
        foreach ([...MailboxErrors::CODES, ...self::RETURN_RESULTS] as $code) {
            $this->assertContains($code, $known, "The import page knows the result $code of the return page.");
        }
        foreach ($known as $code) {
            $this->assertIsString($code);
            foreach (['cs', 'en'] as $locale) {
                $this->assertTrue(Lang::has("dms.inbox.import.mailboxes.errors.$code", $locale, false) || Lang::has("dms.inbox.import.mailboxes.$code", $locale, false), "$code has a text in $locale, so the page never shows a value from the address.");
            }
        }
        $this->assertStringContainsString('/^[1-9][0-9]{0,9}$/.test(mailbox)', $block, 'ms_mailbox is only digits.');
        $this->assertStringContainsString('/^[1-9][0-9]{0,8}$/.test(aadsts)', $block, 'ms_aadsts is only digits.');
        $this->assertStringNotContainsString('innerHTML', $content);
    }

    public function test_the_import_page_in_english(): void
    {
        App::setLocale('en');

        $this->actingAs($this->admin)->get('/inbox/import')->assertOk()
            ->assertSee('<label for="mailbox-auth">Sign-in method</label>', false)
            ->assertSee('<option value="password">Password</option>', false)
            ->assertSee('Application (client) ID')
            ->assertSee('Directory (tenant) ID')
            ->assertSee('Mailbox address (optional)')
            ->assertSee('Redirect URI')
            ->assertSee('Save and connect')
            ->assertSee('Copy')
            ->assertDontSee('Způsob přihlášení')
            ->assertDontSee('Uložit a připojit');
    }

    public function test_every_new_text_exists_in_both_languages(): void
    {
        foreach (self::KEYS as $key) {
            foreach (['cs', 'en'] as $locale) {
                $this->assertTrue(Lang::has($key, $locale, false), "$key in $locale");
                $this->assertIsString(__($key, [], $locale), "$key in $locale is a text");
            }
        }
        $this->assertSame('3 schránky nestahují poštu', trans_choice('dms.dashboard.mailboxes_failing', 3, [], 'cs'));
        $this->assertSame('5 schránek nestahuje poštu', trans_choice('dms.dashboard.mailboxes_failing', 5, [], 'cs'));
        $this->assertSame('3 mailboxes are not fetching mail', trans_choice('dms.dashboard.mailboxes_failing', 3, [], 'en'));
        $this->assertSame('Schránka Faktury nestahuje poštu', __('dms.dashboard.mailboxes_failing_one', ['name' => 'Faktury'], 'cs'));
    }

    public function test_the_dashboard_card_takes_the_failing_mailboxes_from_api_me_and_links_the_import(): void
    {
        DB::enableQueryLog();
        DB::flushQueryLog();

        $response = $this->actingAs($this->admin)->get('/dashboard')->assertOk();

        $this->assertSame([], self::queriesOtherThanTheme(), 'The card reads /api/me through the layout (P-1).');
        $content = (string) $response->getContent();
        $this->assertStringContainsString('<a class="card card-alert" id="dashboard-mailboxes-failing" href="'.route('inbox.import').'#mailboxes" x-data="mailboxesFailing()" x-show="count > 0" x-cloak @dms-me.window="read($event.detail)">', $content);
        $this->assertStringContainsString('data-card="mailboxes-failing"', $content);
        $this->assertStringContainsString('id="dashboard-mailboxes-failing-text"', $content);
        $this->assertStringContainsString('me.meta.mailboxes_failing', $content);
        $this->assertStringNotContainsString("'/admin/mail-accounts'", $content, 'No extra request: the count comes with /api/me.');
        $this->assertStringContainsString('E-mailové schránky', $content);
        $this->assertStringContainsString('Schránka :name nestahuje poštu', $content);
        $this->assertStringContainsString('1 schránka nestahuje poštu', $content);
        $this->assertStringContainsString(':count schránky nestahují poštu', $content);
        $this->assertStringContainsString(':count schránek nestahuje poštu', $content);
        $this->assertSame(4, substr_count($content, 'class="card"'), 'The four cards keep their places and colours; the card of the mailboxes is the last one.');
        $this->assertGreaterThan(strpos($content, 'data-card="documents-week"'), strpos($content, 'id="dashboard-mailboxes-failing"'));

        App::setLocale('en');
        $this->actingAs($this->admin)->get('/dashboard')->assertOk()
            ->assertSee('Mailbox :name is not fetching mail')
            ->assertSee(':count mailboxes are not fetching mail')
            ->assertDontSee('nestahuje');
    }
}
