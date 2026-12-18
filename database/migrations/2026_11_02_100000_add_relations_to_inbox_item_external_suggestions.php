<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 19, part B2: the other documents a module found mentioned without a number in the text of an incoming item
 * (type, quote cleaned by the core, dates), checked by the core; copied to the document when the item is filed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('inbox_item_external_suggestions', 'relations')) {
            Schema::table('inbox_item_external_suggestions', function (Blueprint $table) {
                $table->json('relations')->nullable()->after('references');
            });
        }
    }

    public function down(): void
    {
        Schema::table('inbox_item_external_suggestions', function (Blueprint $table) {
            $table->dropColumn('relations');
        });
    }
};
