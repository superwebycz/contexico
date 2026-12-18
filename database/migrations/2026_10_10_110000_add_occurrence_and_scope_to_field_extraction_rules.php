<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_extraction_rules', function (Blueprint $table) {
            $table->string('occurrence', 16)->nullable()->after('read');
            $table->string('after_label', 100)->nullable()->after('occurrence');
        });

        DB::table('field_extraction_rules')->where('method', 'anchor')->update(['occurrence' => 'first']);
    }

    public function down(): void
    {
        Schema::table('field_extraction_rules', function (Blueprint $table) {
            $table->dropColumn(['occurrence', 'after_label']);
        });
    }
};
