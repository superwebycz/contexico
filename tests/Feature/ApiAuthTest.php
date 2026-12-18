<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApiAuthTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $extra
     */
    private function login(User $user, string $password = 'secret-pass', array $extra = []): string
    {
        return (string) $this->postJson('/api/login', ['email' => $user->email, 'password' => $password] + $extra)->json('token');
    }

    /**
     * @return array<string, string>
     */
    private function bearer(string $token): array
    {
        return ['Authorization' => "Bearer $token"];
    }

    public function test_health_is_public_and_reports_shape(): void
    {
        $response = $this->getJson('/api/health')->assertOk();

        $response->assertExactJsonStructure(['status', 'app', 'database', 'time']);
        $this->assertSame('ok', $response->json('status'));
        $this->assertSame('ok', $response->json('database'));
        $this->assertSame(config('app.name'), $response->json('app'));
        $this->assertNotFalse(strtotime((string) $response->json('time')));
    }

    public function test_health_reports_503_when_database_is_down(): void
    {
        config(['database.connections.broken' => array_merge(config('database.connections.mariadb'), ['host' => '127.0.0.1', 'port' => 1]), 'database.default' => 'broken']);

        try {
            $this->getJson('/api/health')->assertStatus(503)->assertJson(['status' => 'error', 'database' => 'error']);
        } finally {
            config(['database.default' => 'mariadb']);
            DB::purge('broken');
        }
    }

    public function test_login_returns_token_and_user_without_secrets(): void
    {
        $user = User::factory()->admin()->create(['password' => 'secret-pass']);

        $response = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret-pass'])
            ->assertOk()
            ->assertJsonStructure(['token', 'token_type', 'user' => ['id', 'name', 'email', 'role' => ['id', 'name'], 'is_admin']])
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.is_admin', true)
            ->assertJsonPath('user.role.name', 'Správce')
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('user.remember_token');

        $this->assertStringNotContainsString('secret-pass', (string) $response->getContent());
        $this->assertStringNotContainsString($user->password, (string) $response->getContent());
    }

    public function test_login_stores_hashed_token_with_device_name(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);

        $token = $this->login($user, 'secret-pass', ['device_name' => 'web']);

        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $user->id, 'name' => 'web']);
        $this->assertDatabaseMissing('personal_access_tokens', ['token' => $token]);
    }

    public function test_login_uses_default_token_name_when_device_name_missing(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);

        $this->login($user);

        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'api']);
    }

    public function test_each_login_issues_a_different_token(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);

        $this->assertNotSame($this->login($user), $this->login($user));
        $this->assertDatabaseCount('personal_access_tokens', 2);
    }

    public function test_login_email_lookup_is_case_insensitive(): void
    {
        $user = User::factory()->create(['email' => 'jana@example.test', 'password' => 'secret-pass']);

        $this->postJson('/api/login', ['email' => 'JANA@example.test', 'password' => 'secret-pass'])->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_login_fails_with_wrong_password_and_unknown_email_with_same_error(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);

        $wrongPassword = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'nope']);
        $unknownEmail = $this->postJson('/api/login', ['email' => 'no@one.example.test', 'password' => 'nope']);

        $wrongPassword->assertUnauthorized()->assertJson(['message' => 'Invalid credentials.']);
        $unknownEmail->assertUnauthorized();
        $this->assertSame($wrongPassword->json(), $unknownEmail->json());
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_password_is_case_sensitive(): void
    {
        $user = User::factory()->create(['password' => 'Secret-Pass']);

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret-pass'])->assertUnauthorized();
    }

    public function test_login_does_not_accept_the_stored_hash_as_password(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);

        $this->postJson('/api/login', ['email' => $user->email, 'password' => $user->password])->assertUnauthorized();
    }

    public function test_login_rejects_sql_injection_like_input(): void
    {
        User::factory()->create(['email' => 'a@b.example.test', 'password' => 'secret-pass']);

        $this->postJson('/api/login', ['email' => "a@b.example.test' OR '1'='1", 'password' => "x' OR '1'='1"])->assertUnprocessable();
        $this->postJson('/api/login', ['email' => 'a@b.example.test', 'password' => "' OR '1'='1"])->assertUnauthorized();
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<int, string>}>
     */
    public static function invalidLoginPayloads(): array
    {
        return [
            'empty' => [[], ['email', 'password']],
            'missing password' => [['email' => 'a@b.example.test'], ['password']],
            'missing email' => [['password' => 'x'], ['email']],
            'invalid email format' => [['email' => 'not-an-email', 'password' => 'x'], ['email']],
            'email is array' => [['email' => ['a@b.example.test'], 'password' => 'x'], ['email']],
            'password is array' => [['email' => 'a@b.example.test', 'password' => ['x']], ['password']],
            'email is null' => [['email' => null, 'password' => 'x'], ['email']],
            'password is null' => [['email' => 'a@b.example.test', 'password' => null], ['password']],
            'password empty string' => [['email' => 'a@b.example.test', 'password' => ''], ['password']],
            'device name too long' => [['email' => 'a@b.example.test', 'password' => 'x', 'device_name' => str_repeat('a', 101)], ['device_name']],
            'device name is array' => [['email' => 'a@b.example.test', 'password' => 'x', 'device_name' => ['a']], ['device_name']],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $errors
     */
    #[DataProvider('invalidLoginPayloads')]
    public function test_login_validates_input(array $payload, array $errors): void
    {
        $this->postJson('/api/login', $payload)->assertUnprocessable()->assertJsonValidationErrors($errors);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_accepts_device_name_of_max_length(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret-pass', 'device_name' => str_repeat('a', 100)])->assertOk();
    }

    public function test_login_accepts_form_encoded_body(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);

        $this->post('/api/login', ['email' => $user->email, 'password' => 'secret-pass'], ['Accept' => 'application/json'])->assertOk()->assertJsonStructure(['token']);
    }

    public function test_login_is_rate_limited_after_five_failures(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'a@b.example.test', 'password' => 'x'])->assertUnauthorized();
        }

        $this->postJson('/api/login', ['email' => 'a@b.example.test', 'password' => 'x'])->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_rate_limit_blocks_even_correct_password_once_exceeded(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnauthorized();
        }

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret-pass'])->assertTooManyRequests();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_rate_limit_is_per_email(): void
    {
        $other = User::factory()->create(['password' => 'secret-pass']);

        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/login', ['email' => 'victim@b.example.test', 'password' => 'x']);
        }

        $this->postJson('/api/login', ['email' => $other->email, 'password' => 'secret-pass'])->assertOk();
    }

    public function test_rate_limit_ignores_email_case(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'A@b.example.test', 'password' => 'x']);
        }

        $this->postJson('/api/login', ['email' => 'a@B.example.test', 'password' => 'x'])->assertTooManyRequests();
    }

    public function test_me_requires_valid_token(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
        $this->getJson('/api/me', $this->bearer('invalid'))->assertUnauthorized();
        $this->getJson('/api/me', $this->bearer('1|'.str_repeat('a', 40)))->assertUnauthorized();
        $this->getJson('/api/me', ['Authorization' => 'Token abc'])->assertUnauthorized();
        $this->getJson('/api/me', ['Authorization' => 'Bearer'])->assertUnauthorized();
    }

    public function test_me_does_not_accept_token_in_query_string(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);
        $token = $this->login($user);

        $this->getJson('/api/me?token='.$token)->assertUnauthorized();
        $this->getJson('/api/me?access_token='.$token)->assertUnauthorized();
    }

    public function test_me_returns_exactly_the_public_user_fields(): void
    {
        $user = User::factory()->create(['name' => 'Jana', 'email' => 'jana@example.test', 'password' => 'secret-pass']);

        $this->getJson('/api/me', $this->bearer($this->login($user)))
            ->assertOk()
            ->assertExactJson(['data' => ['id' => $user->id, 'name' => 'Jana', 'email' => 'jana@example.test', 'role' => ['id' => Role::defaultRole()?->id, 'name' => 'Uživatel'], 'is_admin' => false, 'can_process_inbox' => true, 'navigation' => ['document_groups' => []], 'must_change_password' => false, 'locale' => null], 'meta' => ['inbox_new' => 0, 'appearance' => ['theme' => 'teal'], 'locale' => 'cs', 'counterparties_available' => false, 'filter_assistant' => false, 'document_assistant' => false, 'document_filters' => []]]);
    }

    public function test_me_asks_the_modules_once_and_not_at_all_while_they_are_off(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);
        $admin = User::factory()->admin()->create(['password' => 'secret-pass']);
        $userToken = $this->login($user);
        $this->app['auth']->forgetGuards();
        $adminToken = $this->login($admin);
        $this->app['auth']->forgetGuards();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $modules = function () use (&$queries): array {
            return array_values(array_filter($queries, fn (string $sql) => preg_match('/\bfrom [`"]?modules[`"]?/i', $sql) === 1));
        };

        config(['contexico.modules.enabled' => false]);
        foreach ([$userToken, $adminToken] as $token) {
            $this->getJson('/api/me', $this->bearer($token))->assertOk()->assertJsonPath('meta.filter_assistant', false)->assertJsonPath('meta.document_assistant', false);
            $this->app['auth']->forgetGuards();
        }
        $this->assertSame([], $modules(), 'Modules off: no query on modules.');

        config(['contexico.modules.enabled' => true]);
        $this->getJson('/api/me', $this->bearer($userToken))->assertOk()->assertJsonPath('meta.filter_assistant', false)->assertJsonPath('meta.document_assistant', false);
        $this->assertCount(1, $modules());
        $this->app['auth']->forgetGuards();
        $queries = [];
        $this->getJson('/api/me', $this->bearer($adminToken))->assertOk()->assertJsonPath('meta.filter_assistant', false)->assertJsonPath('meta.reports_available', false)->assertJsonPath('meta.document_assistant', false);
        $this->assertCount(1, $modules(), 'One pass over the active modules for reports and the filter assistant.');
    }

    public function test_me_returns_the_owner_of_the_token_only(): void
    {
        $a = User::factory()->create(['password' => 'secret-pass']);
        $b = User::factory()->admin()->create(['password' => 'secret-pass']);
        $tokenA = $this->login($a);
        $this->app['auth']->forgetGuards();
        $tokenB = $this->login($b);
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/me', $this->bearer($tokenA))->assertJsonPath('data.id', $a->id);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me', $this->bearer($tokenB))->assertJsonPath('data.id', $b->id)->assertJsonPath('data.is_admin', true);
    }

    public function test_me_reflects_role_change(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);
        $token = $this->login($user);

        $user->update(['role_id' => Role::administrator()->id]);

        $this->getJson('/api/me', $this->bearer($token))->assertJsonPath('data.is_admin', true)->assertJsonPath('data.role.name', 'Správce');
    }

    public function test_me_fails_after_user_is_deleted(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);
        $token = $this->login($user);

        $user->delete();

        $this->getJson('/api/me', $this->bearer($token))->assertUnauthorized();
    }

    public function test_logout_invalidates_only_the_current_token(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);
        $first = $this->login($user);
        $this->app['auth']->forgetGuards();
        $second = $this->login($user);
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/logout', [], $this->bearer($first))->assertOk()->assertJson(['message' => 'Logged out.']);
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me', $this->bearer($first))->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me', $this->bearer($second))->assertOk();
    }

    public function test_logout_twice_with_same_token_fails_second_time(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);
        $token = $this->login($user);

        $this->postJson('/api/logout', [], $this->bearer($token))->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/logout', [], $this->bearer($token))->assertUnauthorized();
    }

    public function test_logout_requires_token(): void
    {
        $this->postJson('/api/logout')->assertUnauthorized();
        $this->postJson('/api/logout', [], $this->bearer('invalid'))->assertUnauthorized();
    }

    public function test_user_can_log_in_again_after_logout(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);
        $this->postJson('/api/logout', [], $this->bearer($this->login($user)))->assertOk();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/me', $this->bearer($this->login($user)))->assertOk();
    }
}
