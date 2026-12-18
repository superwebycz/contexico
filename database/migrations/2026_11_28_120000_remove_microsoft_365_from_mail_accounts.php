<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The removal of the sign-in of Microsoft 365 mailboxes (decision of the user on 2026-11-28): every mailbox with the
 * sign-in type m365 is switched off, loses its client secret and is soft-deleted, like a mailbox the administrator
 * deletes; a mailbox deleted before keeps its day of deletion. Its row, its records, its items with their sender and
 * subject, and the audit stay. What it left open is closed as on deleting it: its records still processing become
 * gone with the action skipped, its items still being taken over fail with message_gone. Then the three columns of
 * Microsoft 365 are dropped. down() adds them back empty; the mailboxes stay deleted.
 */
return new class extends Migration
{
    /**
     * The sign-in type of the removed Microsoft 365 mailboxes.
     */
    private const AUTH = 'm365';

    private const COLUMNS = ['tenant_id', 'client_id', 'secret_expires_on'];

    /**
     * Switches off and deletes the Microsoft 365 mailboxes in one transaction, then drops the columns.
     */
    public function up(): void
    {
        $accounts = DB::table('mail_accounts')->where('auth', self::AUTH)->pluck('id')->all();
        if ($accounts !== []) {
            DB::transaction(function () use ($accounts): void {
                $now = now();
                DB::table('mail_accounts')->whereIn('id', $accounts)->update(['enabled' => false, 'secret' => null, 'updated_at' => $now]);
                DB::table('mail_accounts')->whereIn('id', $accounts)->whereNull('deleted_at')->update(['deleted_at' => $now]);
                DB::table('mail_messages')->whereIn('mail_account_id', $accounts)->where('outcome', 'processing')->update(['outcome' => 'gone', 'action' => 'skipped', 'updated_at' => $now]);
                DB::table('inbox_items')->whereIn('mail_account_id', $accounts)->where('status', 'importing')->update(['status' => 'failed', 'error_code' => 'message_gone', 'updated_at' => $now]);
            });
        }

        Schema::table('mail_accounts', function (Blueprint $table) {
            $table->dropColumn(self::COLUMNS);
        });
    }

    /**
     * Adds the three columns back after secret, empty; the deleted mailboxes stay deleted.
     */
    public function down(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table) {
            $table->string('tenant_id', 64)->nullable()->after('secret');
            $table->string('client_id', 64)->nullable()->after('tenant_id');
            $table->date('secret_expires_on')->nullable()->after('client_id');
        });
    }
};
