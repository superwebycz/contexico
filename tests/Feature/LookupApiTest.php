<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LookupApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_lookup_returns_only_id_and_name_sorted_by_name(): void
    {
        $zuzana = User::factory()->create(['name' => 'Zuzana']);
        $adam = User::factory()->admin()->create(['name' => 'Adam']);
        Sanctum::actingAs($zuzana);

        $this->getJson('/api/users')->assertOk()->assertExactJson(['data' => [
            ['id' => $adam->id, 'name' => 'Adam'],
            ['id' => $zuzana->id, 'name' => 'Zuzana'],
        ]]);
    }

    public function test_users_lookup_does_not_leak_email_role_or_password(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $content = (string) $this->getJson('/api/users')->getContent();

        foreach ([$user->email, 'email', 'role', 'password', 'remember_token'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $content);
        }
    }

    public function test_lookups_require_authentication_and_are_read_only(): void
    {
        foreach (['/api/users', '/api/departments', '/api/document-types'] as $uri) {
            $this->getJson($uri)->assertUnauthorized();
        }

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/users', ['name' => 'X'])->assertStatus(405);
        $this->postJson('/api/departments', ['name' => 'X'])->assertForbidden();
        $this->assertDatabaseCount('departments', 0);
    }

    public function test_regular_user_can_read_departments_for_the_document_form(): void
    {
        Department::factory()->create(['name' => 'Finance']);
        Department::factory()->inactive()->create(['name' => 'Archiv']);
        Sanctum::actingAs(User::factory()->create());

        $this->assertSame(['Finance'], array_column($this->getJson('/api/departments?active=1')->json('data'), 'name'));
        $this->assertCount(2, $this->getJson('/api/departments')->json('data'));
    }
}
