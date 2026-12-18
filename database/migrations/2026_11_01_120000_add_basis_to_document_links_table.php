<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 19, part A5: how a link a person added came about. The origin of such a link stays manual (a new origin
 * would count as automatic and could be removed by a recomputation); the basis is a cited number checked by the core
 * (the number as cited, where it was found and which of the two documents cites it) or, later, a suggestion of a
 * module with its quote. Empty for a link added through the dialog and for every link from before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('document_links', 'basis')) {
            Schema::table('document_links', function (Blueprint $table) {
                $table->string('basis', 10)->nullable();
                $table->string('basis_number', 120)->nullable();
                $table->string('basis_source', 10)->nullable();
                $table->string('basis_source_key', 100)->nullable();
                $table->unsignedBigInteger('basis_document_id')->nullable();
                $table->string('basis_quote', 200)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('document_links', function (Blueprint $table) {
            $table->dropColumn(['basis', 'basis_number', 'basis_source', 'basis_source_key', 'basis_document_id', 'basis_quote']);
        });
    }
};
