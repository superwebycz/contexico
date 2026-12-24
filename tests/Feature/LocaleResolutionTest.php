<?php

namespace Tests\Feature;

use App\Enums\ModuleStatus;
use App\Http\Middleware\SetRequestLocale;
use App\Models\ApiClient;
use App\Models\Module;
use App\Models\User;
use App\Settings\AppSettings;
use App\Settings\Locales;
use App\Users\UserAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Milestone 21, part A2: the language of a request — the own choice of the user, the cookie of the browser, the default
 * language of the instance; the external API of modules always in the default language.
 */
class LocaleResolutionTest extends TestCase
{
    use RefreshDatabase;

    private const EXT_TOKEN = 'ctx_jazykovy-token-modulu-0123456789abcdefghijklmnopq';

    private function storeDefault(?string $locale): void
    {
        app(AppSettings::class)->set(Request::create('/'), null, AppSettings::DEFAULT_LOCALE, $locale);
    }

    private function userWith(?string $locale): User
    {
        return app(UserAccounts::class)->setLocale(User::factory()->create(), $locale);
    }

    private function meLocale(User $user): mixed
    {
        Sanctum::actingAs($user);

        return $this->getJson('/api/me')->assertOk()->json('meta.locale');
    }

    private function pageLanguage(User $user): string
    {
        $this->app['auth']->forgetGuards();
        $html = (string) $this->actingAs($user)->get('/dashboard')->assertOk()->getContent();

        return preg_match('/<html lang="([^"]*)"/', $html, $match) === 1 ? $match[1] : '';
    }

    public function test_the_own_choice_of_the_user_wins_over_the_cookie_and_the_default(): void
    {
        $this->storeDefault('cs');
        $user = $this->userWith('en');
        $this->withCredentials()->withUnencryptedCookie(Locales::COOKIE, 'cs');

        $this->assertSame('en', $this->meLocale($user));
        $this->assertSame('en', $this->pageLanguage($user));
        $this->assertSame('cs', $this->meLocale(app(UserAccounts::class)->setLocale($user, 'cs')));
    }

    public function test_without_an_own_choice_the_cookie_wins_over_the_default(): void
    {
        $this->storeDefault('en');
        $user = $this->userWith(null);

        $this->withCredentials()->withUnencryptedCookie(Locales::COOKIE, 'cs');
        $this->assertSame('cs', $this->meLocale($user));
        $this->assertSame('cs', $this->pageLanguage($user));

        $this->storeDefault('cs');
        $this->withUnencryptedCookie(Locales::COOKIE, 'en');
        $this->assertSame('en', $this->meLocale($user));
        $this->assertSame('en', $this->pageLanguage($user));
    }

    public function test_without_a_choice_and_a_cookie_the_default_language_of_the_instance_applies(): void
    {
        $user = $this->userWith(null);
        $this->assertSame('cs', $this->meLocale($user), 'Nothing stored: the language of the installation (APP_LOCALE).');

        $this->storeDefault('en');
        $this->assertSame('en', $this->meLocale($user));
        $this->assertSame('en', $this->pageLanguage($user));

        $this->storeDefault(null);
        $this->assertSame('cs', $this->meLocale($user));
    }

    public function test_an_unsupported_cookie_is_ignored(): void
    {
        $this->storeDefault('en');
        $user = $this->userWith(null);
        $this->withCredentials();

        foreach (['CS', 'cs-CZ', 'cs_CZ', ' cs', 'de', ''] as $value) {
            $this->withUnencryptedCookie(Locales::COOKIE, $value);
            $this->assertSame('en', $this->meLocale($user), "Cookie '$value'");
            $this->assertSame('en', $this->pageLanguage($user), "Cookie '$value'");
        }
    }

    public function test_the_cookie_is_read_unencrypted_and_an_encrypted_value_is_ignored(): void
    {
        User::factory()->create();
        $this->withUnencryptedCookie(Locales::COOKIE, 'en')->get('/login')->assertOk()->assertSee('<html lang="en"', false);

        $this->unencryptedCookies = [];
        $this->withCookie(Locales::COOKIE, 'en')->get('/login')->assertOk()->assertSee('<html lang="cs"', false);
        $this->withCredentials();
        $this->assertSame('cs', $this->meLocale($this->userWith(null)), 'An encrypted value is never decrypted: the browser writes the cookie.');
    }

    public function test_a_json_request_sends_the_cookie_only_with_credentials(): void
    {
        $user = $this->userWith(null);
        $this->withUnencryptedCookie(Locales::COOKIE, 'en');

        $this->assertSame('cs', $this->meLocale($user));
        $this->withCredentials();
        $this->assertSame('en', $this->meLocale($user));
    }

    public function test_the_external_api_answers_in_the_default_language_of_the_instance(): void
    {
        $module = (new Module)->forceFill(['slug' => 'jazyk', 'name' => 'Jazyk', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => [], 'granted_events' => []]);
        $module->save();
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'Jazyk', 'token_prefix' => 'ctx_jazykovy', 'token_hash' => hash('sha256', self::EXT_TOKEN), 'scopes' => ['documents:create']])->save();
        $ext = fn () => $this->withHeader('Authorization', 'Bearer '.self::EXT_TOKEN)->postJson('/api/ext/v1/documents', [])->assertUnprocessable()->json('error.fields.name.0');

        $this->withCredentials()->withUnencryptedCookie(Locales::COOKIE, 'en');
        $this->assertSame('Pole název je povinné.', $ext(), 'The cookie of a browser never reaches a module.');

        $this->storeDefault('en');
        $this->withUnencryptedCookie(Locales::COOKIE, 'cs');
        $this->assertSame('The name field is required.', $ext());
    }

    public function test_a_token_of_a_user_with_english_gets_english_messages_of_fields_and_of_the_account_check(): void
    {
        $english = $this->userWith('en');
        $czech = $this->userWith(null);
        $send = function (User $user, string $method, string $uri) {
            $this->app['auth']->forgetGuards();

            return $this->withHeader('Authorization', 'Bearer '.$user->createToken('test')->plainTextToken)->json($method, $uri);
        };

        $send($english, 'POST', '/api/documents')->assertUnprocessable()->assertJsonPath('errors.name.0', 'The name field is required.');
        $send($czech, 'POST', '/api/documents')->assertUnprocessable()->assertJsonPath('errors.name.0', 'Pole název je povinné.');

        $english->forceFill(['must_change_password' => true])->save();
        $send($english, 'GET', '/api/documents')->assertForbidden()->assertJsonPath('message', trans('dms.auth.password_change_required', [], 'en'));

        $english->forceFill(['must_change_password' => false, 'active' => false])->save();
        $message = $send($english, 'GET', '/api/documents')->assertUnauthorized()->json('message');
        $this->assertSame(trans('dms.auth.deactivated', [], 'en'), $message);
        $this->assertNotSame(trans('dms.auth.deactivated', [], 'cs'), $message);
    }

    public function test_two_requests_of_one_test_each_start_from_the_language_of_the_installation(): void
    {
        $this->assertSame('en', $this->meLocale($this->userWith('en')));
        $this->assertSame(['cs', 'cs'], [app()->getLocale(), config('app.locale')], 'terminate() restores the language of the installation.');

        $this->assertSame('cs', $this->meLocale($this->userWith(null)));
    }

    public function test_a_language_set_before_the_request_stays_the_language_of_the_installation(): void
    {
        app()->setLocale('en');

        $this->assertSame('en', $this->meLocale($this->userWith(null)));
        $this->assertSame('en', app()->getLocale());
        $this->assertSame('cs', $this->meLocale($this->userWith('cs')));
        $this->assertSame('en', app()->getLocale());
    }

    public function test_the_language_of_the_installation_outside_a_request_comes_from_the_configuration(): void
    {
        foreach (['cs' => 'cs', 'en' => 'en', 'de' => 'en', 'cs-CZ' => 'en'] as $configured => $expected) {
            config(['app.locale' => $configured]);
            $this->assertSame($expected, Locales::installLocale(), "APP_LOCALE=$configured");
        }

        app()->setLocale('en');
        (new SetRequestLocale(app(AppSettings::class)))->terminate(Request::create('/'), new Response);
        $this->assertSame('en', app()->getLocale(), 'A request the middleware did not handle restores nothing.');
    }

    public function test_the_health_check_reads_no_setting(): void
    {
        DB::enableQueryLog();

        $this->getJson('/api/health')->assertOk();

        $this->assertSame([], DB::getQueryLog(), 'Without a user and a cookie the language would come from the settings; the health check must answer even when the database is down.');
    }
}
