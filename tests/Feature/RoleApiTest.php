<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use App\Roles\RoleAdministration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class RoleApiTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $admin;

    private DocumentType $invoice;

    private DocumentType $contract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['name' => 'Správce']);
        $this->invoice = $this->makeType();
        $this->invoice->forceFill(['name' => 'Faktura'])->save();
        $this->contract = $this->makeType();
        $this->contract->forceFill(['name' => 'Smlouva'])->save();
        Sanctum::actingAs($this->admin);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + ['name' => 'Referent', 'description' => 'Zpracovává faktury', 'all_types' => false, 'can_process_inbox' => false, 'document_type_ids' => [$this->invoice->id]];
    }

    public function test_only_the_administrator_may_use_the_role_api(): void
    {
        $role = Role::defaultRole();
        $this->assertNotNull($role);
        $endpoints = [['GET', '/api/admin/roles'], ['POST', '/api/admin/roles'], ['GET', "/api/admin/roles/$role->id"], ['PUT', "/api/admin/roles/$role->id"], ['DELETE', "/api/admin/roles/$role->id"], ['POST', "/api/admin/roles/$role->id/default"]];

        Sanctum::actingAs(User::factory()->create());
        foreach ($endpoints as [$method, $uri]) {
            $this->json($method, $uri, $this->payload())->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        foreach ($endpoints as [$method, $uri]) {
            $this->withHeader('Authorization', '')->json($method, $uri, $this->payload())->assertUnauthorized();
        }
        $this->assertSame(2, Role::query()->count());
        $this->assertSame([$role->id], Role::query()->where('is_default', true)->pluck('id')->all());
    }

    public function test_wrong_methods_are_rejected(): void
    {
        $role = Role::defaultRole();
        $this->patchJson("/api/admin/roles/{$role?->id}", $this->payload())->assertStatus(405);
        $this->deleteJson('/api/admin/roles')->assertStatus(405);
        $this->putJson('/api/admin/roles', $this->payload())->assertStatus(405);
        $this->getJson("/api/admin/roles/{$role?->id}/default")->assertStatus(405);
        $this->deleteJson("/api/admin/roles/{$role?->id}/default")->assertStatus(405);
    }

    public function test_the_list_shows_the_system_roles_first_with_counts_and_never_the_members(): void
    {
        User::factory()->count(2)->create();
        $this->postJson('/api/admin/roles', $this->payload(['name' => 'Asistent']))->assertCreated();

        $roles = $this->getJson('/api/admin/roles')->assertOk()->json('data');

        $this->assertSame(['Správce', 'Uživatel', 'Asistent'], array_column($roles, 'name'));
        $this->assertSame(['id', 'name', 'description', 'is_system', 'is_admin', 'is_default', 'all_types', 'sees_all_documents', 'can_process_inbox', 'users_count', 'document_types', 'menu'], array_keys($roles[0]));
        $this->assertSame([true, true, true, true, 1], [$roles[0]['is_system'], $roles[0]['is_admin'], $roles[0]['all_types'], $roles[0]['can_process_inbox'], $roles[0]['users_count']]);
        $this->assertSame([true, false, true, true, 2], [$roles[1]['is_system'], $roles[1]['is_admin'], $roles[1]['all_types'], $roles[1]['can_process_inbox'], $roles[1]['users_count']]);
        $this->assertSame([false, true, false], array_column($roles, 'is_default'));
        $this->assertSame([['id' => $this->invoice->id, 'name' => 'Faktura']], $roles[2]['document_types']);
        $this->assertStringNotContainsString('@', (string) json_encode($roles), 'No member e-mail or name in the roles API.');
    }

    public function test_a_role_is_created_with_its_types_and_audited_with_values(): void
    {
        $response = $this->postJson('/api/admin/roles', $this->payload(['document_type_ids' => [$this->invoice->id, $this->contract->id], 'can_process_inbox' => true]))
            ->assertCreated()->assertJsonPath('data.name', 'Referent')->assertJsonPath('data.is_system', false)->assertJsonPath('data.is_admin', false)
            ->assertJsonPath('data.users_count', 0)->assertJsonPath('data.can_process_inbox', true);

        $role = Role::query()->findOrFail((int) $response->json('data.id'));
        $this->assertSame([$this->invoice->id, $this->contract->id], $role->typeIds());
        $this->assertSame('referent', $role->name_key);
        $event = AuditEvent::query()->where('event', AuditEventType::RoleCreated->value)->sole();
        $this->assertSame(['name' => 'Referent', 'description' => 'Zpracovává faktury', 'all_types' => false, 'sees_all_documents' => true, 'can_process_inbox' => true, 'document_types' => ['Faktura', 'Smlouva']], $event->context);
        $this->assertTrue($role->sees_all_documents, 'A new role sees all documents of its types unless switched off.');
        $this->assertSame(['role', $role->id, $this->admin->id], [$event->subject_type, $event->subject_id, $event->actor_id]);
        $this->assertStringContainsString('vytvoření role „Referent“', (string) $this->getJson('/api/audit')->json('data.0.sentence'));
    }

    public function test_the_name_is_unique_regardless_of_case_and_diacritics_and_the_input_is_validated(): void
    {
        $this->postJson('/api/admin/roles', $this->payload(['name' => '  Účetní   referent ']))->assertCreated()->assertJsonPath('data.name', 'Účetní referent');

        foreach (['účetní referent', 'UCETNI REFERENT', 'Ucetni  Referent'] as $taken) {
            $this->postJson('/api/admin/roles', $this->payload(['name' => $taken]))->assertUnprocessable()
                ->assertJsonPath('errors.name.0', __('dms.roles.errors.name_taken'));
        }
        $this->postJson('/api/admin/roles', $this->payload(['name' => 'správce']))->assertUnprocessable()->assertJsonValidationErrors('name');

        $invalid = [
            'name' => [['name' => ''], ['name' => 'X'], ['name' => str_repeat('a', 61)], ['name' => ['pole']]],
            'description' => [['description' => str_repeat('d', 256)]],
            'all_types' => [['all_types' => 'ano']],
            'can_process_inbox' => [['can_process_inbox' => 'vždy']],
            'document_type_ids' => [['document_type_ids' => 'faktura']],
            'document_type_ids.0' => [['document_type_ids' => [999999]], ['document_type_ids' => ['x']]],
            'document_type_ids.1' => [['document_type_ids' => [$this->invoice->id, $this->invoice->id]]],
            'is_admin' => [['is_admin' => true], ['is_admin' => false]],
            'is_system' => [['is_system' => true]],
        ];
        foreach ($invalid as $field => $cases) {
            foreach ($cases as $case) {
                $this->postJson('/api/admin/roles', $this->payload($case + ['name' => 'Nová role']))->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }
        $this->assertSame(3, Role::query()->count(), 'Nothing invalid was stored.');
        $this->assertSame(1, Role::query()->where('is_admin', true)->count(), 'is_admin cannot be set through the API.');
    }

    public function test_a_name_of_sixty_characters_in_another_script_is_stored_and_stays_unique(): void
    {
        $referent = (int) $this->postJson('/api/admin/roles', $this->payload())->assertCreated()->json('data.id');
        $names = ['Бухгалтер по расчётам с поставщиками и подрядчиками фирмы', str_repeat('Щ', 60), str_repeat("\u{104C}", 60)];
        $ids = array_map(fn (string $name) => (int) $this->postJson('/api/admin/roles', $this->payload(['name' => $name]))->assertCreated()->json('data.id'), $names);

        $this->assertSame([], array_filter($names, fn (string $name) => mb_strlen($name) > 60));
        $this->assertGreaterThan(60, max(array_map(fn (string $name) => strlen(Role::key($name)), $names)), 'A key longer than the name of 60 characters.');
        $this->assertSame(array_map(fn (string $name) => Role::key($name), $names), Role::query()->whereKey($ids)->orderBy('id')->pluck('name_key')->all());
        $this->postJson('/api/admin/roles', $this->payload(['name' => str_repeat('щ', 60)]))->assertUnprocessable()->assertJsonPath('errors.name.0', __('dms.roles.errors.name_taken'));
        $this->putJson("/api/admin/roles/$referent", $this->payload(['name' => str_repeat('Ж', 60)]))->assertOk()->assertJsonPath('data.name', str_repeat('Ж', 60));
        $this->putJson("/api/admin/roles/$referent", $this->payload(['name' => str_repeat('щ', 60)]))->assertUnprocessable()->assertJsonPath('errors.name.0', __('dms.roles.errors.name_taken'));
        $this->assertSame([str_repeat('Ж', 60), ...$names], Role::query()->where('is_system', false)->orderBy('id')->pluck('name')->all());
    }

    public function test_all_types_ignores_the_list_and_a_new_type_reaches_only_all_types_roles(): void
    {
        $all = (int) $this->postJson('/api/admin/roles', $this->payload(['name' => 'Vedoucí', 'all_types' => true, 'document_type_ids' => [$this->invoice->id]]))
            ->assertCreated()->assertJsonPath('data.document_types', [])->json('data.id');
        $selected = (int) $this->postJson('/api/admin/roles', $this->payload())->assertCreated()->json('data.id');

        $new = $this->makeType();
        $this->assertNull(Role::query()->findOrFail($all)->typeIds(), 'All types, including ones created later.');
        $this->assertSame([$this->invoice->id], Role::query()->findOrFail($selected)->typeIds(), 'A new type is never added by itself.');
        $this->assertNotContains($new->id, DB::table('role_document_types')->pluck('document_type_id')->all());
    }

    public function test_a_change_is_audited_with_old_and_new_values_and_added_and_removed_types(): void
    {
        $id = (int) $this->postJson('/api/admin/roles', $this->payload())->json('data.id');

        $this->putJson("/api/admin/roles/$id", ['name' => 'Referentka', 'document_type_ids' => [$this->contract->id], 'can_process_inbox' => true])->assertOk()
            ->assertJsonPath('data.name', 'Referentka')->assertJsonPath('data.description', 'Zpracovává faktury')->assertJsonPath('data.all_types', false)
            ->assertJsonPath('data.document_types', [['id' => $this->contract->id, 'name' => 'Smlouva']]);

        $this->assertSame([
            'name' => 'Referentka',
            'changes' => ['name' => ['from' => 'Referent', 'to' => 'Referentka'], 'can_process_inbox' => ['from' => false, 'to' => true]],
            'types_added' => ['Smlouva'],
            'types_removed' => ['Faktura'],
        ], AuditEvent::query()->where('event', AuditEventType::RoleUpdated->value)->sole()->context);

        $this->putJson("/api/admin/roles/$id", ['name' => 'Referentka', 'sees_all_documents' => false])->assertOk()->assertJsonPath('data.sees_all_documents', false);
        $this->assertSame(['sees_all_documents' => ['from' => true, 'to' => false]], AuditEvent::query()->where('event', AuditEventType::RoleUpdated->value)->orderByDesc('id')->firstOrFail()->context['changes']);
        $this->putJson("/api/admin/roles/$id", ['name' => 'Referentka', 'sees_all_documents' => 'ano'])->assertUnprocessable()->assertJsonValidationErrors('sees_all_documents');
        $this->putJson("/api/admin/roles/$id", ['name' => 'Referentka'])->assertOk()->assertJsonPath('data.sees_all_documents', false);
        $this->assertSame(2, AuditEvent::query()->where('event', AuditEventType::RoleUpdated->value)->count(), 'Nothing changed, nothing audited; left-out fields keep their values.');
        $this->assertSame([$this->contract->id], Role::query()->findOrFail($id)->typeIds());
    }

    public function test_the_system_role_spravce_is_read_only_and_uzivatel_is_an_ordinary_role(): void
    {
        $admin = Role::administrator();
        $this->putJson("/api/admin/roles/$admin->id", ['name' => 'Šéf'])->assertForbidden()->assertJsonPath('message', __('dms.roles.errors.locked'));
        $this->putJson("/api/admin/roles/$admin->id", ['name' => ''])->assertForbidden();
        $this->deleteJson("/api/admin/roles/$admin->id")->assertForbidden();
        $this->assertSame(['Správce', true, true, true], [$admin->refresh()->name, $admin->is_admin, $admin->all_types, $admin->can_process_inbox]);

        $user = Role::defaultRole();
        $this->assertNotNull($user);
        $this->putJson("/api/admin/roles/$user->id", ['name' => 'Zaměstnanec', 'all_types' => false, 'document_type_ids' => [$this->invoice->id]])->assertOk()
            ->assertJsonPath('data.is_system', true)->assertJsonPath('data.is_admin', false);
        $this->putJson("/api/admin/roles/$user->id", ['name' => 'Zaměstnanec', 'is_admin' => true])->assertUnprocessable()->assertJsonValidationErrors('is_admin');
        $this->assertFalse($user->refresh()->is_admin);
        $this->assertSame('Zaměstnanec', $user->name);
    }

    public function test_a_role_with_users_cannot_be_deleted_and_without_them_it_goes_with_its_types(): void
    {
        $id = (int) $this->postJson('/api/admin/roles', $this->payload())->json('data.id');
        $member = User::factory()->create(['role_id' => $id]);
        User::factory()->inactive()->create(['role_id' => $id]);

        $this->deleteJson("/api/admin/roles/$id")->assertStatus(409)
            ->assertJsonPath('code', 'role_has_users')->assertJsonPath('users_count', 2)
            ->assertJsonPath('message', 'Roli nelze smazat: má 2 uživatele. Nejdřív je přesuňte do jiné role.')
            ->assertJsonPath('users_url', route('users.index', ['role_id' => $id]));

        User::query()->where('role_id', $id)->update(['role_id' => Role::defaultRole()?->id]);
        $this->deleteJson("/api/admin/roles/$id")->assertNoContent();
        $this->assertNull(Role::query()->find($id));
        $this->assertSame(0, DB::table('role_document_types')->where('role_id', $id)->count());
        $this->assertSame(['name' => 'Referent'], AuditEvent::query()->where('event', AuditEventType::RoleDeleted->value)->sole()->context);
        $this->assertSame(Role::defaultRole()?->id, $member->refresh()->role_id);
        $this->deleteJson("/api/admin/roles/$id")->assertNotFound();
    }

    public function test_the_default_role_is_a_flag_it_moves_survives_a_rename_and_cannot_be_deleted(): void
    {
        $default = Role::defaultRole();
        $this->assertNotNull($default);
        $this->putJson("/api/admin/roles/$default->id", ['name' => 'Zaměstnanec', 'all_types' => true])->assertOk()->assertJsonPath('data.is_default', true);
        $this->assertSame($default->id, Role::defaultRole()?->id, 'A rename keeps the default.');
        $this->assertSame($default->id, User::factory()->create()->role_id);

        $this->deleteJson("/api/admin/roles/$default->id")->assertStatus(409)
            ->assertJsonPath('code', 'role_is_default')->assertJsonPath('message', __('dms.roles.errors.is_default'));
        $this->assertNotNull(Role::query()->find($default->id));

        $referent = (int) $this->postJson('/api/admin/roles', $this->payload())->assertCreated()->assertJsonPath('data.is_default', false)->json('data.id');
        $this->postJson("/api/admin/roles/$referent/default")->assertOk()->assertJsonPath('data.id', $referent)->assertJsonPath('data.is_default', true);
        $this->postJson("/api/admin/roles/$referent/default")->assertOk();
        $this->assertSame([$referent], Role::query()->where('is_default', true)->pluck('id')->all(), 'Exactly one default role.');
        $this->assertSame(['name' => 'Referent', 'from' => 'Zaměstnanec', 'to' => 'Referent'], AuditEvent::query()->where('event', AuditEventType::RoleDefaultChanged->value)->sole()->context, 'Audited once, a repeated call changes nothing.');

        $created = $this->postJson('/api/admin/users', ['name' => 'Nová kolegyně', 'email' => 'nova@example.test'])->assertCreated();
        $this->assertSame($referent, User::query()->findOrFail((int) $created->json('data.id'))->role_id, 'A new user gets the current default role.');

        $admin = Role::administrator();
        $this->postJson("/api/admin/roles/$admin->id/default")->assertStatus(409)->assertJsonPath('message', __('dms.roles.errors.admin_not_default'));
        $this->postJson('/api/admin/roles/999999/default')->assertNotFound();
        $this->assertSame([$referent], Role::query()->where('is_default', true)->pluck('id')->all());

        User::query()->where('role_id', $default->id)->update(['role_id' => $referent]);
        $this->deleteJson("/api/admin/roles/$default->id")->assertNoContent();
        $this->deleteJson("/api/admin/roles/$referent")->assertStatus(409)->assertJsonPath('code', 'role_is_default');
    }

    public function test_the_default_role_is_refused_again_under_the_row_lock(): void
    {
        $default = Role::defaultRole();
        $this->assertNotNull($default);

        try {
            app(RoleAdministration::class)->delete(request(), $default);
            $this->fail('The default role must not be deleted.');
        } catch (ConflictHttpException $e) {
            $this->assertSame(__('dms.roles.errors.is_default'), $e->getMessage());
        }
        $this->assertNotNull(Role::query()->find($default->id));
    }

    public function test_the_roles_page_is_for_the_administrator_and_prints_names_only_as_text(): void
    {
        $this->postJson('/api/admin/roles', $this->payload(['name' => '<img src=x onerror=alert(1)>', 'description' => '<script>alert(1)</script>']))->assertCreated();

        $this->actingAs(User::factory()->create(), 'web')->get('/roles')->assertForbidden();
        $page = $this->actingAs($this->admin, 'web')->get('/roles')->assertOk();
        $page->assertSee('x-text="role.name"', false)->assertSee('x-text="role.description', false)->assertDontSee('x-html', false)->assertDontSee('<img src=x', false)
            ->assertSee('x-show="role.is_default"', false)->assertSee(__('dms.roles.make_default'));
        $this->actingAs($this->admin, 'web')->get('/dashboard')->assertSee('href="'.route('roles.index').'"', false);
    }
}
