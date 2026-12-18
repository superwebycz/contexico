<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_type_id')->index()->constrained('document_types')->restrictOnDelete();
            $table->unsignedInteger('type_version');
            $table->foreignId('department_id')->index()->constrained('departments')->restrictOnDelete();
            $table->string('name');
            $table->string('status', 32)->default('draft')->index();
            $table->json('metadata');
            $table->foreignId('created_by')->index()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
