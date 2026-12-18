<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            Schema::create('roles', function (Blueprint $table) {
                $table->id();
                $table->string('name', 60);
                $table->string('name_key', 60)->unique();
                $table->string('description', 255)->nullable();
                $table->boolean('is_system')->default(false);
                $table->boolean('is_admin')->default(false);
                $table->boolean('all_types')->default(false);
                $table->boolean('can_process_inbox')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('role_document_types')) {
            Schema::create('role_document_types', function (Blueprint $table) {
                $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
                $table->foreignId('document_type_id')->constrained('document_types')->cascadeOnDelete();
                $table->primary(['role_id', 'document_type_id']);
                $table->index('document_type_id');
            });
        }

        $english = config('app.locale') === 'en';
        $now = now();
        $admin = DB::table('roles')->where('is_admin', true)->value('id') ?? DB::table('roles')->insertGetId([
            'name' => $english ? 'Administrator' : 'Správce', 'name_key' => $english ? 'administrator' : 'spravce',
            'is_system' => true, 'is_admin' => true, 'all_types' => true, 'can_process_inbox' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $user = DB::table('roles')->where('is_system', true)->where('is_admin', false)->value('id') ?? DB::table('roles')->insertGetId([
            'name' => $english ? 'User' : 'Uživatel', 'name_key' => $english ? 'user' : 'uzivatel',
            'is_system' => true, 'is_admin' => false, 'all_types' => true, 'can_process_inbox' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);

        if (! Schema::hasColumn('users', 'role_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('role_id')->nullable()->after('email');
            });
        }

        if (Schema::hasColumn('users', 'role')) {
            DB::table('users')->whereNull('role_id')->where('role', 'admin')->update(['role_id' => $admin]);
        }
        DB::table('users')->whereNull('role_id')->update(['role_id' => $user]);

        if (Schema::hasColumn('users', 'role')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('role');
            });
        }

        if (! collect(Schema::getForeignKeys('users'))->contains(fn (array $key) => $key['columns'] === ['role_id'])) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('role_id')->nullable(false)->change();
                $table->foreign('role_id')->references('id')->on('roles')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['admin', 'user'])->default('user')->after('email');
        });
        DB::table('users')->whereIn('role_id', DB::table('roles')->where('is_admin', true)->select('id'))->update(['role' => 'admin']);
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['role_id']);
            $table->dropColumn('role_id');
        });
        Schema::dropIfExists('role_document_types');
        Schema::dropIfExists('roles');
    }
};
