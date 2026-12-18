<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('roles', 'is_default')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->boolean('is_default')->default(false)->after('is_admin');
            });
        }

        if (! DB::table('roles')->where('is_default', true)->exists()) {
            $id = DB::table('roles')->where('is_system', true)->where('is_admin', false)->orderBy('id')->value('id')
                ?? DB::table('roles')->where('is_admin', false)->orderBy('id')->value('id');
            if ($id !== null) {
                DB::table('roles')->where('id', $id)->update(['is_default' => true]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('is_default');
        });
    }
};
