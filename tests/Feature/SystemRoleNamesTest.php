<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\Role;
use App\Models\User;
use App\Roles\RoleNames;
use App\Users\UserAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Milestone 21, part A5: the system roles in the language of the reader — Správce always, Uživatel until the
 * administrator renames it; their names in every language are reserved, and saving the form of Uživatel in another
 * language does not rename it.
 */
class SystemRoleNamesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Role $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['name' => 'Jana Správcová']);
        $this->user = Role::defaultRole() ?? throw new \RuntimeException('The system role Uživatel is missing.');
    }

    private function reading(?string $locale): void
    {
        app(UserAccounts::class)->setLocale($this->admin, $locale);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->admin);
    }

    /**
     * The name of the role in /api/admin/roles, in /api/admin/roles/{role}, in the users of the administration and in
     * /api/me of a member, all four must agree.
     */
    private function shown(Role $role): string
    {
        $member = User::query()->where('role_id', $role->id)->orderBy('id')->first() ?? User::factory()->create(['role_id' => $role->id]);
        $list = collect((array) $this->getJson('/api/admin/roles')->assertOk()->json('data'))->firstWhere('id', $role->id);
        $this->assertIsArray($list);
        $single = $this->getJson("/api/admin/roles/$role->id")->assertOk()->json('data.name');
        $users = collect((array) $this->getJson('/api/admin/users?per_page=100')->assertOk()->json('data'))->firstWhere('id', $member->id);
        $this->assertIsArray($users);

        $reader = $this->admin->locale;
        app(UserAccounts::class)->setLocale($member, $reader);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($member);
        $me = $this->getJson('/api/me')->assertOk()->json('data.role.name');
        $this->reading($reader);

        $this->assertSame([$list['name'], $list['name'], $list['name']], [$single, $users['role']['name'], $me], 'Every place shows the same name.');

        return (string) $list['name'];
    }

    private function installedInEnglish(): void
    {
        DB::table('roles')->where('is_admin', true)->update(['name' => 'Administrator', 'name_key' => 'administrator']);
        DB::table('roles')->where('id', $this->user->id)->update(['name' => 'User', 'name_key' => 'user']);
        $this->user->refresh();
    }

    public function test_spravce_is_always_shown_in_the_language_of_the_reader(): void
    {
        $admin = Role::administrator();

        $this->reading(null);
        $this->assertSame('Správce', $this->shown($admin));
        $this->reading('en');
        $this->assertSame('Administrator', $this->shown($admin));
        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.role.name', 'Administrator')->assertJsonPath('data.is_admin', true);

        $this->installedInEnglish();
        $this->assertSame('Administrator', $this->shown($admin), 'An instance installed in English.');
        $this->reading('cs');
        $this->assertSame('Správce', $this->shown($admin));
        $this->assertSame(['Administrator', 'administrator'], [$admin->refresh()->name, $admin->name_key], 'Only the display changes, never the stored name.');
    }

    public function test_uzivatel_is_translated_until_the_administrator_renames_it(): void
    {
        $this->reading('en');
        $this->assertSame('User', $this->shown($this->user));
        $this->reading('cs');
        $this->assertSame('Uživatel', $this->shown($this->user));

        $this->putJson("/api/admin/roles/{$this->user->id}", ['name' => 'Zaměstnanec'])->assertOk()->assertJsonPath('data.name', 'Zaměstnanec');
        $this->assertSame('Zaměstnanec', $this->shown($this->user));
        $this->reading('en');
        $this->assertSame('Zaměstnanec', $this->shown($this->user), 'A renamed role keeps the name the administrator gave it in every language.');

        $this->putJson("/api/admin/roles/{$this->user->id}", ['name' => 'User'])->assertOk()->assertJsonPath('data.name', 'User');
        $this->assertSame(['User', 'user'], [$this->user->refresh()->name, $this->user->name_key], 'A system name of its own may be given back.');
        $this->reading('cs');
        $this->assertSame('Uživatel', $this->shown($this->user), 'With a system name again it is translated again.');

        $this->installedInEnglish();
        $this->assertSame('Uživatel', $this->shown($this->user), 'An instance installed in English.');

        $custom = Role::query()->create(['name' => 'Referent', 'name_key' => 'referent']);
        $this->reading('en');
        $this->assertSame('Referent', $this->shown($custom), 'Other roles are data and stay as entered.');
    }

    public function test_the_names_of_both_system_roles_in_every_language_are_reserved_on_create_and_rename(): void
    {
        $this->assertEqualsCanonicalizing(['spravce', 'administrator', 'uzivatel', 'user'], RoleNames::reservedKeys());
        $this->assertEqualsCanonicalizing(['uzivatel', 'user'], RoleNames::userKeys());
        $this->reading(null);

        foreach (['Správce', 'SPRAVCE', 'Administrator', ' administrator ', 'Uživatel', 'uzivatel', 'User', 'USER'] as $name) {
            $this->postJson('/api/admin/roles', ['name' => $name])->assertUnprocessable()->assertJsonPath('errors.name', [__('dms.roles.errors.name_reserved')]);
        }
        $this->assertSame(2, Role::query()->count(), 'Nothing was created.');

        $id = (int) $this->postJson('/api/admin/roles', ['name' => 'Referent'])->assertCreated()->json('data.id');
        foreach (['User', 'Správce', 'administrator'] as $name) {
            $this->putJson("/api/admin/roles/$id", ['name' => $name])->assertUnprocessable()->assertJsonPath('errors.name', [__('dms.roles.errors.name_reserved')]);
        }
        foreach (['Správce', 'Administrator'] as $name) {
            $this->putJson("/api/admin/roles/{$this->user->id}", ['name' => $name])->assertUnprocessable()->assertJsonPath('errors.name', [__('dms.roles.errors.name_reserved')]);
        }
        $this->assertSame(['Referent', 'Uživatel'], [Role::query()->findOrFail($id)->name, $this->user->refresh()->name]);

        $this->reading('en');
        $this->postJson('/api/admin/roles', ['name' => 'Uživatel'])->assertUnprocessable()
            ->assertJsonPath('errors.name', ['This name belongs to a system role (Administrator or User) in one of the interface languages; choose another one.']);
        $this->postJson('/api/admin/roles', ['name' => 'Uživatelka'])->assertCreated()->assertJsonPath('data.name', 'Uživatelka');
    }

    public function test_a_custom_role_that_carried_a_system_name_before_the_reservation_is_not_renamed(): void
    {
        $legacy = Role::query()->create(['name' => 'User', 'name_key' => 'user']);
        $this->reading(null);

        $this->assertSame('User', $this->shown($legacy), 'Only the system role is translated.');
        $this->putJson("/api/admin/roles/$legacy->id", ['name' => 'user', 'description' => 'Starší role'])->assertOk()->assertJsonPath('data.description', 'Starší role');
        $this->assertSame(['user', 'user'], [$legacy->refresh()->name, $legacy->name_key], 'Keeping its key is no rename.');
        $this->putJson("/api/admin/roles/$legacy->id", ['name' => 'Administrator'])->assertUnprocessable()->assertJsonPath('errors.name', [__('dms.roles.errors.name_reserved')]);

        $this->reading('en');
        $this->putJson("/api/admin/roles/{$this->user->id}", ['name' => 'User', 'description' => 'Všichni'])->assertOk()->assertJsonPath('data.name', 'User');
        $this->assertSame(['Uživatel', 'uzivatel', 'Všichni'], [$this->user->refresh()->name, $this->user->name_key, $this->user->description], 'The form of Uživatel shown in English is saved without a clash with the old role.');
    }

    public function test_saving_the_form_of_uzivatel_in_another_language_does_not_rename_it(): void
    {
        $this->reading('en');
        $form = $this->getJson("/api/admin/roles/{$this->user->id}")->assertOk()->json('data');
        $this->assertSame('User', $form['name']);
        $payload = ['name' => $form['name'], 'description' => $form['description'], 'all_types' => $form['all_types'], 'sees_all_documents' => $form['sees_all_documents'], 'can_process_inbox' => $form['can_process_inbox']];

        $this->putJson("/api/admin/roles/{$this->user->id}", $payload)->assertOk()->assertJsonPath('data.name', 'User');
        $this->assertSame(['Uživatel', 'uzivatel'], [$this->user->refresh()->name, $this->user->name_key]);
        $this->assertSame(0, AuditEvent::query()->where('event', AuditEventType::RoleUpdated->value)->count(), 'Nothing changed, nothing audited.');

        $this->putJson("/api/admin/roles/{$this->user->id}", ['description' => 'Všichni zaměstnanci'] + $payload)->assertOk();
        $this->assertSame(['name' => 'Uživatel', 'changes' => ['description' => ['from' => null, 'to' => 'Všichni zaměstnanci']], 'types_added' => [], 'types_removed' => []],
            AuditEvent::query()->where('event', AuditEventType::RoleUpdated->value)->sole()->context, 'Only the description changed; the name is not part of the change.');

        $this->installedInEnglish();
        $this->reading('cs');
        $this->putJson("/api/admin/roles/{$this->user->id}", ['name' => 'uživatel'])->assertOk()->assertJsonPath('data.name', 'Uživatel');
        $this->assertSame(['User', 'user'], [$this->user->refresh()->name, $this->user->name_key], 'An instance installed in English keeps its stored name too.');
        $this->assertSame(1, AuditEvent::query()->where('event', AuditEventType::RoleUpdated->value)->count());
    }
}
