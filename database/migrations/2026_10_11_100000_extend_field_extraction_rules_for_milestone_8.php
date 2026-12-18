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
            $table->smallInteger('occurrence_number')->default(1)->after('read');
            $table->json('scope_after')->nullable()->after('occurrence_number');
            $table->json('scope_before')->nullable()->after('scope_after');
        });

        DB::table('field_extraction_rules')->where('occurrence', 'last')->update(['occurrence_number' => -1]);
        DB::table('field_extraction_rules')->whereNotNull('after_label')->get(['id', 'after_label'])
            ->each(fn (object $rule) => DB::table('field_extraction_rules')->where('id', $rule->id)->update(['scope_after' => json_encode([$rule->after_label], JSON_UNESCAPED_UNICODE)]));
        DB::table('field_extraction_rules')->where('read', 'line')->update(['read' => 'line_full']);

        Schema::table('field_extraction_rules', function (Blueprint $table) {
            $table->dropColumn(['occurrence', 'after_label']);
        });
        Schema::table('field_extraction_rules', function (Blueprint $table) {
            $table->renameColumn('occurrence_number', 'occurrence');
        });
    }

    public function down(): void
    {
        Schema::table('field_extraction_rules', function (Blueprint $table) {
            $table->string('after_label', 100)->nullable()->after('read');
        });
        DB::table('field_extraction_rules')->where('read', 'line_full')->update(['read' => 'line']);
        DB::table('field_extraction_rules')->whereNotNull('scope_after')->get(['id', 'scope_after'])
            ->each(fn (object $rule) => DB::table('field_extraction_rules')->where('id', $rule->id)->update(['after_label' => json_decode((string) $rule->scope_after, true)[0] ?? null]));

        Schema::table('field_extraction_rules', function (Blueprint $table) {
            $table->dropColumn(['scope_after', 'scope_before']);
        });
        Schema::table('field_extraction_rules', function (Blueprint $table) {
            $table->string('occurrence_text', 16)->nullable()->after('read');
        });
        DB::table('field_extraction_rules')->where('method', 'anchor')->update(['occurrence_text' => DB::raw("CASE WHEN occurrence = -1 THEN 'last' ELSE 'first' END")]);
        Schema::table('field_extraction_rules', function (Blueprint $table) {
            $table->dropColumn('occurrence');
        });
        Schema::table('field_extraction_rules', function (Blueprint $table) {
            $table->renameColumn('occurrence_text', 'occurrence');
        });
    }
};
