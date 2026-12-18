<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 26, part A1: the personal filters of the Dokumenty list ("Moje filtry"). A filter keeps only the conditions
 * of the list in the canonical shape of DocumentListCriteria and the sort, never documents; only DocumentFilterLibrary
 * writes it. The name is unique per owner by its key (Role::key, up to five characters per character of a name of
 * 60, hence 300; compared byte for byte, because the key of a name in another script falls back to its lower case and a
 * Unicode collation would take different emoji for the same name), and the filters of a user go with the user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_filters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('name_key', 300)->collation('utf8mb4_bin');
            $table->json('criteria');
            $table->string('sort', 20)->nullable();
            $table->unsignedInteger('sort_order');
            $table->timestamps();
            $table->unique(['user_id', 'name_key']);
            $table->index(['user_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_filters');
    }
};
