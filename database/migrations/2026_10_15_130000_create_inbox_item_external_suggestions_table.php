<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_item_external_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inbox_item_id')->constrained('inbox_items', indexName: 'iies_inbox_item_fk')->restrictOnDelete();
            $table->foreignId('api_client_id')->constrained('api_clients', indexName: 'iies_api_client_fk')->restrictOnDelete();
            $table->foreignId('document_type_id')->nullable()->constrained('document_types', indexName: 'iies_document_type_fk')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments', indexName: 'iies_department_fk')->restrictOnDelete();
            $table->json('fields')->nullable();
            $table->timestamps();
            $table->unique(['inbox_item_id', 'api_client_id'], 'iies_item_client_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_item_external_suggestions');
    }
};
