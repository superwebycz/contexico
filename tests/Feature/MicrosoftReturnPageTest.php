<?php

namespace Tests\Feature;

use App\MailImport\MicrosoftSignIn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Tests\Concerns\SeparatesThemeQuery;
use Tests\TestCase;

class MicrosoftReturnPageTest extends TestCase
{
    use RefreshDatabase, SeparatesThemeQuery;

    private const CODE = 'Return-code-M33-B1-0001';

    private const STATE = 'Return-state-M33-B1-0001';

    private const ADDRESS = '/inbox/import/microsoft?code='.self::CODE.'&state='.self::STATE.'&iss=http%3A%2F%2F127.0.0.1%3A9911&session_state=Return-session-M33';

    public function test_the_page_answers_without_a_session_of_contexico_and_keeps_neither_the_code_nor_the_state(): void
    {
        $response = $this->get(self::ADDRESS)->assertOk();

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString("connect-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
        $content = (string) $response->getContent();
        foreach ([self::CODE, self::STATE, 'Return-session-M33'] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
        $previous = (string) $this->app['session']->previousUrl();
        $this->assertStringEndsWith('/inbox/import/microsoft', $previous, 'The session remembers the page without its address of Microsoft.');
        $this->assertStringNotContainsString(self::CODE, (string) json_encode($this->app['session']->all()));
        $this->assertSame([], $this->app['request']->query->all());

        $response->assertSee('<title>Připojení k Microsoft 365 – '.config('app.name').'</title>', false)
            ->assertSee('<div id="ms-return-status" role="status" aria-live="polite"><p>Dokončuji připojení schránky k Microsoft 365…</p></div>', false)
            ->assertSee('<p id="ms-return-sign-in" hidden><a class="btn" href="'.route('login').'">Přihlásit se</a></p>', false)
            ->assertSee('name="csrf-token"', false);
    }

    public function test_a_signed_in_administrator_gets_the_same_page_and_the_page_queries_only_the_theme(): void
    {
        $admin = User::factory()->admin()->create()->load('role');
        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->get(self::ADDRESS)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->actingAs($admin)->get(self::ADDRESS)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertSame([], self::queriesOtherThanTheme(), 'The return page gets no data from the database (P-1).');
        $this->assertSame(2, self::themeQueryCount());
    }

    public function test_the_first_script_of_the_page_takes_the_answer_clears_the_address_and_completes_through_the_api(): void
    {
        $content = (string) $this->get(self::ADDRESS)->assertOk()->getContent();
        $head = substr($content, 0, (int) strpos($content, '</head>'));
        preg_match_all('/<script\b[^>]*>/', $head, $scripts, PREG_OFFSET_CAPTURE);
        $this->assertCount(2, $scripts[0]);
        $this->assertStringNotContainsString(' src=', $scripts[0][0][0], 'The first script of the head is the inline one of the return.');
        $this->assertStringContainsString('alpine', $scripts[0][1][0]);
        $script = substr($head, $scripts[0][0][1], (int) strpos($head, '</script>', $scripts[0][0][1]) - $scripts[0][0][1]);

        $clear = strpos($script, "window.history.replaceState(null, '', window.location.pathname);");
        $send = strpos($script, 'fetch(');
        $this->assertNotFalse($clear);
        $this->assertNotFalse($send);
        $this->assertLessThan($send, $clear, 'The address is cleared before anything is sent.');
        $this->assertSame(1, substr_count($script, 'window.location.search'), 'The address is read once.');
        foreach (["query.get('state')", "query.get('code')", "query.get('error')", "query.get('error_description')"] as $read) {
            $this->assertStringContainsString($read, $script);
        }
        $this->assertSame(4, substr_count($script, 'query.get('), 'Other parameters (iss, session_state) are ignored.');
        foreach ([Js::from(url('/api/admin/mail-accounts/microsoft/complete')), "method: 'POST'", "referrerPolicy: 'same-origin'", "'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content",
            'response.status === 401 || response.status === 419', 'window.location.replace(importUrl', Js::from(route('inbox.import')), '/\bAADSTS(\d{1,9})\b/'] as $piece) {
            $this->assertStringContainsString((string) $piece, $script);
        }
        $this->assertStringContainsString((string) Js::from(__('dms.inbox.import.mailboxes.errors.session_expired')), $script);
        foreach (['localStorage', 'sessionStorage', 'document.cookie', 'window.dms', 'location.href ='] as $never) {
            $this->assertStringNotContainsString($never, $script);
        }
    }

    public function test_the_page_follows_the_language(): void
    {
        App::setLocale('en');

        $this->get(self::ADDRESS)->assertOk()->assertSee('<title>Connecting to Microsoft 365 – '.config('app.name').'</title>', false)
            ->assertSee('Connecting the mailbox to Microsoft 365…')->assertSee('Sign in')->assertDontSee('Dokončuji');
    }

    public function test_the_page_is_the_redirect_address_takes_no_post_and_other_pages_keep_their_referrer_policy(): void
    {
        $this->assertSame(MicrosoftSignIn::REDIRECT_PATH, route('inbox.import.microsoft', [], false));
        $this->post(self::ADDRESS)->assertStatus(405);
        $admin = User::factory()->admin()->create();
        $this->get('/login')->assertOk()->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->actingAs($admin, 'web')->get('/inbox/import')->assertOk()->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }
}
