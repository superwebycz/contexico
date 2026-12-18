<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->index()->constrained('documents')->restrictOnDelete();
            $table->string('original_name');
            $table->string('storage_key')->unique();
            $table->char('sha256', 64);
            $table->unsignedBigInteger('size');
            $table->string('mime_type', 127);
            $table->foreignId('uploaded_by')->index()->constrained('users')->restrictOnDelete();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_files');
    }
};
