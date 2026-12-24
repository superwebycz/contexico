<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SessionAuthTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://spa.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['spa.test']]);
    }

    /**
     * @return array<string, string>
     */
    private function spaHeaders(): array
    {
        return ['Origin' => self::ORIGIN, 'Referer' => self::ORIGIN.'/login'];
    }

    /**
     * @return TestResponse<Response>
     */
    private function spaLogin(User $user, string $password = 'secret-pass'): TestResponse
    {
        return $this->postJson('/api/login', ['email' => $user->email, 'password' => $password], $this->spaHeaders());
    }

    private function newRequest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function sessionCookie(TestResponse $response): string
    {
        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie, 'session cookie was not issued');

        return (string) $cookie->getValue();
    }

    public function test_dashboard_redirects_guests_to_login_on_the_server(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_dashboard_content_is_never_sent_to_guests(): void
    {
        $response = $this->get('/dashboard');

        $response->assertStatus(302);
        $this->assertStringNotContainsString('Dokumenty celkem', (string) $response->getContent());
        $this->assertStringNotContainsString('Poslední aktivita', (string) $response->getContent());
    }

    public function test_dashboard_ignores_bearer_token_in_header_or_query(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);
        $token = (string) $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret-pass'])->json('token');
        $this->app['auth']->forgetGuards();

        $this->get('/dashboard', ['Authorization' => "Bearer $token"])->assertRedirect('/login');
        $this->app['auth']->forgetGuards();
        $this->get('/dashboard?token='.$token)->assertRedirect('/login');
    }

    public function test_dashboard_is_available_to_authenticated_user(): void
    {
        $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()->assertSee('Dokumenty celkem');
    }

    public function test_login_page_redirects_authenticated_user_to_dashboard(): void
    {
        $this->actingAs(User::factory()->create())->get('/login')->assertRedirect('/dashboard');
    }

    public function test_root_sends_guests_through_dashboard_to_login(): void
    {
        User::factory()->create();
        $this->followingRedirects()->get('/')->assertOk()->assertSee('Přihlásit');
    }

    public function test_logout_page_is_public(): void
    {
        $this->get('/logout')->assertOk();
    }

    public function test_stateful_login_creates_session_without_issuing_a_token(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);

        $response = $this->spaLogin($user)->assertOk()->assertJsonPath('user.id', $user->id)->assertJsonMissingPath('token');

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertNotEmpty($this->sessionCookie($response));
    }

    public function test_stateful_session_cookie_is_http_only(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);

        $cookie = $this->spaLogin($user)->getCookie(config('session.cookie'), false);

        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
    }

    public function test_stateful_login_with_wrong_password_creates_no_session_user(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);

        $this->spaLogin($user, 'wrong')->assertUnauthorized();
        $this->app['auth']->forgetGuards();

        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_full_browser_flow_login_dashboard_me_logout(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);
        $session = $this->sessionCookie($this->spaLogin($user));
        $cookieName = (string) config('session.cookie');

        $this->newRequest();
        $this->withCookie($cookieName, $session)->get('/dashboard')->assertOk()->assertSee('Dokumenty celkem');

        $this->newRequest();
        $this->withCookie($cookieName, $session)->getJson('/api/me', $this->spaHeaders())->assertOk()->assertJsonPath('data.id', $user->id);

        $this->newRequest();
        $this->withCookie($cookieName, $session)->postJson('/api/logout', [], $this->spaHeaders())->assertOk();

        $this->newRequest();
        $this->withCookie($cookieName, $session)->get('/dashboard')->assertRedirect('/login');
        $this->newRequest();
        $this->withCookie($cookieName, $session)->getJson('/api/me', $this->spaHeaders())->assertUnauthorized();
    }

    public function test_session_id_is_regenerated_on_login(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);
        $first = $this->sessionCookie($this->spaLogin($user));
        $this->app['auth']->forgetGuards();
        $second = $this->sessionCookie($this->spaLogin($user));

        $this->assertNotSame($first, $second);
    }

    public function test_csrf_is_enforced_for_stateful_api_requests(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);
        $this->app->detectEnvironment(fn () => 'local');

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret-pass'], $this->spaHeaders())->assertStatus(419);
    }

    public function test_requests_from_unlisted_origin_are_not_stateful(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret-pass'], ['Origin' => 'http://evil.test', 'Referer' => 'http://evil.test/'])
            ->assertOk()
            ->assertJsonStructure(['token']);
    }

    public function test_api_me_is_not_available_with_only_a_forged_session_cookie(): void
    {
        $this->withCookie((string) config('session.cookie'), 'forged-session-id')->getJson('/api/me', $this->spaHeaders())->assertUnauthorized();
    }
}
