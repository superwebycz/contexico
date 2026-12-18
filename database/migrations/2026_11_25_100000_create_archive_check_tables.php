<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 29 (T5): the runs of the archive check with their findings, the maintenance stamp of the content
 * verification (verified_at, written without touching updated_at) and an index on inbox_items.storage_key, so the
 * check reads the keys of one subdirectory without a pass over the whole table. Documents, attachments and incoming
 * items are not changed. Findings carry only ids and numbers, never a storage key or a path (P-19).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('archive_check_runs', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16);
            $table->string('source', 16);
            $table->foreignId('requested_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('status', 16)->index();
            $table->string('phase', 16);
            $table->json('cursor')->nullable();
            $table->unsignedBigInteger('files_total')->default(0);
            $table->unsignedBigInteger('files_done')->default(0);
            $table->unsignedBigInteger('bytes_total')->default(0);
            $table->unsignedBigInteger('bytes_done')->default(0);
            $table->unsignedBigInteger('hash_limit_bytes')->nullable();
            $table->json('counts')->nullable();
            $table->unsignedInteger('findings_stored')->default(0);
            $table->string('error', 32)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('archive_check_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('archive_check_runs')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->string('severity', 8);
            $table->foreignId('document_file_id')->nullable()->constrained('document_files')->restrictOnDelete();
            $table->foreignId('inbox_item_id')->nullable()->constrained('inbox_items')->restrictOnDelete();
            $table->unsignedBigInteger('expected_size')->nullable();
            $table->unsignedBigInteger('actual_size')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['run_id', 'severity']);
        });

        Schema::table('document_files', function (Blueprint $table) {
            $table->timestamp('verified_at')->nullable()->after('removed_at');
            $table->index(['verified_at', 'id']);
        });

        Schema::table('inbox_items', function (Blueprint $table) {
            $table->timestamp('verified_at')->nullable()->after('imported_at');
            $table->index(['verified_at', 'id']);
            $table->index('storage_key');
        });
    }

    public function down(): void
    {
        Schema::table('inbox_items', function (Blueprint $table) {
            $table->dropIndex(['storage_key']);
            $table->dropIndex(['verified_at', 'id']);
            $table->dropColumn('verified_at');
        });

        Schema::table('document_files', function (Blueprint $table) {
            $table->dropIndex(['verified_at', 'id']);
            $table->dropColumn('verified_at');
        });

        Schema::dropIfExists('archive_check_findings');
        Schema::dropIfExists('archive_check_runs');
    }
};
