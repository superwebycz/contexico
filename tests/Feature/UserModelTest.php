<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_is_hashed_on_create_and_update(): void
    {
        $user = User::factory()->create(['password' => 'plain-one']);
        $this->assertNotSame('plain-one', $user->password);
        $this->assertTrue(Hash::check('plain-one', $user->password));

        $user->update(['password' => 'plain-two']);
        $this->assertTrue(Hash::check('plain-two', $user->password));
        $this->assertFalse(Hash::check('plain-one', $user->password));
    }

    public function test_serialisation_hides_password_and_remember_token(): void
    {
        $user = User::factory()->create();

        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertArrayNotHasKey('remember_token', $user->toArray());
        $this->assertStringNotContainsString('"password"', (string) $user->toJson());
        $this->assertStringNotContainsString((string) $user->getAuthPassword(), (string) $user->toJson(), 'Never the hash (P-21).');
    }

    public function test_role_defaults_to_the_system_role_user(): void
    {
        $user = User::create(['name' => 'X', 'email' => 'x@example.test', 'password' => 'secret']);

        $fresh = User::findOrFail($user->id);
        $this->assertSame(Role::defaultRole()?->id, $fresh->role_id);
        $this->assertSame('Uživatel', $fresh->role->name);
        $this->assertFalse($fresh->isAdmin());
    }

    public function test_admin_factory_state_and_is_admin(): void
    {
        $this->assertTrue(User::factory()->admin()->create()->isAdmin());
        $this->assertFalse(User::factory()->create()->isAdmin());
    }

    public function test_role_can_be_changed(): void
    {
        $user = User::factory()->create();
        $user->update(['role_id' => Role::administrator()->id]);

        $this->assertTrue(User::findOrFail($user->id)->isAdmin());
    }

    public function test_email_must_be_unique(): void
    {
        User::factory()->create(['email' => 'dup@example.test']);

        $this->expectException(QueryException::class);
        User::factory()->create(['email' => 'dup@example.test']);
    }

    public function test_email_uniqueness_is_case_insensitive(): void
    {
        User::factory()->create(['email' => 'dup@example.test']);

        $this->expectException(QueryException::class);
        User::factory()->create(['email' => 'DUP@example.test']);
    }

    public function test_name_and_email_are_required_by_database(): void
    {
        $this->expectException(QueryException::class);
        User::query()->insert(['password' => 'x']);
    }

    public function test_user_can_issue_sanctum_tokens(): void
    {
        $user = User::factory()->create();

        $token = $user->createToken('test');

        $this->assertNotEmpty($token->plainTextToken);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_deleting_user_keeps_no_access_via_tokens(): void
    {
        $user = User::factory()->create();
        $user->createToken('test');
        $user->tokens()->delete();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_department_requires_name(): void
    {
        $this->expectException(QueryException::class);
        Department::query()->insert(['created_at' => now()]);
    }

    public function test_department_can_be_created_with_name_and_timestamps(): void
    {
        $department = Department::create(['name' => 'Finance']);

        $this->assertNotNull($department->created_at);
        $this->assertSame('Finance', Department::findOrFail($department->id)->name);
    }

    public function test_department_has_no_relation_to_users(): void
    {
        $this->assertFalse(method_exists(Department::class, 'users'));
        $this->assertFalse(method_exists(User::class, 'department'));
        $this->assertFalse(method_exists(User::class, 'departments'));
    }
}
