<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('name', 80);
            $table->string('version', 40)->nullable();
            $table->string('description', 500)->nullable();
            $table->string('author', 80)->nullable();
            $table->string('license', 40)->nullable();
            $table->string('homepage', 500)->nullable();
            $table->json('manifest')->nullable();
            $table->char('manifest_hash', 64)->nullable();
            $table->string('status', 16)->index();
            $table->string('status_reason', 40)->nullable();
            $table->json('warnings')->nullable();
            $table->json('granted_scopes')->nullable();
            $table->json('granted_events')->nullable();
            $table->string('webhook_url', 500)->nullable();
            $table->text('webhook_secret')->nullable();
            $table->foreignId('activated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('discovered_at')->nullable();
            $table->timestamps();
        });

        Schema::create('api_clients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('module_id')->nullable()->unique()->constrained('modules')->restrictOnDelete();
            $table->string('name', 80);
            $table->string('token_prefix', 12);
            $table->char('token_hash', 64)->unique();
            $table->json('scopes');
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_clients');
        Schema::dropIfExists('modules');
    }
};
