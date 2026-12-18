<?php

use App\Documents\Summary;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('documents', 'summary')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->string('summary', Summary::MAX)->nullable()->after('search_text');
            });
        }

        if (! Schema::hasIndex('documents', 'documents_summary_fulltext')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->fullText('summary', 'documents_summary_fulltext');
            });
        }

        if (! Schema::hasColumn('inbox_item_external_suggestions', 'summary')) {
            Schema::table('inbox_item_external_suggestions', function (Blueprint $table) {
                $table->string('summary', Summary::MAX)->nullable()->after('dropped');
            });
        }
    }

    public function down(): void
    {
        Schema::table('inbox_item_external_suggestions', function (Blueprint $table) {
            $table->dropColumn('summary');
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->dropFullText('documents_summary_fulltext');
            $table->dropColumn('summary');
        });
    }
};
