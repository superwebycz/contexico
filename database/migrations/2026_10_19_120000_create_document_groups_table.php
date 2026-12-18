<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_groups')) {
            Schema::create('document_groups', function (Blueprint $table) {
                $table->id();
                $table->string('name', 40);
                $table->string('name_key', 40)->unique();
                $table->unsignedInteger('sort_order')->default(0)->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('document_types', 'group_id')) {
            Schema::table('document_types', function (Blueprint $table) {
                $table->foreignId('group_id')->nullable()->after('active')->constrained('document_groups')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('document_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('group_id');
        });
        Schema::dropIfExists('document_groups');
    }
};
