<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->unsignedSmallInteger('level_order');
            $table->string('name');
            $table->timestamps();

            $table->unique(['department_id', 'level_order']);
        });

        Schema::create('workflow_level_approvers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_level_id')->constrained('workflow_levels')->cascadeOnDelete();
            $table->foreignId('user_id')->index()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['workflow_level_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_level_approvers');
        Schema::dropIfExists('workflow_levels');
    }
};
