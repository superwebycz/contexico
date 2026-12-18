<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 22, part A3b (the decision of the user of 2026-11-13): where the name of a counterparty comes from —
 * document (a proposal the automatic assignment took from the name field of a document, waiting for a person to confirm
 * or correct it), person (named by a person, final) or system (the demo data, final); null while it has no name. A name
 * stored before is a person's when someone named it and the system's otherwise. A migration of its own that repeats
 * safely both ways: the migration of the tables of counterparties may be rolled back and run again, and then the table
 * comes back without this column until this migration runs again; run again, it keeps what is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('counterparties', 'name_source')) {
            Schema::table('counterparties', function (Blueprint $table) {
                $table->string('name_source', 10)->nullable()->after('name');
            });
            DB::table('counterparties')->whereNotNull('name')->whereNotNull('named_by')->update(['name_source' => 'person']);
            DB::table('counterparties')->whereNotNull('name')->whereNull('named_by')->update(['name_source' => 'system']);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('counterparties', 'name_source')) {
            Schema::table('counterparties', function (Blueprint $table) {
                $table->dropColumn('name_source');
            });
        }
    }
};
