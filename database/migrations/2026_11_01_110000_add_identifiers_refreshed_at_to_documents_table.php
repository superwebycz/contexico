<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 19, part A3: when the identifiers of a document were last recomputed. Empty for every document recomputed
 * before identifiers existed and for those of a type that has just started or stopped taking part in linking: until the
 * next recomputation the counterparty of the document is unknown, never "none" (contexico:link-documents picks them up).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('documents', 'identifiers_refreshed_at')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->timestamp('identifiers_refreshed_at')->nullable()->after('links_refreshed_at');
            });
        }
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('identifiers_refreshed_at');
        });
    }
};
