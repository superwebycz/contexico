<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->foreignId('created_via_client_id')->nullable()->after('created_by')->constrained('api_clients')->restrictOnDelete();
        });

        Schema::table('audit_events', function (Blueprint $table) {
            $table->foreignId('client_id')->nullable()->after('actor_id')->constrained('api_clients')->restrictOnDelete();
            $table->index(['client_id', 'created_at', 'id'], 'audit_events_client_created_index');
        });

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_client_id')->constrained('api_clients')->restrictOnDelete();
            $table->string('key', 64);
            $table->char('request_hash', 64);
            $table->foreignId('document_id')->nullable()->constrained('documents')->restrictOnDelete();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
            $table->unique(['api_client_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
        Schema::table('audit_events', function (Blueprint $table) {
            $table->dropIndex('audit_events_client_created_index');
            $table->dropConstrainedForeignId('client_id');
        });
        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_via_client_id');
        });
    }
};
