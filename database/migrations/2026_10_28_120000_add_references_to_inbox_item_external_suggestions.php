<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 18, part G: the numbers of other documents a module found in the text of an incoming item, checked by
 * the core; copied into the register of the document when the item is filed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('inbox_item_external_suggestions', 'references')) {
            Schema::table('inbox_item_external_suggestions', function (Blueprint $table) {
                $table->json('references')->nullable()->after('summary');
            });
        }
    }

    public function down(): void
    {
        Schema::table('inbox_item_external_suggestions', function (Blueprint $table) {
            $table->dropColumn('references');
        });
    }
};
