<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class DatabaseSeedingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, string|null>  $override
     */
    private function configureAdmin(array $override = []): void
    {
        config(['contexico.admin' => $override + ['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'secret-pass']]);
    }

    public function test_seeder_creates_admin_from_config_and_is_idempotent(): void
    {
        $this->configureAdmin();

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $admin = User::where('email', 'admin@example.test')->sole();
        $this->assertTrue($admin->isAdmin());
        $this->assertTrue($admin->isAdmin());
        $this->assertTrue(Hash::check('secret-pass', $admin->password));
        $this->assertNotSame('secret-pass', $admin->password);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_seeder_skips_admin_without_password(): void
    {
        $this->configureAdmin(['password' => null]);

        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_seeder_skips_admin_with_empty_password(): void
    {
        $this->configureAdmin(['password' => '']);

        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_seeder_warns_about_missing_password(): void
    {
        $this->configureAdmin(['password' => null]);

        $command = $this->artisan('db:seed');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('ADMIN_PASSWORD')->assertSuccessful();
    }

    public function test_seeder_updates_existing_user_with_same_email_and_promotes_to_admin(): void
    {
        User::factory()->create(['email' => 'admin@example.test', 'name' => 'Old', 'password' => 'old-pass']);
        $this->configureAdmin(['name' => 'New']);

        $this->seed(DatabaseSeeder::class);

        $admin = User::where('email', 'admin@example.test')->sole();
        $this->assertSame('New', $admin->name);
        $this->assertTrue($admin->isAdmin());
        $this->assertTrue(Hash::check('secret-pass', $admin->password));
        $this->assertFalse(Hash::check('old-pass', $admin->password));
    }

    public function test_seeder_does_not_touch_other_users(): void
    {
        $other = User::factory()->create(['password' => 'other-pass']);
        $this->configureAdmin();

        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('users', 2);
        $this->assertFalse(User::findOrFail($other->id)->isAdmin());
        $this->assertTrue(Hash::check('other-pass', User::findOrFail($other->id)->password));
    }

    public function test_seeded_admin_can_log_in_through_api(): void
    {
        $this->configureAdmin();
        $this->seed(DatabaseSeeder::class);

        $this->postJson('/api/login', ['email' => 'admin@example.test', 'password' => 'secret-pass'])
            ->assertOk()
            ->assertJsonPath('user.is_admin', true);
    }

    public function test_seeder_does_not_create_departments(): void
    {
        $this->configureAdmin();

        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('departments', 0);
    }

    public function test_config_defaults_come_from_environment_keys(): void
    {
        $config = require base_path('config/contexico.php');

        $this->assertArrayHasKey('name', $config['admin']);
        $this->assertArrayHasKey('email', $config['admin']);
        $this->assertArrayHasKey('password', $config['admin']);
        $this->assertArrayNotHasKey('dashboard_placeholder', $config);
    }

    public function test_migrate_with_seed_in_production_creates_no_user_and_points_to_install(): void
    {
        $this->configureAdmin();
        $this->app['env'] = 'production';

        $command = $this->artisan('db:seed', ['--force' => true]);
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('contexico:install')->assertSuccessful()->run();

        $this->assertDatabaseCount('users', 0);
        $this->app['env'] = 'testing';
    }
}
