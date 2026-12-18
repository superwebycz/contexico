<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 18: links between documents. The register of numbers (each document's own numbers and the numbers it
 * cites, normalized) is derived data next to document_dates, except the rows a module sent; a link is one row per pair
 * whatever the direction, never mirrored, and a removal by a person stays as a logical removal. The linking settings
 * of a document type are presentation of the type, not a new type version (P-11).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_references')) {
            Schema::create('document_references', function (Blueprint $table) {
                $table->id();
                $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete();
                $table->string('kind', 10);
                $table->foreignId('type_id')->constrained('document_types')->cascadeOnDelete();
                $table->string('number', 120);
                $table->string('canonical', 120);
                $table->string('source', 10);
                $table->string('source_key', 100)->nullable();
                $table->foreignId('document_file_id')->nullable()->constrained('document_files')->cascadeOnDelete();
                $table->foreignId('client_id')->nullable()->constrained('api_clients')->cascadeOnDelete();
                $table->timestamp('created_at')->nullable();
                $table->index(['kind', 'type_id', 'canonical']);
                $table->index(['document_id', 'kind']);
            });
        }

        if (! Schema::hasTable('document_links')) {
            Schema::create('document_links', function (Blueprint $table) {
                $table->id();
                $table->foreignId('document_a_id')->constrained('documents')->cascadeOnDelete();
                $table->foreignId('document_b_id')->constrained('documents')->cascadeOnDelete();
                $table->string('direction', 10)->nullable();
                $table->string('origin', 10);
                $table->string('number', 120)->nullable();
                $table->string('source', 10)->nullable();
                $table->string('source_key', 100)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('client_id')->nullable()->constrained('api_clients')->nullOnDelete();
                $table->unsignedBigInteger('source_document_id')->nullable();
                $table->unsignedBigInteger('review_document_id')->nullable();
                $table->json('kept_candidates')->nullable();
                $table->timestamp('needs_review_at')->nullable();
                $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('confirmed_at')->nullable();
                $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('removed_at')->nullable();
                $table->timestamps();
                $table->unique(['document_a_id', 'document_b_id']);
                $table->index(['document_b_id', 'document_a_id']);
            });
        }

        if (! Schema::hasTable('document_type_linking')) {
            Schema::create('document_type_linking', function (Blueprint $table) {
                $table->foreignId('document_type_id')->primary()->constrained('document_types')->cascadeOnDelete();
                $table->json('own_fields');
                $table->json('own_labels');
                $table->boolean('own_from_name')->default(false);
                $table->json('search_words');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('document_type_link_targets')) {
            Schema::create('document_type_link_targets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('document_type_id')->constrained('document_types')->cascadeOnDelete();
                $table->foreignId('target_type_id')->constrained('document_types')->cascadeOnDelete();
                $table->json('fields');
                $table->json('labels');
                $table->timestamps();
                $table->unique(['document_type_id', 'target_type_id'], 'link_targets_type_target_unique');
            });
        }

        if (! Schema::hasColumn('documents', 'links_refreshed_at')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->timestamp('links_refreshed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('documents', 'links_refreshed_at')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->dropColumn('links_refreshed_at');
            });
        }
        Schema::dropIfExists('document_type_link_targets');
        Schema::dropIfExists('document_type_linking');
        Schema::dropIfExists('document_links');
        Schema::dropIfExists('document_references');
    }
};
