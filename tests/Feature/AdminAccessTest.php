<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function endpoints(): array
    {
        return [
            'types store' => ['POST', '/api/document-types'],
            'types update' => ['PUT', '/api/document-types/{type}'],
            'types deactivate' => ['POST', '/api/document-types/{type}/deactivate'],
            'departments store' => ['POST', '/api/departments'],
            'departments update' => ['PUT', '/api/departments/{department}'],
            'departments deactivate' => ['POST', '/api/departments/{department}/deactivate'],
        ];
    }

    private function uri(string $uri): string
    {
        return str_replace(
            ['{type}', '{department}'],
            [(string) DocumentType::factory()->create()->id, (string) Department::factory()->create()->id],
            $uri,
        );
    }

    #[DataProvider('endpoints')]
    public function test_guest_gets_401(string $method, string $uri): void
    {
        $this->json($method, $this->uri($uri), [])->assertUnauthorized();
    }

    #[DataProvider('endpoints')]
    public function test_regular_user_gets_403_and_nothing_changes(string $method, string $uri): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->json($method, $this->uri($uri), ['name' => 'Hack', 'code' => 'hack'])->assertForbidden();

        $this->assertDatabaseMissing('departments', ['name' => 'Hack']);
        $this->assertDatabaseMissing('document_types', ['code' => 'hack']);
        $this->assertDatabaseMissing('document_types', ['active' => false]);
        $this->assertDatabaseMissing('departments', ['active' => false]);
    }

    #[DataProvider('endpoints')]
    public function test_regular_user_gets_403_even_for_nonexistent_resources(string $method, string $uri): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->json($method, str_replace(['{type}', '{department}'], '99999', $uri), [])->assertForbidden();
    }

    #[DataProvider('endpoints')]
    public function test_admin_is_not_rejected_by_authorization(string $method, string $uri): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $status = $this->json($method, $this->uri($uri), [])->status();

        $this->assertNotContains($status, [401, 403, 404, 405]);
    }

    #[DataProvider('endpoints')]
    public function test_bearer_token_of_regular_user_gets_403(string $method, string $uri): void
    {
        $token = User::factory()->create()->createToken('t')->plainTextToken;

        $this->withToken($token)->json($method, $this->uri($uri), [])->assertForbidden();
    }

    #[DataProvider('endpoints')]
    public function test_bearer_token_of_admin_is_accepted(string $method, string $uri): void
    {
        $token = User::factory()->admin()->create()->createToken('t')->plainTextToken;

        $status = $this->withToken($token)->json($method, $this->uri($uri), [])->status();

        $this->assertNotContains($status, [401, 403, 404, 405]);
    }

    #[DataProvider('endpoints')]
    public function test_invalid_token_gets_401(string $method, string $uri): void
    {
        $this->withToken('999|invalid')->json($method, $this->uri($uri), [])->assertUnauthorized();
    }

    #[DataProvider('endpoints')]
    public function test_token_in_query_string_is_not_accepted(string $method, string $uri): void
    {
        $token = User::factory()->admin()->create()->createToken('t')->plainTextToken;

        $this->json($method, $this->uri($uri).'?token='.urlencode($token).'&access_token='.urlencode($token), [])->assertUnauthorized();
    }

    public function test_token_of_demoted_admin_is_rejected_immediately(): void
    {
        $admin = User::factory()->admin()->create();
        $department = Department::factory()->create(['name' => 'Finance']);
        $token = $admin->createToken('t')->plainTextToken;
        $this->withToken($token)->putJson("/api/departments/{$department->id}", ['name' => 'Finance'])->assertOk();

        $admin->forceFill(['role_id' => Role::defaultRole()?->id])->save();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->putJson("/api/departments/{$department->id}", ['name' => 'Hack'])->assertForbidden();
        $this->assertSame('Finance', $department->fresh()?->name);
    }

    public function test_forbidden_response_does_not_leak_details(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->postJson('/api/document-types', ['name' => 'X', 'code' => 'x'])->assertForbidden();

        $this->assertSame('This action is unauthorized.', $response->json('message'));
    }

    public function test_admin_pages_redirect_guest_to_login(): void
    {
        foreach (['/document-types', '/document-types/create', '/document-types/1/edit', '/departments'] as $uri) {
            $this->get($uri)->assertRedirect('/login');
        }
    }

    public function test_admin_pages_are_forbidden_for_regular_user_without_leaking_content(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (['/document-types', '/document-types/create', '/document-types/1/edit', '/departments'] as $uri) {
            $response = $this->get($uri)->assertForbidden();
            $response->assertDontSee('documentTypesPage', false)->assertDontSee('departmentsPage', false)->assertDontSee('documentTypeForm', false);
        }
    }

    public function test_admin_pages_render_for_admin(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        foreach (['/document-types', '/document-types/create', '/document-types/1/edit', '/departments'] as $uri) {
            $this->get($uri)->assertOk();
        }
    }
}
