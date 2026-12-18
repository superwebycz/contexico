<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 18, part G: a number a module sent stays in the register but is set aside while it equals an own number
 * or the IČO/DIČ of the document, or its type is no longer a link target of the document's type; every recomputation
 * decides again, so a later change of the document or of the settings brings it back.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('document_references', 'suppressed')) {
            Schema::table('document_references', function (Blueprint $table) {
                $table->boolean('suppressed')->default(false)->after('client_id');
            });
        }
    }

    public function down(): void
    {
        Schema::table('document_references', function (Blueprint $table) {
            $table->dropColumn('suppressed');
        });
    }
};
