<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['ms_client_id', 'ms_tenant', 'ms_account', 'ms_connected_at'];

    public function up(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table) {
            $table->string('ms_client_id', 64)->nullable();
            $table->string('ms_tenant', 255)->nullable();
            $table->string('ms_account', 255)->nullable();
            $table->dateTime('ms_connected_at')->nullable();
        });
    }

    public function down(): void
    {
        DB::table('mail_accounts')->where('auth', 'microsoft')->update(['enabled' => false, 'secret' => null, 'updated_at' => now()]);

        Schema::table('mail_accounts', function (Blueprint $table) {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
