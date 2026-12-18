<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

class RolesMigrationTest extends TestCase
{
    use CommitsFulltextData;

    private const MIGRATION = 'database/migrations/2026_10_19_110000_create_roles_tables.php';

    private const LATER = ['database/migrations/2026_10_19_130000_add_sees_all_documents_to_roles.php', 'database/migrations/2026_10_19_140000_add_is_default_to_roles.php', 'database/migrations/2026_12_02_100100_widen_name_key_of_roles.php'];

    protected function tearDown(): void
    {
        if (! Schema::hasTable('roles')) {
            (require base_path(self::MIGRATION))->up();
        }
        foreach (self::LATER as $migration) {
            (require base_path($migration))->up();
        }

        parent::tearDown();
    }

    public function test_existing_users_keep_their_access_and_the_migration_is_idempotent_and_reversible(): void
    {
        User::factory()->admin()->create(['email' => 'spravce@example.test']);
        User::factory()->create(['email' => 'jana@example.test']);

        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $this->assertFalse(Schema::hasTable('roles'));
        $this->assertFalse(Schema::hasColumn('users', 'role_id'));
        $this->assertSame(['spravce@example.test' => 'admin', 'jana@example.test' => 'user'], DB::table('users')->orderBy('id')->pluck('role', 'email')->all(), 'Rolled back to the text role.');
        DB::table('users')->insert(['name' => 'Nový správce', 'email' => 'novy@example.test', 'password' => 'x', 'role' => 'admin', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->insert(['name' => 'Nový uživatel', 'email' => 'petr@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        $migration->up();

        $this->assertSame(['Správce', 'Uživatel'], DB::table('roles')->orderBy('id')->pluck('name')->all());
        [$admin, $user] = DB::table('roles')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame(
            ['spravce@example.test' => $admin, 'jana@example.test' => $user, 'novy@example.test' => $admin, 'petr@example.test' => $user],
            DB::table('users')->orderBy('id')->pluck('role_id', 'email')->map(fn ($id) => (int) $id)->all(),
            'Administrators get Správce, everybody else Uživatel: nothing changes for anybody.',
        );
        $this->assertFalse(Schema::hasColumn('users', 'role'));

        (require base_path(self::MIGRATION))->up();
        $this->assertSame(2, DB::table('roles')->count(), 'Running it again changes nothing.');
        $this->assertSame(4, DB::table('users')->whereNotNull('role_id')->count());
        $this->assertTrue(User::query()->where('email', 'novy@example.test')->sole()->isAdmin());
        $this->assertFalse(User::query()->where('email', 'petr@example.test')->sole()->isAdmin());
    }

    public function test_the_default_flag_goes_to_the_system_user_role_by_id_and_the_migration_is_idempotent_and_reversible(): void
    {
        $migration = require base_path(self::LATER[1]);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('roles', 'is_default'));
        $system = (int) DB::table('roles')->where('name_key', 'uzivatel')->value('id');
        DB::table('roles')->where('id', $system)->update(['name' => 'Zaměstnanec', 'name_key' => 'zamestnanec']);
        DB::table('roles')->insert(['name' => 'Uživatel', 'name_key' => 'uzivatel', 'created_at' => now(), 'updated_at' => now()]);

        $migration->up();
        $this->assertTrue(Schema::hasColumn('roles', 'is_default'));
        $this->assertSame([$system], DB::table('roles')->where('is_default', true)->pluck('id')->map(fn ($id) => (int) $id)->all(), 'Chosen by the system flag and id, never by the name.');

        $other = (int) DB::table('roles')->where('name_key', 'uzivatel')->value('id');
        DB::table('roles')->update(['is_default' => false]);
        DB::table('roles')->where('id', $other)->update(['is_default' => true]);
        $migration->up();
        $this->assertSame([$other], DB::table('roles')->where('is_default', true)->pluck('id')->map(fn ($id) => (int) $id)->all(), 'Running it again keeps the administrator\'s choice.');
        $this->assertSame($other, User::factory()->create()->role_id);
    }
}
