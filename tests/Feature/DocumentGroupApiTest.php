<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\DocumentGroup;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class DocumentGroupApiTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);
    }

    private function type(string $name, ?int $group = null): DocumentType
    {
        $type = $this->makeType();
        $type->forceFill(['name' => $name, 'group_id' => $group])->save();

        return $type;
    }

    private function group(string $name): int
    {
        return (int) $this->postJson('/api/admin/document-groups', ['name' => $name])->assertCreated()->json('data.id');
    }

    /**
     * @return list<string>
     */
    private function menuOf(User $user): array
    {
        Sanctum::actingAs($user->refresh());

        return array_column((array) $this->getJson('/api/me')->assertOk()->json('data.navigation.document_groups'), 'name');
    }

    public function test_only_the_administrator_manages_groups(): void
    {
        $id = $this->group('Faktury');
        $endpoints = [['GET', '/api/admin/document-groups'], ['POST', '/api/admin/document-groups'], ['POST', '/api/admin/document-groups/reorder'], ['PUT', "/api/admin/document-groups/$id"], ['DELETE', "/api/admin/document-groups/$id"]];

        Sanctum::actingAs(User::factory()->create());
        foreach ($endpoints as [$method, $uri]) {
            $this->json($method, $uri, ['name' => 'X', 'ids' => [$id]])->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        foreach ($endpoints as [$method, $uri]) {
            $this->withHeader('Authorization', '')->json($method, $uri)->assertUnauthorized();
        }
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/document-groups/$id", ['name' => 'X'])->assertStatus(405);
        $this->getJson("/api/admin/document-groups/$id")->assertStatus(405);
        $this->assertSame(['Faktury'], DocumentGroup::query()->pluck('name')->all());
    }

    public function test_groups_are_created_renamed_reordered_and_deleted_with_audit(): void
    {
        $invoices = $this->group('Faktury');
        $contracts = $this->group(' Smlouvy ');
        $this->type('Faktura', $invoices);
        $this->type('Dobropis', $invoices);

        $this->getJson('/api/admin/document-groups')->assertOk()
            ->assertJsonPath('data.0.name', 'Faktury')->assertJsonPath('data.0.sort_order', 1)
            ->assertJsonPath('data.0.document_types.0.name', 'Dobropis')->assertJsonPath('data.1.name', 'Smlouvy')->assertJsonPath('data.1.document_types', []);

        $this->putJson("/api/admin/document-groups/$contracts", ['name' => 'Smlouvy a dodatky'])->assertOk()->assertJsonPath('data.name', 'Smlouvy a dodatky');
        $this->postJson('/api/admin/document-groups/reorder', ['ids' => [$contracts, $invoices]])->assertOk()
            ->assertJsonPath('data.0.name', 'Smlouvy a dodatky')->assertJsonPath('data.1.name', 'Faktury');

        $this->deleteJson("/api/admin/document-groups/$invoices")->assertNoContent();
        $this->assertSame([null, null], DocumentType::query()->whereIn('name', ['Faktura', 'Dobropis'])->pluck('group_id')->all(), 'The types stay, only out of the group.');

        $events = AuditEvent::query()->where('subject_type', 'document_group')->orderBy('id')->get();
        $this->assertSame(['document_group.created', 'document_group.created', 'document_group.updated', 'document_group.reordered', 'document_group.deleted'], $events->pluck('event')->all());
        $this->assertSame([
            ['name' => 'Smlouvy a dodatky', 'changes' => ['name' => ['from' => 'Smlouvy', 'to' => 'Smlouvy a dodatky']]],
            ['names' => ['Smlouvy a dodatky', 'Faktury']],
            ['name' => 'Faktury', 'document_types' => ['Dobropis', 'Faktura']],
        ], $events->slice(2)->map(fn (AuditEvent $event) => $event->context)->values()->all());
    }

    public function test_names_are_unique_regardless_of_case_and_diacritics_and_the_order_must_be_complete(): void
    {
        $first = $this->group('Účetní doklady');
        $second = $this->group('Smlouvy');

        foreach (['ucetni doklady', 'ÚČETNÍ  DOKLADY'] as $taken) {
            $this->postJson('/api/admin/document-groups', ['name' => $taken])->assertUnprocessable()->assertJsonPath('errors.name.0', __('dms.document_groups.errors.name_taken'));
        }
        foreach (['', 'X', str_repeat('a', 41), ['pole']] as $invalid) {
            $this->postJson('/api/admin/document-groups', ['name' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('name');
        }
        $this->putJson("/api/admin/document-groups/$first", ['name' => 'účetní doklady'])->assertOk()->assertJsonPath('data.name', 'účetní doklady');

        foreach ([[$first], [$first, $first, $second], [$first, $second, 999999], 'vse', []] as $ids) {
            $this->postJson('/api/admin/document-groups/reorder', ['ids' => $ids])->assertUnprocessable()->assertJsonValidationErrors('ids'.(is_array($ids) && count($ids) === 3 && $ids[1] === $first ? '.1' : ''));
        }
        $this->assertSame([1, 2], DocumentGroup::query()->orderBy('id')->pluck('sort_order')->all());
    }

    public function test_a_name_of_forty_characters_in_another_script_is_stored_and_stays_unique(): void
    {
        $invoices = $this->group('Faktury');
        $names = ['Счета-фактуры поставщиков и подрядчиков', str_repeat('Щ', 40), str_repeat("\u{104C}", 40)];
        $ids = array_map(fn (string $name) => $this->group($name), $names);

        $this->assertSame([], array_filter($names, fn (string $name) => mb_strlen($name) > 40));
        $this->assertGreaterThan(40, max(array_map(fn (string $name) => strlen(Role::key($name)), $names)), 'A key longer than the name of 40 characters.');
        $this->assertSame(array_map(fn (string $name) => Role::key($name), $names), DocumentGroup::query()->whereKey($ids)->orderBy('id')->pluck('name_key')->all());
        $this->postJson('/api/admin/document-groups', ['name' => str_repeat('щ', 40)])->assertUnprocessable()->assertJsonPath('errors.name.0', __('dms.document_groups.errors.name_taken'));
        $this->putJson("/api/admin/document-groups/$invoices", ['name' => str_repeat('Ж', 40)])->assertOk()->assertJsonPath('data.name', str_repeat('Ж', 40));
        $this->putJson("/api/admin/document-groups/$invoices", ['name' => str_repeat('щ', 40)])->assertUnprocessable()->assertJsonPath('errors.name.0', __('dms.document_groups.errors.name_taken'));
        $this->assertSame([str_repeat('Ж', 40), ...$names], DocumentGroup::query()->orderBy('id')->pluck('name')->all());
    }

    public function test_a_type_joins_one_group_through_the_type_api_and_the_change_is_audited(): void
    {
        $invoices = $this->group('Faktury');
        $orders = $this->group('Objednávky');
        $type = $this->type('Faktura');

        $this->putJson("/api/document-types/$type->id", ['name' => 'Faktura', 'group_id' => $invoices])->assertOk()->assertJsonPath('data.group', ['id' => $invoices, 'name' => 'Faktury']);
        $this->putJson("/api/document-types/$type->id", ['name' => 'Faktura', 'group_id' => $orders])->assertOk()->assertJsonPath('data.group.name', 'Objednávky');
        $this->putJson("/api/document-types/$type->id", ['name' => 'Faktura'])->assertOk()->assertJsonPath('data.group.name', 'Objednávky');
        $this->putJson("/api/document-types/$type->id", ['name' => 'Faktura', 'group_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('group_id');
        $this->putJson("/api/document-types/$type->id", ['name' => 'Faktura', 'group_id' => null])->assertOk()->assertJsonPath('data.group', null);
        $created = $this->postJson('/api/document-types', ['name' => 'Dobropis', 'code' => 'credit_note', 'group_id' => $invoices, 'fields' => []])->assertCreated()->assertJsonPath('data.group.name', 'Faktury');
        $this->getJson('/api/document-types')->assertOk()->assertJsonPath('data.0.group.name', 'Faktury')->assertJsonPath('data.0.id', $created->json('data.id'));

        $this->assertSame([
            ['group' => ['from' => null, 'to' => 'Faktury']],
            ['group' => ['from' => 'Faktury', 'to' => 'Objednávky']],
            ['group' => ['from' => 'Objednávky', 'to' => null]],
        ], AuditEvent::query()->where('event', AuditEventType::DocumentTypeUpdated->value)->orderBy('id')->get()->map(fn (AuditEvent $event) => $event->context['changes'])->all());
    }

    public function test_the_menu_shows_the_groups_with_a_type_of_the_role_in_their_order_and_follows_a_change_of_role_at_once(): void
    {
        $invoices = $this->group('Faktury');
        $contracts = $this->group('Smlouvy');
        $this->group('Prázdná');
        $orders = $this->group('Objednávky');
        $invoice = $this->type('Faktura', $invoices);
        $this->type('Dobropis', $invoices);
        $this->type('Smlouva', $contracts);
        $this->type('Objednávka', $orders);
        $this->type('Bez skupiny');
        $referent = Role::query()->create(['name' => 'Referent', 'name_key' => 'referent']);
        $referent->documentTypes()->sync([$invoice->id]);
        $user = User::factory()->create();
        $franta = User::factory()->create(['role_id' => $referent->id]);

        $this->assertSame(['Faktury', 'Smlouvy', 'Objednávky'], $this->menuOf($this->admin), 'No empty group, no type without a group.');
        $this->assertSame(['Faktury', 'Smlouvy', 'Objednávky'], $this->menuOf($user));
        $this->assertSame(['Faktury'], $this->menuOf($franta));

        $user->forceFill(['role_id' => $referent->id])->save();
        $this->assertSame(['Faktury'], $this->menuOf($user), 'A new role applies to the next request.');
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/admin/document-groups/reorder', ['ids' => [$orders, $contracts, DocumentGroup::query()->where('name', 'Prázdná')->value('id'), $invoices]])->assertOk();
        $this->assertSame(['Objednávky', 'Smlouvy', 'Faktury'], $this->menuOf($this->admin));
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/admin/roles/$referent->id")->assertOk()->assertJsonPath('data.menu', ['Faktury']);
        $this->assertSame(['id', 'name'], array_keys((array) $this->getJson('/api/me')->json('data.navigation.document_groups.0')));
    }
}
