<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->index(['created_at', 'id'], 'audit_events_created_id_index');
            $table->index(['actor_id', 'created_at', 'id'], 'audit_events_actor_created_index');
            $table->index(['subject_type', 'subject_id', 'created_at', 'id'], 'audit_events_subject_created_index');
            $table->index(['event', 'created_at', 'id'], 'audit_events_event_created_index');
        });
    }

    public function down(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->dropIndex('audit_events_created_id_index');
            $table->dropIndex('audit_events_actor_created_index');
            $table->dropIndex('audit_events_subject_created_index');
            $table->dropIndex('audit_events_event_created_index');
        });
    }
};
