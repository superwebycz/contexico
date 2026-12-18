<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_type_fields', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_type_id')->constrained('document_types')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('name');
            $table->string('key', 64);
            $table->string('data_type', 32);
            $table->boolean('required')->default(false);
            $table->unsignedInteger('position')->default(0);
            $table->json('options')->nullable();
            $table->timestamps();

            $table->unique(['document_type_id', 'version', 'key']);
            $table->index(['document_type_id', 'version', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_type_fields');
    }
};
