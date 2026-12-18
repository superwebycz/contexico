<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_items', function (Blueprint $table) {
            $table->id();
            $table->string('status', 16)->index();
            $table->string('original_name', 255);
            $table->binary('source_name', 1024);
            $table->string('source_fingerprint', 64)->index();
            $table->string('archive_kind', 16)->nullable();
            $table->string('archive_path', 255)->nullable();
            $table->string('mime_type', 255)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('sha256', 64)->nullable()->index();
            $table->string('storage_key', 255)->nullable();
            $table->string('error_code', 32)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->foreignId('assigned_to')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->foreignId('document_id')->nullable()->index()->constrained('documents')->restrictOnDelete();
            $table->foreignId('converted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('converted_at')->nullable();
            $table->foreignId('duplicate_of_item_id')->nullable()->constrained('inbox_items')->restrictOnDelete();
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_items');
    }
};
