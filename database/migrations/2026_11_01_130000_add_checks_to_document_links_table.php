<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 19, part A4: the fixed checks of an active link, kept apart from the ambiguity of its number
 * (needs_review_at). The counterparty (same, different or unknown; empty while Naše firma is empty) with the
 * identifiers of both sides it compared when they differ, the currency of the amounts, the mark "k ověření (jiná
 * protistrana)" of an automatic link, and who kept the link despite the conflict, when and with which identifiers —
 * another conflict marks the link again. Derived by DocumentLinks only. The foreign key has a guard of its own, so a
 * run that stopped after the columns (DDL is not transactional) completes when it is repeated.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('document_links', 'counterparty_check')) {
            Schema::table('document_links', function (Blueprint $table) {
                $table->string('counterparty_check', 10)->nullable();
                $table->json('counterparty_compared')->nullable();
                $table->timestamp('counterparty_review_at')->nullable();
                $table->foreignId('counterparty_kept_by')->nullable();
                $table->timestamp('counterparty_kept_at')->nullable();
                $table->json('counterparty_kept')->nullable();
                $table->string('currency_check', 10)->nullable();
            });
        }
        if (! collect(Schema::getForeignKeys('document_links'))->contains(fn (array $key) => $key['columns'] === ['counterparty_kept_by'])) {
            Schema::table('document_links', function (Blueprint $table) {
                $table->foreign('counterparty_kept_by')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('document_links', function (Blueprint $table) {
            $table->dropConstrainedForeignId('counterparty_kept_by');
            $table->dropColumn(['counterparty_check', 'counterparty_compared', 'counterparty_review_at', 'counterparty_kept_at', 'counterparty_kept', 'currency_check']);
        });
    }
};
