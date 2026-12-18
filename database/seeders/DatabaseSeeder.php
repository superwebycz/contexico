<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('The seeder creates no users in production (no predefined credentials). Create the first administrator with: php artisan contexico:install');

            return;
        }

        $admin = config('contexico.admin');

        if (empty($admin['password'])) {
            $this->command?->warn('ADMIN_PASSWORD is not set in .env; admin user was not created.');

            return;
        }

        User::updateOrCreate(
            ['email' => $admin['email']],
            ['name' => $admin['name'], 'password' => $admin['password'], 'role_id' => Role::administrator()->id],
        );
    }
}
