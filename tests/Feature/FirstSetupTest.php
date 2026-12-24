<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\Role;
use App\Models\User;
use App\Settings\AppSettings;
use App\Settings\Locales;
use App\Users\UserAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

/**
 * The first setup in the browser: a fresh installation offers the language and the first administrator, afterwards the
 * page and the API are closed for good.
 */
class FirstSetupTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function finish(array $data = [], array $headers = ['Origin' => 'http://localhost']): TestResponse
    {
        return $this->postJson('/api/setup', [
            'locale' => 'cs', 'name' => ' Jana Správcová ', 'email' => 'jana@example.test',
            'password' => 'Silne-heslo-2026', 'password_confirmation' => 'Silne-heslo-2026', ...$data,
        ], $headers);
    }

    /**
     * @return array<string, string>
     */
    private function systemRoles(): array
    {
        return DB::table('roles')->where('is_system', true)->orderBy('id')->pluck('name_key', 'name')->all();
    }

    public function test_a_fresh_installation_leads_every_visitor_to_the_setup(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/login')->assertRedirect('/setup');
        $this->get('/setup')->assertOk()->assertSee('Vítejte.')->assertSee('id="setup-form"', false)->assertSee("dms.api + '/setup'", false)
            ->assertSee('data-locale="en"', false)->assertSee('name="csrf-token"', false);
        $this->withUnencryptedCookie(Locales::COOKIE, 'en')->get('/setup')->assertOk()->assertSee('<html lang="en"', false)->assertSee('Welcome.');
    }

    public function test_the_setup_creates_the_administrator_signs_in_and_stores_the_language(): void
    {
        $response = $this->finish()->assertCreated()->assertJsonPath('user.email', 'jana@example.test')->assertJsonMissingPath('token');

        $admin = User::query()->sole();
        $this->assertSame(['Jana Správcová', true, true, false, null], [$admin->name, $admin->isAdmin(), $admin->active, $admin->must_change_password, $admin->locale]);
        $this->assertTrue(Hash::check('Silne-heslo-2026', $admin->password));
        $this->assertNotNull($admin->last_login_at);
        $this->assertAuthenticatedAs($admin, 'web');
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertSame('cs', app(AppSettings::class)->defaultLocale());
        $this->assertStringNotContainsString('Silne-heslo-2026', (string) $response->getContent());

        $created = AuditEvent::query()->where('event', AuditEventType::UserCreated->value)->sole();
        $this->assertSame([null, ['user_id' => $admin->id, 'role' => 'Správce', 'generated_password' => false, 'via' => 'setup']], [$created->actor_id, $created->context]);
        $this->assertStringNotContainsString('Silne-heslo-2026', (string) AuditEvent::query()->get()->toJson());
    }

    public function test_the_system_roles_get_their_names_in_the_chosen_language(): void
    {
        $this->assertSame(['Správce' => 'spravce', 'Uživatel' => 'uzivatel'], $this->systemRoles());

        $this->finish(['locale' => 'en'])->assertCreated();

        $this->assertSame(['Administrator' => 'administrator', 'User' => 'user'], $this->systemRoles());
        $this->assertSame('en', app(AppSettings::class)->defaultLocale());
        $this->assertSame('Administrator', AuditEvent::query()->where('event', AuditEventType::UserCreated->value)->sole()->context['role']);
    }

    public function test_a_renamed_role_keeps_its_name(): void
    {
        Role::query()->where('is_system', true)->where('is_admin', false)->sole()->forceFill(['name' => 'Účtárna', 'name_key' => Role::key('Účtárna')])->save();

        $this->finish(['locale' => 'en'])->assertCreated();

        $this->assertSame(['Administrator' => 'administrator', 'Účtárna' => 'uctarna'], $this->systemRoles());
    }

    public function test_the_setup_is_closed_once_somebody_has_an_account(): void
    {
        $user = User::factory()->create();

        $this->get('/setup')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('id="login-submit"', false);
        $this->finish()->assertConflict()->assertJsonPath('code', 'already_set_up');
        $this->finish(['locale' => 'xx', 'password' => ''])->assertConflict();
        $this->assertSame([$user->id], User::query()->pluck('id')->all());
        $this->assertDatabaseCount('settings', 0);
    }

    public function test_a_deactivated_account_also_closes_the_setup(): void
    {
        User::factory()->create(['active' => false]);

        $this->get('/setup')->assertRedirect('/login');
        $this->finish()->assertConflict();
    }

    public function test_the_service_refuses_a_second_first_administrator(): void
    {
        $accounts = app(UserAccounts::class);
        $this->assertTrue($accounts->noneExist());
        $accounts->createFirstAdministrator('Jana', 'jana@example.test', 'Silne-heslo-2026');
        $this->assertFalse($accounts->noneExist());

        $this->expectException(ConflictHttpException::class);
        $accounts->createFirstAdministrator('Petr', 'petr@example.test', 'Silne-heslo-2026');
    }

    public function test_a_request_from_elsewhere_creates_nothing(): void
    {
        foreach ([[], ['Origin' => 'http://jinde.example'], ['Referer' => 'http://jinde.example/setup']] as $headers) {
            $this->finish([], $headers)->assertForbidden()->assertJsonPath('code', 'setup_in_browser_only');
        }

        $this->assertSame(0, User::query()->count());
    }

    public function test_wrong_input_is_explained_and_creates_nothing(): void
    {
        $this->finish(['locale' => 'de', 'name' => '', 'email' => 'jana', 'password' => 'kratke', 'password_confirmation' => 'jine'])
            ->assertUnprocessable()->assertJsonValidationErrors(['locale', 'name' => 'Pole jméno je povinné', 'email', 'password']);
        $this->finish(['password_confirmation' => 'Jine-heslo-2026'])->assertUnprocessable()->assertJsonValidationErrors(['password']);

        $this->assertSame([0, 0], [User::query()->count(), DB::table('settings')->count()]);
        $this->assertSame(['Správce' => 'spravce', 'Uživatel' => 'uzivatel'], $this->systemRoles());
    }

    public function test_attempts_are_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->finish(['password' => 'kratke'])->assertUnprocessable();
        }

        $this->finish()->assertTooManyRequests();
        $this->assertSame(0, User::query()->count());
    }

    public function test_the_browser_may_use_any_address_of_the_instance(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);

        $this->postJson('http://192.168.1.20:8080/api/login', ['email' => $user->email, 'password' => 'secret-pass'], ['Origin' => 'http://192.168.1.20:8080'])
            ->assertOk()->assertJsonMissingPath('token');
        $this->app['auth']->forgetGuards();
        $this->postJson('http://192.168.1.20:8080/api/login', ['email' => $user->email, 'password' => 'secret-pass'], ['Origin' => 'http://jinde.example'])
            ->assertOk()->assertJsonPath('token_type', 'Bearer');
    }
}
