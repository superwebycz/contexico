<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\InboxItemStatus;
use App\Models\AuditEvent;
use App\Models\InboxItem;
use App\Models\Role;
use App\Models\User;
use App\Users\UserAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Concerns\BuildsInbox;
use Tests\TestCase;

class UserAdminTest extends TestCase
{
    use BuildsInbox, RefreshDatabase;

    private User $admin;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['name' => 'Správce', 'email' => 'spravce@example.test']);
        $this->user = User::factory()->create(['name' => 'Jana Nováková', 'email' => 'jana@example.test', 'password' => 'Puvodni-heslo-1']);
    }

    private function asAdmin(): static
    {
        Sanctum::actingAs($this->admin);

        return $this;
    }

    private function token(User $user, string $password): string
    {
        $this->app['auth']->forgetGuards();

        return (string) $this->postJson('/api/login', ['email' => $user->email, 'password' => $password, 'device_name' => 'test'])->assertOk()->json('token');
    }

    private function bearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function item(string $name, User $assignee, InboxItemStatus $status): InboxItem
    {
        $item = $this->newItem($name);
        $item->forceFill(['assigned_to' => $assignee->id, 'status' => $status])->save();

        return $item;
    }

    public function test_every_endpoint_is_admin_only(): void
    {
        $id = $this->user->id;
        $endpoints = [
            ['getJson', '/api/admin/users'], ['postJson', '/api/admin/users'], ['getJson', "/api/admin/users/$id"], ['putJson', "/api/admin/users/$id"],
            ['getJson', "/api/admin/users/$id/impact"], ['postJson', "/api/admin/users/$id/deactivate"], ['postJson', "/api/admin/users/$id/reactivate"],
            ['postJson', "/api/admin/users/$id/reset-password"], ['getJson', '/api/admin/approvals/stuck'],
        ];

        Sanctum::actingAs($this->user);
        foreach ($endpoints as [$method, $uri]) {
            $this->{$method}($uri)->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        foreach ($endpoints as [$method, $uri]) {
            $this->withHeader('Authorization', '')->{$method}($uri)->assertUnauthorized();
        }

        $this->asAdmin()->deleteJson("/api/admin/users/$id")->assertStatus(405);
        $this->asAdmin()->getJson('/api/admin/users/999999')->assertNotFound();
        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_admin_creates_a_user_with_a_temporary_password_shown_once(): void
    {
        $response = $this->asAdmin()->postJson('/api/admin/users', ['name' => 'Petr Dvořák', 'email' => ' petr@example.test ', 'role' => 'user'])
            ->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $temporary = (string) $response->json('meta.temporary_password');
        $created = User::query()->where('email', 'petr@example.test')->sole();

        $this->assertSame((int) config('contexico.users.temp_password_length'), strlen($temporary));
        $this->assertMatchesRegularExpression('/[A-Za-z]/', $temporary);
        $this->assertMatchesRegularExpression('/\d/', $temporary);
        $this->assertTrue(Hash::check($temporary, $created->password));
        $this->assertTrue($created->must_change_password);
        $this->assertTrue($created->active);
        $this->assertSame(['id', 'name', 'email', 'role', 'is_admin', 'active', 'deactivated_at', 'must_change_password', 'last_login_at', 'password_changed_at', 'created_at'], array_keys($response->json('data')));
        $this->assertSame([['id' => Role::defaultRole()?->id, 'name' => 'Uživatel'], false], [$response->json('data.role'), $response->json('data.is_admin')]);

        $reads = (string) $this->asAdmin()->getJson("/api/admin/users/$created->id")->assertOk()->getContent().$this->asAdmin()->getJson('/api/admin/users')->getContent();
        $this->assertStringNotContainsString($temporary, $reads, 'Returned only in the creating response.');
        $this->assertStringNotContainsString($created->password, $reads, 'Never the hash.');

        $event = AuditEvent::query()->where('event', AuditEventType::UserCreated->value)->sole();
        $this->assertSame(['user_id' => $created->id, 'role' => 'Uživatel', 'generated_password' => true], $event->context);
        $this->assertSame($this->admin->id, $event->actor_id);
        $this->token($created, $temporary);
    }

    public function test_admin_may_set_the_password_which_must_meet_the_rules(): void
    {
        $this->asAdmin()->postJson('/api/admin/users', ['name' => 'Eva', 'email' => 'eva@example.test', 'role' => 'admin', 'password' => 'Silne-heslo-42'])
            ->assertCreated()->assertJsonPath('meta.temporary_password', null)->assertJsonPath('data.is_admin', true)->assertJsonPath('data.role.name', 'Správce');
        $this->assertTrue(User::query()->where('email', 'eva@example.test')->sole()->must_change_password);

        foreach (['kratke1', 'jenpismenadlouhe', '1234567890123'] as $weak) {
            $this->asAdmin()->postJson('/api/admin/users', ['name' => 'X', 'email' => 'x@example.test', 'role' => 'user', 'password' => $weak])
                ->assertStatus(422)->assertJsonValidationErrors('password');
        }
    }

    public function test_input_is_validated_and_the_email_is_unique_regardless_of_case(): void
    {
        $cases = [
            'email' => [['name' => 'A', 'email' => 'JANA@example.test', 'role' => 'user'], ['name' => 'A', 'email' => 'neplatny', 'role' => 'user'], ['name' => 'A', 'role' => 'user']],
            'name' => [['email' => 'a@example.test', 'role' => 'user'], ['name' => str_repeat('a', 256), 'email' => 'a@example.test', 'role' => 'user']],
            'role_id' => [['name' => 'A', 'email' => 'a@example.test', 'role' => 'superadmin'], ['name' => 'A', 'email' => 'a@example.test', 'role_id' => 999999], ['name' => 'A', 'email' => 'a@example.test', 'role_id' => 'spravce']],
        ];

        foreach ($cases as $field => $bodies) {
            foreach ($bodies as $body) {
                $this->asAdmin()->postJson('/api/admin/users', $body)->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }

        $this->asAdmin()->putJson("/api/admin/users/{$this->admin->id}", ['name' => 'Správce', 'email' => 'Jana@Example.test', 'role' => 'admin'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertSame(2, User::query()->count());
    }

    public function test_list_filters_and_pages(): void
    {
        User::factory()->inactive()->create(['name' => 'Bývalý', 'email' => 'byvaly@example.test']);

        $names = fn (string $query) => array_column($this->asAdmin()->getJson('/api/admin/users'.$query)->assertOk()->json('data'), 'name');

        $this->assertSame(['Bývalý', 'Jana Nováková', 'Správce'], $names(''));
        $this->assertSame(['Jana Nováková'], $names('?q=novakova'), 'Search ignores case and accents.');
        $this->assertSame(['Bývalý'], $names('?q=BYV'), 'Word prefixes.');
        $this->assertSame(['Jana Nováková'], $names('?q=jana@'));
        $this->assertSame(['Správce'], $names('?role_id='.Role::administrator()->id));
        $this->asAdmin()->getJson('/api/admin/users?role_id=999999')->assertStatus(422);
        $this->assertSame(['Bývalý'], $names('?active=0'));
        $this->assertSame(['Jana Nováková', 'Správce'], $names('?active=1'));
        $this->assertSame(['Jana Nováková'], $names('?per_page=1&page=2'));
        $this->asAdmin()->getJson('/api/admin/users?per_page=1000')->assertStatus(422);
        $this->asAdmin()->getJson('/api/admin/users?active=ano')->assertStatus(422);
    }

    public function test_update_changes_name_email_and_role_with_audit(): void
    {
        $this->asAdmin()->putJson("/api/admin/users/{$this->user->id}", ['name' => 'Jana Svobodová', 'email' => 'jana.s@example.test', 'role' => 'admin'])
            ->assertOk()->assertJsonPath('data.is_admin', true)->assertJsonPath('data.role.id', Role::administrator()->id)->assertJsonPath('data.email', 'jana.s@example.test');

        $this->assertSame(['user_id' => $this->user->id, 'fields' => ['name', 'email']], AuditEvent::query()->where('event', AuditEventType::UserUpdated->value)->sole()->context);
        $this->assertSame(['user_id' => $this->user->id, 'from' => 'Uživatel', 'to' => 'Správce', 'from_role_id' => Role::defaultRole()?->id, 'to_role_id' => Role::administrator()->id], AuditEvent::query()->where('event', AuditEventType::UserRoleChanged->value)->sole()->context);

        Sanctum::actingAs($this->user->refresh());
        $this->getJson('/api/admin/users')->assertOk();
    }

    public function test_nobody_changes_their_own_role_and_the_last_active_admin_keeps_the_role(): void
    {
        User::factory()->admin()->create();
        $this->asAdmin()->putJson("/api/admin/users/{$this->admin->id}", ['name' => 'Správce', 'email' => 'spravce@example.test', 'role_id' => Role::defaultRole()?->id])
            ->assertStatus(409)->assertJsonPath('message', __('dms.users.errors.own_role'));
        $this->asAdmin()->putJson("/api/admin/users/{$this->admin->id}", ['name' => 'Správce Nový', 'email' => 'spravce@example.test', 'role_id' => Role::administrator()->id])->assertOk();
        $this->assertTrue($this->admin->refresh()->isAdmin());

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage(__('dms.users.errors.last_admin'));
        $lone = User::factory()->admin()->create();
        User::query()->whereKeyNot($lone->id)->update(['active' => false]);
        app(UserAccounts::class)->update(Request::create('/'), $lone, ['name' => $lone->name, 'email' => $lone->email, 'role_id' => (int) Role::defaultRole()?->id]);
    }

    public function test_a_new_user_gets_the_role_user_unless_the_administrator_chooses_another(): void
    {
        $referent = Role::query()->create(['name' => 'Referent', 'name_key' => 'referent']);

        $this->asAdmin()->postJson('/api/admin/users', ['name' => 'Bez role', 'email' => 'bez@example.test'])->assertCreated()->assertJsonPath('data.role.name', 'Uživatel');
        $this->asAdmin()->postJson('/api/admin/users', ['name' => 'Referentka', 'email' => 'referentka@example.test', 'role_id' => $referent->id])->assertCreated()
            ->assertJsonPath('data.role', ['id' => $referent->id, 'name' => 'Referent'])->assertJsonPath('data.is_admin', false);
        $this->asAdmin()->putJson("/api/admin/users/{$this->user->id}", ['name' => 'Jana Nováková', 'email' => 'jana@example.test', 'role_id' => $referent->id])->assertOk();
        $this->assertSame($referent->id, $this->user->refresh()->role_id);
    }

    public function test_admin_cannot_deactivate_or_reset_themselves(): void
    {
        $this->asAdmin()->postJson("/api/admin/users/{$this->admin->id}/deactivate")->assertStatus(409)->assertJsonPath('message', __('dms.users.errors.self_deactivation'));
        $this->asAdmin()->postJson("/api/admin/users/{$this->admin->id}/reset-password")->assertStatus(409)->assertJsonPath('message', __('dms.users.errors.self_reset'));
        $this->assertTrue($this->admin->refresh()->active);
    }

    public function test_another_admin_is_deactivated_only_while_an_active_admin_remains(): void
    {
        $second = User::factory()->admin()->create();

        $this->asAdmin()->postJson("/api/admin/users/{$second->id}/deactivate")->assertOk()->assertJsonPath('data.active', false);

        Sanctum::actingAs($second->refresh());
        $this->postJson("/api/admin/users/{$this->admin->id}/deactivate")->assertUnauthorized();
    }

    public function test_deactivation_blocks_sign_in_tokens_and_sessions_at_once(): void
    {
        config(['session.driver' => 'database']);
        $token = $this->token($this->user, 'Puvodni-heslo-1');
        $this->bearer($token)->getJson('/api/documents')->assertOk();
        DB::table('sessions')->insert(['id' => 'jana-session', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);
        DB::table('sessions')->insert(['id' => 'admin-session', 'user_id' => $this->admin->id, 'payload' => '', 'last_activity' => time()]);

        $this->withHeader('Authorization', '')->asAdmin()->postJson("/api/admin/users/{$this->user->id}/deactivate")->assertOk();

        $this->assertSame(0, $this->user->tokens()->count());
        $this->assertSame(['admin-session'], DB::table('sessions')->pluck('id')->all());
        $this->bearer($token)->getJson('/api/documents')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->postJson('/api/login', ['email' => 'jana@example.test', 'password' => 'Puvodni-heslo-1'])
            ->assertForbidden()->assertJsonPath('message', __('dms.auth.deactivated'));
        $this->postJson('/api/login', ['email' => 'jana@example.test', 'password' => 'spatne-heslo'])->assertUnauthorized()->assertJsonMissing(['message' => __('dms.auth.deactivated')]);
    }

    public function test_an_open_session_stops_working_on_the_next_request(): void
    {
        $this->actingAs($this->user, 'web');
        $this->getJson('/api/documents')->assertOk();
        $this->user->forceFill(['active' => false])->save();

        $this->actingAs(User::query()->findOrFail($this->user->id), 'web');
        $this->getJson('/api/documents')->assertUnauthorized()->assertJsonPath('code', 'account_deactivated');

        $this->actingAs(User::query()->findOrFail($this->user->id), 'web');
        $this->get('/dashboard')->assertRedirect(route('login'));
    }

    public function test_impact_counts_and_deactivation_unassigns_new_items_only(): void
    {
        $other = User::factory()->create();
        $new = $this->item('a.pdf', $this->user, InboxItemStatus::New);
        $converted = $this->item('b.pdf', $this->user, InboxItemStatus::Converted);
        $this->item('c.pdf', $other, InboxItemStatus::New);

        $impact = $this->asAdmin()->getJson("/api/admin/users/{$this->user->id}/impact")->assertOk()->json('data');
        $this->assertSame(['sole_approver_steps' => 0, 'shared_approver_steps' => 0, 'workflow_levels' => 0, 'workflow_levels_without_approver' => 0, 'inbox_items' => 1, 'classification_rules' => 0], $impact);

        $this->asAdmin()->postJson("/api/admin/users/{$this->user->id}/deactivate")->assertOk();

        $this->assertNull($new->refresh()->assigned_to);
        $this->assertSame($this->user->id, $converted->refresh()->assigned_to, 'History stays.');
        $unassigned = AuditEvent::query()->where('event', AuditEventType::UserUnassignedOnDeactivation->value)->sole();
        $this->assertNull($unassigned->actor_id, 'A system event.');
        $this->assertSame(['user_id' => $this->user->id, 'item_id' => $new->id], $unassigned->context);
        $this->assertSame(['user_id' => $this->user->id, ...$impact], AuditEvent::query()->where('event', AuditEventType::UserDeactivated->value)->sole()->context);

        $this->asAdmin()->postJson("/api/admin/users/{$this->user->id}/deactivate")->assertOk();
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::UserDeactivated->value)->count(), 'Deactivating again changes nothing.');
    }

    public function test_reactivation_restores_access_only(): void
    {
        $item = $this->item('a.pdf', $this->user, InboxItemStatus::New);
        $this->asAdmin()->postJson("/api/admin/users/{$this->user->id}/deactivate")->assertOk();

        $this->asAdmin()->postJson("/api/admin/users/{$this->user->id}/reactivate")->assertOk()->assertJsonPath('data.active', true)->assertJsonPath('data.deactivated_at', null);

        $this->assertNull($item->refresh()->assigned_to);
        $this->token($this->user, 'Puvodni-heslo-1');
        $this->assertNotNull($this->user->refresh()->last_login_at);
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::UserReactivated->value)->count());
    }

    public function test_reset_password_returns_a_new_temporary_password_once_and_signs_the_user_out(): void
    {
        $token = $this->token($this->user, 'Puvodni-heslo-1');

        $response = $this->withHeader('Authorization', '')->asAdmin()->postJson("/api/admin/users/{$this->user->id}/reset-password")
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.must_change_password', true);
        $temporary = (string) $response->json('meta.temporary_password');

        $this->bearer($token)->getJson('/api/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->postJson('/api/login', ['email' => 'jana@example.test', 'password' => 'Puvodni-heslo-1'])->assertUnauthorized();
        $this->token($this->user, $temporary);
        $this->assertSame(['user_id' => $this->user->id], AuditEvent::query()->where('event', AuditEventType::UserPasswordReset->value)->sole()->context);
    }

    public function test_users_lookup_offers_only_active_users_unless_inactive_are_asked_for(): void
    {
        $gone = User::factory()->inactive()->create(['name' => 'Bývalý']);
        Sanctum::actingAs($this->user);

        $this->assertNotContains($gone->id, array_column($this->getJson('/api/users')->assertOk()->json('data'), 'id'));
        $all = $this->getJson('/api/users?include_inactive=1')->assertOk()->json('data');
        $this->assertContains(['id' => $gone->id, 'name' => 'Bývalý', 'active' => false], $all);
        $this->assertSame([['id', 'name', 'active']], array_values(array_unique(array_map(array_keys(...), $all), SORT_REGULAR)), 'Never e-mails for non-admins.');
        $this->getJson('/api/users?include_inactive=yes')->assertStatus(422);
    }

    public function test_secret_endpoints_are_rate_limited(): void
    {
        config(['contexico.users.secrets_per_minute' => 1]);
        $other = User::factory()->create();

        $this->asAdmin()->postJson("/api/admin/users/{$this->user->id}/reset-password")->assertOk();
        $this->asAdmin()->postJson("/api/admin/users/{$other->id}/reset-password")->assertStatus(429);
    }

    public function test_an_incoming_item_is_assigned_only_to_an_active_user(): void
    {
        $item = $this->newItem('a.pdf');
        $gone = User::factory()->inactive()->create();

        $this->asAdmin()->postJson("/api/inbox/$item->id/assign", ['user_id' => $gone->id])->assertStatus(422)->assertJsonValidationErrors('user_id');
        $this->asAdmin()->postJson("/api/inbox/$item->id/assign", ['user_id' => $this->user->id])->assertOk();
    }

    public function test_pages_users_for_admins_and_password_for_everyone(): void
    {
        $this->actingAs($this->user, 'web')->get('/users')->assertForbidden();
        $this->actingAs($this->user, 'web')->get('/password')->assertOk()->assertSee("'/me/password'", false);
        $this->actingAs($this->admin, 'web')->get('/users')->assertOk()->assertSee("'/admin/users", false)->assertSee(__('dms.users.stuck_title'));
        $this->actingAs($this->admin, 'web')->get('/dashboard')->assertSee(__('dms.nav.users'))->assertSee(__('dms.nav.password'));
    }

    public function test_migration_adds_the_account_columns_without_touching_passwords(): void
    {
        $this->assertTrue(Schema::hasColumns('users', ['active', 'deactivated_at', 'must_change_password', 'password_changed_at', 'last_login_at']));
        $hash = $this->user->password;
        DB::table('users')->insert(['name' => 'Starý', 'email' => 'stary@example.test', 'password' => 'hash', 'role_id' => Role::defaultRole()?->id, 'created_at' => now(), 'updated_at' => now()]);
        $old = DB::table('users')->where('email', 'stary@example.test')->sole();

        $this->assertSame([1, 0, null], [(int) $old->active, (int) $old->must_change_password, $old->deactivated_at], 'Defaults for existing users.');
        $this->assertSame($hash, $this->user->refresh()->password);
        $this->assertContains('users_active_index', array_column(Schema::getIndexes('users'), 'name'));
    }
}
