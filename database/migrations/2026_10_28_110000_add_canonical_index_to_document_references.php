<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 18, part F: search looks a document number up in the register without knowing its type, so the
 * register gets an index on the canonical number itself (B-tree, never FULLTEXT or LIKE).
 */
return new class extends Migration
{
    public function up(): void
    {
        $exists = collect(Schema::getIndexes('document_references'))->contains(fn (array $index) => $index['columns'] === ['canonical', 'kind']);
        if (! $exists) {
            Schema::table('document_references', function (Blueprint $table) {
                $table->index(['canonical', 'kind']);
            });
        }
    }

    public function down(): void
    {
        Schema::table('document_references', function (Blueprint $table) {
            $table->dropIndex(['canonical', 'kind']);
        });
    }
};
