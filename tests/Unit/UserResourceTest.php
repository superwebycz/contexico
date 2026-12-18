<?php

namespace Tests\Unit;

use App\Http\Resources\UserResource;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Tests\TestCase;

class UserResourceTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function user(array $attributes, bool $admin, bool $inbox = false): User
    {
        $role = new Role(['name' => $admin ? 'Správce' : 'Referent']);
        $role->forceFill(['id' => $admin ? 1 : 7, 'is_admin' => $admin, 'can_process_inbox' => $inbox]);
        $user = new User($attributes);
        $user->setRelation('role', $role);

        return $user;
    }

    public function test_exposes_only_safe_fields(): void
    {
        $user = self::user(['name' => 'Jana', 'email' => 'jana@example.test', 'password' => 'x'], true);
        $user->setRememberToken('remember-me');

        $data = (new UserResource($user))->toArray(new Request);

        $this->assertSame(['id', 'name', 'email', 'role', 'is_admin', 'can_process_inbox', 'navigation', 'must_change_password', 'locale'], array_keys($data));
        $this->assertSame('Jana', $data['name']);
        $this->assertSame('jana@example.test', $data['email']);
        $this->assertSame(['id' => 1, 'name' => 'Správce'], $data['role']);
        $this->assertTrue($data['is_admin']);
        $this->assertTrue($data['can_process_inbox'], 'The administrator always processes incoming items.');
    }

    public function test_the_role_is_its_id_and_name_with_the_flags_of_the_role(): void
    {
        $data = (new UserResource(self::user(['name' => 'Petr', 'email' => 'petr@example.test'], false)))->toArray(new Request);

        $this->assertSame([['id' => 7, 'name' => 'Referent'], false, false], [$data['role'], $data['is_admin'], $data['can_process_inbox']]);
    }

    public function test_the_language_is_the_own_supported_choice_or_null(): void
    {
        foreach (['en' => 'en', 'cs' => 'cs', 'de' => null, 'EN' => null, '' => null] as $stored => $expected) {
            $user = self::user(['name' => 'Petr', 'email' => 'petr@example.test'], false)->forceFill(['locale' => $stored]);

            $this->assertSame($expected, (new UserResource($user))->toArray(new Request)['locale'], "Stored '$stored'");
        }
        $this->assertNull((new UserResource(self::user(['name' => 'Petr', 'email' => 'petr@example.test'], false)))->toArray(new Request)['locale'], 'No own choice.');
    }
}
