<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_item_external_suggestions', function (Blueprint $table) {
            $table->string('confidence', 8)->nullable()->after('fields');
            $table->string('reason', 200)->nullable()->after('confidence');
            $table->boolean('truncated')->default(false)->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('inbox_item_external_suggestions', function (Blueprint $table) {
            $table->dropColumn(['confidence', 'reason', 'truncated']);
        });
    }
};
