<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Stavajici-heslo-1';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['email' => 'jana@example.test', 'password' => self::PASSWORD]);
    }

    private function login(string $password = self::PASSWORD): string
    {
        $this->app['auth']->forgetGuards();

        return (string) $this->withHeader('Authorization', '')->postJson('/api/login', ['email' => 'jana@example.test', 'password' => $password])->assertOk()->json('token');
    }

    private function bearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function change(array $overrides = []): array
    {
        return ['current_password' => self::PASSWORD, 'password' => 'Nove-heslo-2026', 'password_confirmation' => 'Nove-heslo-2026', ...$overrides];
    }

    public function test_change_keeps_the_current_access_and_ends_the_others(): void
    {
        config(['session.driver' => 'database']);
        $current = $this->login();
        $other = $this->login();
        DB::table('sessions')->insert(['id' => 'other-session', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);

        $this->bearer($current)->putJson('/api/me/password', self::change())->assertOk()->assertJsonPath('message', __('dms.users.password_changed'));

        $this->bearer($current)->getJson('/api/me')->assertOk();
        $this->bearer($other)->getJson('/api/me')->assertUnauthorized();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->user->id)->count());
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->postJson('/api/login', ['email' => 'jana@example.test', 'password' => self::PASSWORD])->assertUnauthorized();
        $this->login('Nove-heslo-2026');

        $user = $this->user->refresh();
        $this->assertFalse($user->must_change_password);
        $this->assertNotNull($user->password_changed_at);
        $this->assertSame(['user_id' => $user->id], AuditEvent::query()->where('event', AuditEventType::UserPasswordChanged->value)->sole()->context);
        $this->assertSame($user->id, AuditEvent::query()->where('event', AuditEventType::UserPasswordChanged->value)->sole()->actor_id);
    }

    public function test_input_is_validated(): void
    {
        config(['contexico.users.password_change_per_minute' => 100]);
        Sanctum::actingAs($this->user);
        $cases = [
            'current_password' => [self::change(['current_password' => 'spatne-heslo-1']), self::change(['current_password' => null])],
            'password' => [
                self::change(['password' => 'kratke1', 'password_confirmation' => 'kratke1']),
                self::change(['password' => 'bezcislicdlouhe', 'password_confirmation' => 'bezcislicdlouhe']),
                self::change(['password_confirmation' => 'jine-heslo-2026']),
                self::change(['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]),
            ],
        ];

        foreach ($cases as $field => $bodies) {
            foreach ($bodies as $body) {
                $this->putJson('/api/me/password', $body)->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }

        $this->assertTrue(Hash::check(self::PASSWORD, $this->user->refresh()->password));
        $this->putJson('/api/me/password', self::change(['current_password' => 'spatne-heslo-1']))->assertJsonPath('errors.current_password.0', __('dms.users.errors.wrong_current_password'));
        $this->postJson('/api/me/password', self::change())->assertStatus(405);
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->putJson('/api/me/password', self::change())->assertUnauthorized();
    }

    public function test_change_is_rate_limited(): void
    {
        config(['contexico.users.password_change_per_minute' => 2]);
        Sanctum::actingAs($this->user);

        $this->putJson('/api/me/password', self::change(['current_password' => 'spatne-heslo-1']))->assertStatus(422);
        $this->putJson('/api/me/password', self::change(['current_password' => 'spatne-heslo-1']))->assertStatus(422);
        $this->putJson('/api/me/password', self::change())->assertStatus(429);
    }

    public function test_a_temporary_password_allows_only_the_change_sign_out_and_me(): void
    {
        $this->user->forceFill(['must_change_password' => true])->save();
        $token = $this->login();

        $this->bearer($token)->getJson('/api/me')->assertOk()->assertJsonPath('data.must_change_password', true);
        $this->bearer($token)->putJson('/api/me/locale', ['locale' => 'cs'])->assertOk()->assertJsonPath('data.locale', 'cs');
        foreach ([['getJson', '/api/documents'], ['getJson', '/api/users'], ['getJson', '/api/approvals/pending'], ['getJson', '/api/search?q=x']] as [$method, $uri]) {
            $this->bearer($token)->{$method}($uri)->assertForbidden()->assertJsonPath('code', 'password_change_required');
        }

        $this->bearer($token)->putJson('/api/me/password', self::change())->assertOk();
        $this->bearer($token)->getJson('/api/documents')->assertOk();
        $this->bearer($token)->getJson('/api/me')->assertJsonPath('data.must_change_password', false);
    }

    public function test_web_pages_redirect_to_the_password_change_until_it_is_done(): void
    {
        $this->user->forceFill(['must_change_password' => true])->save();
        $this->actingAs($this->user, 'web');

        $this->get('/dashboard')->assertRedirect(route('password.edit'));
        $this->get('/documents')->assertRedirect(route('password.edit'));
        $this->get('/password')->assertOk()->assertSee(__('dms.users.password_forced'));
        $this->get('/logout')->assertOk();

        $this->user->forceFill(['must_change_password' => false])->save();
        $this->actingAs($this->user->refresh(), 'web');
        $this->get('/dashboard')->assertOk();
        $this->get('/password')->assertOk()->assertDontSee(__('dms.users.password_forced'));
    }

    public function test_p21_secrets_never_reach_the_log_the_audit_or_other_responses(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message.json_encode($event->context);
        });
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $created = $this->postJson('/api/admin/users', ['name' => 'Nový', 'email' => 'novy@example.test', 'role' => 'user'])->assertCreated();
        $temporary = (string) $created->json('meta.temporary_password');
        $reset = (string) $this->postJson("/api/admin/users/{$this->user->id}/reset-password")->assertOk()->json('meta.temporary_password');
        $this->postJson('/api/admin/users', ['name' => 'Chyba', 'email' => 'novy@example.test', 'role' => 'user', 'password' => 'Zname-heslo-77'])->assertStatus(422)->assertDontSee('Zname-heslo-77');
        $newUser = User::query()->where('email', 'novy@example.test')->sole();
        $token = $this->login($reset);
        $this->bearer($token)->putJson('/api/me/password', self::change(['current_password' => $reset]))->assertOk()->assertDontSee('Nove-heslo-2026');

        $audit = AuditEvent::query()->get()->toJson();
        $reads = $this->withHeader('Authorization', '')->actingAs($admin)->getJson('/api/admin/users')->getContent().$this->getJson("/api/admin/users/{$newUser->id}")->getContent();
        foreach ([$temporary, $reset, 'Nove-heslo-2026', $newUser->password, $this->user->refresh()->password, $token, explode('|', $token)[1]] as $secret) {
            $this->assertStringNotContainsString($secret, $audit);
            $this->assertStringNotContainsString($secret, implode("\n", $logged));
            $this->assertStringNotContainsString($secret, (string) $reads);
        }
    }
}
