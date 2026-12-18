<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modules', function (Blueprint $table) {
            $table->string('secrets_ack_origin', 300)->nullable()->after('settings_updated_at');
            $table->timestamp('secrets_ack_at')->nullable()->after('secrets_ack_origin');
            $table->json('settings_overridden')->nullable()->after('secrets_ack_at');
            $table->timestamp('settings_overridden_at')->nullable()->after('settings_overridden');
        });
    }

    public function down(): void
    {
        Schema::table('modules', function (Blueprint $table) {
            $table->dropColumn(['secrets_ack_origin', 'secrets_ack_at', 'settings_overridden', 'settings_overridden_at']);
        });
    }
};
