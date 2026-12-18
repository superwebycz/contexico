<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_item_external_suggestions', function (Blueprint $table) {
            $table->json('dropped')->nullable()->after('truncated');
        });
    }

    public function down(): void
    {
        Schema::table('inbox_item_external_suggestions', function (Blueprint $table) {
            $table->dropColumn('dropped');
        });
    }
};
