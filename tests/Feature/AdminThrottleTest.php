<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminThrottleTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    private function exhaust(User $admin): void
    {
        $this->actingAs($admin);
        $this->department = Department::factory()->create(['name' => 'Finance']);

        for ($i = 0; $i < 120; $i++) {
            $this->putJson("/api/departments/{$this->department->id}", ['name' => 'Finance'])->assertOk();
        }
    }

    public function test_admin_api_allows_120_requests_per_minute_and_then_returns_429(): void
    {
        $admin = User::factory()->admin()->create();
        $this->exhaust($admin);

        $this->putJson("/api/departments/{$this->department->id}", ['name' => 'Finance'])->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_limit_is_shared_by_all_admin_endpoints_including_writes(): void
    {
        $admin = User::factory()->admin()->create();
        $this->exhaust($admin);

        $this->postJson('/api/departments', ['name' => 'Archiv'])->assertTooManyRequests();
        $this->postJson('/api/document-types', ['name' => 'Faktura', 'code' => 'invoice'])->assertTooManyRequests();
        $this->postJson("/api/departments/{$this->department->id}/deactivate")->assertTooManyRequests();
        $this->assertDatabaseCount('departments', 1);
        $this->assertDatabaseCount('document_types', 0);
    }

    public function test_limit_is_per_user(): void
    {
        $this->exhaust(User::factory()->admin()->create());

        $this->actingAs(User::factory()->admin()->create())->putJson("/api/departments/{$this->department->id}", ['name' => 'Finance'])->assertOk();
    }

    public function test_other_endpoints_are_not_affected_by_the_admin_limit(): void
    {
        $admin = User::factory()->admin()->create();
        $this->exhaust($admin);

        $this->getJson('/api/me')->assertOk();
        $this->getJson('/api/currencies')->assertOk();
        $this->getJson('/api/health')->assertOk();
        $this->getJson('/api/departments')->assertOk();
        $this->getJson('/api/documents')->assertOk();
    }

    public function test_regular_users_get_403_and_are_also_limited_so_they_cannot_hammer_the_endpoint(): void
    {
        $this->actingAs(User::factory()->create());

        for ($i = 0; $i < 120; $i++) {
            $this->postJson('/api/departments', ['name' => 'Hack'])->assertForbidden();
        }

        $this->postJson('/api/departments', ['name' => 'Hack'])->assertTooManyRequests();
    }

    public function test_unauthenticated_requests_stay_401(): void
    {
        for ($i = 0; $i < 125; $i++) {
            $this->postJson('/api/departments', ['name' => 'Hack'])->assertUnauthorized();
        }
    }

    public function test_429_is_json_and_does_not_leak_details(): void
    {
        config(['app.debug' => false]);
        $this->exhaust(User::factory()->admin()->create());

        $response = $this->putJson("/api/departments/{$this->department->id}", ['name' => 'Finance'])->assertTooManyRequests();

        $this->assertStringNotContainsString('vendor/', (string) $response->getContent());
        $this->assertStringNotContainsString('admin', strtolower((string) $response->json('message')));
    }
}
