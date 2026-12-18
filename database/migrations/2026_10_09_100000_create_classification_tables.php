<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_item_texts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inbox_item_id')->unique()->constrained('inbox_items')->restrictOnDelete();
            $table->string('status', 16)->index();
            $table->string('method', 16)->nullable();
            $table->unsignedInteger('pages')->nullable();
            $table->longText('content')->nullable();
            $table->boolean('content_truncated')->default(false);
            $table->string('error_code', 32)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('classification_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->integer('priority');
            $table->boolean('enabled')->default(true);
            $table->foreignId('document_type_id')->constrained('document_types')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('assign_to_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('matched_count')->default(0);
            $table->timestamp('last_matched_at')->nullable();
            $table->string('last_error', 32)->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamps();
            $table->index(['enabled', 'priority']);
        });

        Schema::create('classification_rule_conditions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('classification_rule_id')->constrained('classification_rules')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('source', 16);
            $table->string('operator', 16);
            $table->text('value');
            $table->boolean('negate')->default(false);
        });

        Schema::create('field_extraction_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_type_id')->constrained('document_types')->restrictOnDelete();
            $table->string('field_key', 64);
            $table->integer('priority');
            $table->string('method', 16);
            $table->json('labels')->nullable();
            $table->string('read', 16)->nullable();
            $table->text('pattern')->nullable();
            $table->string('last_error', 32)->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamps();
            $table->index(['document_type_id', 'field_key', 'priority']);
        });

        Schema::create('inbox_item_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inbox_item_id')->unique()->constrained('inbox_items')->restrictOnDelete();
            $table->string('status', 16);
            $table->string('provider', 32)->nullable();
            $table->foreignId('rule_id')->nullable()->constrained('classification_rules')->nullOnDelete();
            $table->foreignId('document_type_id')->nullable()->constrained('document_types')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('computed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_item_suggestions');
        Schema::dropIfExists('field_extraction_rules');
        Schema::dropIfExists('classification_rule_conditions');
        Schema::dropIfExists('classification_rules');
        Schema::dropIfExists('inbox_item_texts');
    }
};
