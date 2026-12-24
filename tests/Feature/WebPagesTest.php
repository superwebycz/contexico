<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\SeparatesThemeQuery;
use Tests\TestCase;

class WebPagesTest extends TestCase
{
    use RefreshDatabase, SeparatesThemeQuery;

    /**
     * @return TestResponse<Response>
     */
    private function dashboard(): TestResponse
    {
        return $this->actingAs(User::factory()->create())->get('/dashboard');
    }

    public function test_root_redirects_to_dashboard(): void
    {
        $this->get('/')->assertRedirect('/dashboard');
    }

    public function test_login_page_renders_form(): void
    {
        User::factory()->create();
        $this->get('/login')
            ->assertOk()
            ->assertSee('type="email"', false)
            ->assertSee('type="password"', false)
            ->assertSee('E-mail')
            ->assertSee('Heslo')
            ->assertSee('Přihlásit');
    }

    public function test_login_page_uses_api_endpoint(): void
    {
        User::factory()->create();
        $this->get('/login')->assertSee("dms.api + '/login'", false)->assertDontSee('sessionStorage', false)->assertSee('name="csrf-token"', false);
    }

    public function test_login_page_shows_error_messages_for_known_failures(): void
    {
        User::factory()->create();
        $this->get('/login')
            ->assertSee('Nesprávný e-mail nebo heslo.')
            ->assertSee('Příliš mnoho pokusů')
            ->assertSee('Server není dostupný.');
    }

    public function test_logout_page_calls_api(): void
    {
        $this->get('/logout')
            ->assertOk()
            ->assertSee("dms.api + '/logout'", false)
            ->assertSee('Odhlašuji');
    }

    public function test_logout_script_is_in_x_data_init_not_in_x_init(): void
    {
        $this->get('/logout')->assertSee('async init()', false)->assertDontSee('x-init', false);
    }

    public function test_dashboard_renders_overview_and_navigation(): void
    {
        $this->dashboard()
            ->assertOk()
            ->assertSee('Dokumenty celkem')
            ->assertSee('Čeká na schválení')
            ->assertSee('Poslední aktivita')
            ->assertSee('Odhlásit')
            ->assertSee(config('app.name'));
    }

    public function test_dashboard_navigation_contains_all_planned_sections(): void
    {
        $response = $this->dashboard();

        foreach (['Dashboard', 'Dokumenty', 'Zpracování', 'Ke schválení', 'Katalog', 'Lidé', 'Systém', 'Moduly', 'Typy dokumentů', 'Oddělení', 'Účet'] as $item) {
            $response->assertSee($item);
        }
    }

    public function test_dashboard_fetches_user_from_api_and_redirects_when_api_says_unauthenticated(): void
    {
        $this->dashboard()
            ->assertSee("dms.api + '/me'", false)
            ->assertSee('dms.loginUrl', false)
            ->assertDontSee('sessionStorage', false);
    }

    public function test_dashboard_logout_link_points_to_logout_page(): void
    {
        $this->dashboard()->assertSee('href="'.route('logout').'"', false);
    }

    public function test_dashboard_shows_only_real_data_with_links_to_the_lists(): void
    {
        $this->dashboard()
            ->assertSee(['Dokumenty celkem', 'Čeká na schválení', 'Příchozí k zatřídění', 'Nové tento týden', 'Poslední aktivita', 'Poslední doklady'])
            ->assertSee("'/activity'", false)
            ->assertSee("documentsWeek: () => '/documents?per_page=1&created_after=' + encodeURIComponent(new Date(Date.now() - 7 * 86400000).toISOString()),", false)
            ->assertSee("'/documents?per_page=6'", false)
            ->assertSee('items.slice(0, columns)', false)
            ->assertSee('<a class="card" href="'.route('approvals.index').'"', false)
            ->assertSee('<a class="card" href="'.route('inbox.index').'"', false)
            ->assertDontSee(['ukázka', 'ukázková', 'Připravujeme'])
            ->assertDontSee('data-placeholder', false);
        $this->assertArrayNotHasKey('dashboard_placeholder', config('contexico'), 'No sample data in the interface (milestone 17, part E).');
    }

    public function test_layout_has_language_title_alpine_and_stylesheet(): void
    {
        User::factory()->create();
        $this->get('/login')
            ->assertSee('<html lang="cs" data-theme="teal">', false)
            ->assertSee('<title>Přihlášení – '.config('app.name').'</title>', false)
            ->assertSee('js/alpine-csp-3.17.6.min.js', false)->assertDontSee('cdn.jsdelivr.net', false)
            ->assertSee('css/app.css', false);
    }

    public function test_stylesheet_exists(): void
    {
        $this->assertFileExists(public_path('css/app.css'));
    }

    public function test_pages_do_not_run_any_database_query(): void
    {
        DB::enableQueryLog();
        $this->get('/setup')->assertOk();
        User::factory()->create();
        DB::flushQueryLog();

        foreach (['/login', '/logout'] as $uri) {
            $this->get($uri)->assertOk();
        }

        $this->assertSame(['select exists(select * from `users`) as `exists`'], array_column(self::queriesOtherThanTheme(), 'query'), 'Web layer must not access the database directly; the sign-in page only asks whether anybody has an account (the first setup).');
        $this->assertSame(2, self::themeQueryCount(), 'The only exception: one query per page for the appearance theme and the default language (milestones 17 and 21).');

        $user = User::factory()->create();
        DB::flushQueryLog();
        $this->actingAs($user)->get('/dashboard')->assertOk();

        $this->assertSame([], self::queriesOtherThanTheme(), 'Dashboard must not query the database; data comes from the API.');
        $this->assertSame(1, self::themeQueryCount());
    }

    public function test_pages_do_not_leak_secrets(): void
    {
        foreach (['/setup', '/login', '/logout'] as $uri) {
            if ($uri === '/login') {
                User::factory()->create();
            }
            $content = (string) $this->get($uri)->assertOk()->getContent();
            $this->assertStringNotContainsString((string) config('database.connections.mariadb.password'), $content);
            $this->assertStringNotContainsString((string) config('app.key'), $content);
        }
    }

    public function test_dashboard_page_does_not_leak_secrets(): void
    {
        $content = (string) $this->dashboard()->getContent();

        $this->assertStringNotContainsString((string) config('database.connections.mariadb.password'), $content);
        $this->assertStringNotContainsString((string) config('app.key'), $content);
    }

    public function test_unknown_web_route_returns_404(): void
    {
        $this->get('/neexistuje')->assertNotFound();
    }

    public function test_web_login_and_logout_do_not_accept_post(): void
    {
        $this->post('/login')->assertStatus(405);
        $this->post('/logout')->assertStatus(405);
        $this->post('/dashboard')->assertStatus(405);
    }

    public function test_out_of_scope_pages_do_not_exist(): void
    {
        foreach (['/register', '/documents/1/delete'] as $uri) {
            $this->get($uri)->assertNotFound();
        }
    }
}
