<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 17, part F: the path of the first-page thumbnail on the private thumbnails disk, null when there is none
 * (unsupported type, not generated yet, failed or switched off). Existing files get theirs from
 * php artisan contexico:thumbnails --missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_files', function (Blueprint $table) {
            $table->string('thumbnail', 64)->nullable()->after('mime_type');
        });
        Schema::table('inbox_items', function (Blueprint $table) {
            $table->string('thumbnail', 64)->nullable()->after('mime_type');
        });
    }

    public function down(): void
    {
        Schema::table('document_files', function (Blueprint $table) {
            $table->dropColumn('thumbnail');
        });
        Schema::table('inbox_items', function (Blueprint $table) {
            $table->dropColumn('thumbnail');
        });
    }
};
