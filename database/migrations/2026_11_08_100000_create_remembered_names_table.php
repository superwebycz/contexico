<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 19, part B3: the remembered names of counterparties — a name as written in a document, folded for the
 * comparison (unique), and the IČO and DIČ taken from the other document of a link. An author proposes one, an
 * administrator approves it (or creates one himself); only an approved name gives documents an identifier. The name is
 * a rule of its own: it stays when the documents it was proposed at go. The identifiers a name gave go with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('remembered_names')) {
            Schema::create('remembered_names', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('folded', 150)->unique();
                $table->string('ico', 40)->nullable();
                $table->string('dic', 40)->nullable();
                $table->foreignId('document_id')->nullable()->constrained('documents')->nullOnDelete();
                $table->foreignId('source_document_id')->nullable()->constrained('documents')->nullOnDelete();
                $table->foreignId('proposed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('document_identifiers', 'remembered_name_id')) {
            Schema::table('document_identifiers', function (Blueprint $table) {
                $table->foreignId('remembered_name_id')->nullable()->after('document_file_id')->constrained('remembered_names')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('document_identifiers', 'remembered_name_id')) {
            DB::table('document_identifiers')->whereNotNull('remembered_name_id')->delete();
            Schema::table('document_identifiers', function (Blueprint $table) {
                $table->dropConstrainedForeignId('remembered_name_id');
            });
        }
        Schema::dropIfExists('remembered_names');
    }
};
