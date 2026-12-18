<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 19, part B2: the hints of a module that a filed document mentions another document without a number (the
 * type, the quote checked and cleaned by the core, its dates, the attachment it came from and the client), and the
 * candidates a person rejected for a document (Není to ono, permanent). Written by DocumentLinks only; both go with
 * their documents, a hint also with its attachment and client. The candidates themselves are computed on read.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_relation_hints')) {
            Schema::create('document_relation_hints', function (Blueprint $table) {
                $table->id();
                $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete();
                $table->foreignId('type_id')->constrained('document_types')->cascadeOnDelete();
                $table->text('quote');
                $table->json('dates');
                $table->foreignId('document_file_id')->nullable()->constrained('document_files')->cascadeOnDelete();
                $table->foreignId('client_id')->constrained('api_clients')->cascadeOnDelete();
                $table->timestamp('created_at')->nullable();
                $table->index(['document_id', 'type_id']);
            });
        }

        if (! Schema::hasTable('document_hint_rejections')) {
            Schema::create('document_hint_rejections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete();
                $table->foreignId('candidate_id')->constrained('documents')->cascadeOnDelete();
                $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->nullable();
                $table->unique(['document_id', 'candidate_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('document_hint_rejections');
        Schema::dropIfExists('document_relation_hints');
    }
};
