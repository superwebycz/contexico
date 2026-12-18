<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_instances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->index()->constrained('documents')->restrictOnDelete();
            $table->unsignedInteger('round');
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->string('status', 32);
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['document_id', 'round']);
        });

        Schema::create('approval_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_instance_id')->index()->constrained('approval_instances')->restrictOnDelete();
            $table->unsignedSmallInteger('level_order');
            $table->string('name');
            $table->string('status', 32)->index();
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('comment')->nullable();
            $table->timestamps();
        });

        Schema::create('approval_step_approvers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_step_id')->constrained('approval_steps')->restrictOnDelete();
            $table->foreignId('user_id')->index()->constrained('users')->restrictOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['approval_step_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_step_approvers');
        Schema::dropIfExists('approval_steps');
        Schema::dropIfExists('approval_instances');
    }
};
