<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DepartmentApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    public function test_index_returns_departments_sorted_by_name_with_exact_shape(): void
    {
        Department::factory()->create(['name' => 'Právní']);
        Department::factory()->create(['name' => 'Finance']);

        $response = $this->getJson('/api/departments')->assertOk();

        $response->assertJsonCount(2, 'data');
        $response->assertJsonStructure(['data' => [['id', 'name', 'active', 'created_at', 'updated_at']]]);
        $this->assertSame(['Finance', 'Právní'], array_column($response->json('data'), 'name'));
    }

    public function test_index_is_empty_when_no_departments_exist(): void
    {
        $this->getJson('/api/departments')->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_index_can_filter_active_and_inactive(): void
    {
        Department::factory()->create(['name' => 'A']);
        Department::factory()->inactive()->create(['name' => 'B']);

        $this->assertSame(['A'], array_column($this->getJson('/api/departments?active=1')->json('data'), 'name'));
        $this->assertSame(['B'], array_column($this->getJson('/api/departments?active=0')->json('data'), 'name'));
        $this->assertCount(2, $this->getJson('/api/departments')->json('data'));
    }

    public function test_index_active_filter_accepts_true_and_false_words(): void
    {
        Department::factory()->create(['name' => 'A']);
        Department::factory()->inactive()->create(['name' => 'B']);

        $this->assertSame(['A'], array_column($this->getJson('/api/departments?active=true')->json('data'), 'name'));
        $this->assertSame(['B'], array_column($this->getJson('/api/departments?active=false')->json('data'), 'name'));
    }

    public function test_index_active_filter_rejects_arrays_and_unknown_words(): void
    {
        $this->getJson('/api/departments?active[]=true')->assertUnprocessable();
        $this->getJson('/api/departments?active=yes')->assertUnprocessable();
        $this->getJson('/api/departments?active=')->assertOk();
    }

    public function test_index_rejects_invalid_active_filter(): void
    {
        $this->getJson('/api/departments?active=maybe')->assertUnprocessable()->assertJsonValidationErrors('active');
    }

    public function test_store_creates_active_department(): void
    {
        $response = $this->postJson('/api/departments', ['name' => 'Finance'])->assertCreated();

        $response->assertJsonPath('data.name', 'Finance')->assertJsonPath('data.active', true);
        $this->assertDatabaseHas('departments', ['name' => 'Finance', 'active' => true]);
    }

    public function test_store_can_create_inactive_department(): void
    {
        $this->postJson('/api/departments', ['name' => 'Archiv', 'active' => false])->assertCreated()->assertJsonPath('data.active', false);
    }

    public function test_store_trims_the_name(): void
    {
        $this->postJson('/api/departments', ['name' => '  Finance  '])->assertCreated()->assertJsonPath('data.name', 'Finance');
    }

    public function test_store_accepts_boundary_length_name(): void
    {
        $this->postJson('/api/departments', ['name' => str_repeat('a', 255)])->assertCreated();
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidInput(): array
    {
        return [
            'missing name' => [[], 'name'],
            'empty name' => [['name' => ''], 'name'],
            'whitespace name' => [['name' => '   '], 'name'],
            'null name' => [['name' => null], 'name'],
            'array name' => [['name' => ['x']], 'name'],
            'integer name' => [['name' => 123], 'name'],
            'string active' => [['name' => 'A', 'active' => 'maybe'], 'active'],
            'array active' => [['name' => 'A', 'active' => [true]], 'active'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('invalidInput')]
    public function test_store_validates_input(array $payload, string $field): void
    {
        $this->postJson('/api/departments', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('departments', 0);
    }

    public function test_store_rejects_too_long_name(): void
    {
        $this->postJson('/api/departments', ['name' => str_repeat('a', 256)])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_store_keeps_xss_and_sql_payloads_as_plain_data(): void
    {
        $payload = "<script>alert(1)</script>'; DROP TABLE departments; --";

        $this->postJson('/api/departments', ['name' => $payload])->assertCreated()->assertJsonPath('data.name', $payload);

        $this->assertDatabaseHas('departments', ['name' => $payload]);
        $this->getJson('/api/departments')->assertOk()->assertHeader('Content-Type', 'application/json');
    }

    public function test_store_ignores_mass_assignment_of_id_and_timestamps(): void
    {
        $this->postJson('/api/departments', ['name' => 'A', 'id' => 999, 'created_at' => '2000-01-01'])->assertCreated();

        $this->assertDatabaseMissing('departments', ['id' => 999]);
    }

    public function test_update_changes_name_and_keeps_active_when_omitted(): void
    {
        $department = Department::factory()->inactive()->create(['name' => 'Old']);

        $this->putJson("/api/departments/{$department->id}", ['name' => 'New'])->assertOk()->assertJsonPath('data.name', 'New')->assertJsonPath('data.active', false);
    }

    public function test_update_can_reactivate(): void
    {
        $department = Department::factory()->inactive()->create();

        $this->putJson("/api/departments/{$department->id}", ['name' => 'X', 'active' => true])->assertOk()->assertJsonPath('data.active', true);
    }

    public function test_update_validates_input_and_does_not_change_data(): void
    {
        $department = Department::factory()->create(['name' => 'Keep']);

        $this->putJson("/api/departments/{$department->id}", ['name' => ''])->assertUnprocessable();
        $this->putJson("/api/departments/{$department->id}", [])->assertUnprocessable();

        $this->assertSame('Keep', $department->fresh()?->name);
    }

    public function test_update_is_idempotent(): void
    {
        $department = Department::factory()->create();

        $first = $this->putJson("/api/departments/{$department->id}", ['name' => 'Same'])->assertOk()->json('data.name');
        $second = $this->putJson("/api/departments/{$department->id}", ['name' => 'Same'])->assertOk()->json('data.name');

        $this->assertSame($first, $second);
        $this->assertDatabaseCount('departments', 1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function duplicateNames(): array
    {
        return [
            'same name' => ['Finance'],
            'different case' => ['FINANCE'],
            'surrounding whitespace' => ['  finance '],
        ];
    }

    #[DataProvider('duplicateNames')]
    public function test_store_rejects_duplicate_name_also_of_inactive_department(string $name): void
    {
        Department::factory()->inactive()->create(['name' => 'Finance']);

        $this->postJson('/api/departments', ['name' => $name])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertDatabaseCount('departments', 1);
    }

    #[DataProvider('duplicateNames')]
    public function test_update_rejects_name_of_other_department(string $name): void
    {
        Department::factory()->create(['name' => 'Finance']);
        $other = Department::factory()->create(['name' => 'Archiv']);

        $this->putJson("/api/departments/{$other->id}", ['name' => $name])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame('Archiv', $other->fresh()?->name);
    }

    public function test_update_allows_keeping_or_recasing_own_name(): void
    {
        $department = Department::factory()->create(['name' => 'Finance']);

        $this->putJson("/api/departments/{$department->id}", ['name' => 'Finance'])->assertOk();
        $this->putJson("/api/departments/{$department->id}", ['name' => 'FINANCE'])->assertOk()->assertJsonPath('data.name', 'FINANCE');
    }

    public function test_database_enforces_unique_department_name(): void
    {
        Department::factory()->create(['name' => 'Finance']);

        $this->expectException(UniqueConstraintViolationException::class);
        Department::factory()->create(['name' => 'finance']);
    }

    public function test_update_of_unknown_department_returns_404(): void
    {
        $this->putJson('/api/departments/9999', ['name' => 'X'])->assertNotFound();
        $this->putJson('/api/departments/abc', ['name' => 'X'])->assertNotFound();
    }

    public function test_deactivate_keeps_row_and_is_idempotent(): void
    {
        $department = Department::factory()->create();

        $this->postJson("/api/departments/{$department->id}/deactivate")->assertOk()->assertJsonPath('data.active', false);
        $this->postJson("/api/departments/{$department->id}/deactivate")->assertOk()->assertJsonPath('data.active', false);

        $this->assertDatabaseHas('departments', ['id' => $department->id, 'active' => false]);
        $this->assertDatabaseCount('departments', 1);
    }

    public function test_deactivate_only_affects_the_given_department(): void
    {
        $a = Department::factory()->create();
        $b = Department::factory()->create();

        $this->postJson("/api/departments/{$a->id}/deactivate")->assertOk();

        $this->assertTrue((bool) $b->fresh()?->active);
    }

    public function test_deactivate_unknown_department_returns_404(): void
    {
        $this->postJson('/api/departments/9999/deactivate')->assertNotFound();
    }

    public function test_wrong_http_methods_return_405_and_there_is_no_delete(): void
    {
        $department = Department::factory()->create();

        $this->deleteJson("/api/departments/{$department->id}")->assertStatus(405);
        $this->patchJson("/api/departments/{$department->id}", ['name' => 'X'])->assertStatus(405);
        $this->getJson("/api/departments/{$department->id}/deactivate")->assertStatus(405);
        $this->putJson('/api/departments', ['name' => 'X'])->assertStatus(405);
        $this->assertDatabaseCount('departments', 1);
    }

    public function test_form_encoded_body_is_accepted(): void
    {
        $this->post('/api/departments', ['name' => 'Form'], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_json_error_is_returned_without_accept_header(): void
    {
        $this->post('/api/departments', [])->assertUnprocessable()->assertJsonValidationErrors('name');
    }
}
