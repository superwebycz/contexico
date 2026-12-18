<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('module_id')->constrained('modules')->cascadeOnDelete();
            $table->date('date');
            $table->string('provider', 80);
            $table->string('model', 80);
            $table->unsignedBigInteger('requests')->default(0);
            $table->unsignedBigInteger('succeeded')->default(0);
            $table->unsignedBigInteger('failed')->default(0);
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->timestamp('updated_at')->nullable();
            $table->unique(['module_id', 'date', 'provider', 'model'], 'module_usage_unique');
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('module_usage');
    }
};
