<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 19, part A3: the company and tax identifiers (IČO, DIČ) each document gives in its fields, attachment
 * texts and name, normalized. Derived data next to document_references, recomputed by DocumentLinks only; the rows go
 * with their document and attachment. Our company is never taken out here (the counterparty is computed on read).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_identifiers')) {
            Schema::create('document_identifiers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete();
                $table->string('kind', 10);
                $table->string('value', 40);
                $table->string('source', 12);
                $table->string('source_key', 100)->nullable();
                $table->foreignId('document_file_id')->nullable()->constrained('document_files')->cascadeOnDelete();
                $table->timestamp('created_at')->nullable();
                $table->index(['kind', 'value']);
                $table->index(['document_id', 'kind']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('document_identifiers');
    }
};
