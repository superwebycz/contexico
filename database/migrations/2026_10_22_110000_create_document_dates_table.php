<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_dates')) {
            Schema::create('document_dates', function (Blueprint $table) {
                $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete();
                $table->date('date');
                $table->primary(['document_id', 'date']);
                $table->index(['date', 'document_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('document_dates');
    }
};
