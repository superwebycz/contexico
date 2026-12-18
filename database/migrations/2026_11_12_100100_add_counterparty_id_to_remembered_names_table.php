<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 22, part A2: an approved remembered name of a counterparty points to its counterparty (written by
 * DocumentLinks); the name stays when the counterparty goes. A migration of its own that repeats safely both ways: the
 * migration of milestone 19 that creates remembered_names may be rolled back and run again, and then the table comes
 * back without this column until this migration runs again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('remembered_names', 'counterparty_id')) {
            Schema::table('remembered_names', function (Blueprint $table) {
                $table->foreignId('counterparty_id')->nullable()->after('dic')->constrained('counterparties')->nullOnDelete();
                $table->index('counterparty_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('remembered_names', 'counterparty_id')) {
            Schema::table('remembered_names', function (Blueprint $table) {
                $table->dropForeign(['counterparty_id']);
                $table->dropIndex(['counterparty_id']);
                $table->dropColumn('counterparty_id');
            });
        }
    }
};
