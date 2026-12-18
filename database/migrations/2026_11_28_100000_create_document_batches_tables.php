<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 31 (T1): the bulk changes of documents and one item per document of each. A change keeps its author, the
 * action and its value, how the documents were chosen (the criteria only for the record, never evaluated again), its
 * state and final counts; an undo points at the change it undoes, and active_undo_of (the same id while the undo is
 * queued, running or done, NULL when it stopped or failed) lets every change be undone once while a stopped or failed
 * undo can run again. An item keeps the value before and the value written, so the change can be undone by comparing
 * values. Existing documents are not converted. The application deletes no document, so an item restricts the
 * deletion of its document (the cleanup of the scenarios deletes the items first) and goes with its change. The
 * indexes come before the foreign keys, so no key gets a second index of its own.
 */
return new class extends Migration
{
    /**
     * Creates the two tables.
     */
    public function up(): void
    {
        Schema::create('document_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('action', 24);
            $table->json('value');
            $table->string('selection', 8);
            $table->json('criteria')->nullable();
            $table->foreignId('undo_of')->nullable();
            $table->unsignedBigInteger('active_undo_of')->nullable();
            $table->string('status', 12);
            $table->unsignedInteger('total');
            $table->json('counts')->nullable();
            $table->string('error', 32)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->foreignId('stopped_by')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index('status');
            $table->index(['user_id', 'id']);
            $table->index('undo_of');
            $table->unique('active_undo_of');
            $table->index('stopped_by');
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('undo_of')->references('id')->on('document_batches')->restrictOnDelete();
            $table->foreign('stopped_by')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('document_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_batch_id');
            $table->foreignId('document_id');
            $table->unsignedInteger('position');
            $table->string('outcome', 12);
            $table->string('reason', 32)->nullable();
            $table->json('previous_value')->nullable();
            $table->json('written_value')->nullable();
            $table->unsignedBigInteger('audit_event_id')->nullable();
            $table->timestamps();
            $table->unique(['document_batch_id', 'document_id']);
            $table->index(['document_batch_id', 'outcome', 'position']);
            $table->index('document_id');
            $table->foreign('document_batch_id')->references('id')->on('document_batches')->cascadeOnDelete();
            $table->foreign('document_id')->references('id')->on('documents')->restrictOnDelete();
        });
    }

    /**
     * Drops both tables, the items first.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_batch_items');
        Schema::dropIfExists('document_batches');
    }
};
