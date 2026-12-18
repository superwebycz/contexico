<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 30 (T2): the mailboxes of the import from email, the record of every message taken from their watched
 * folder and the columns of incoming items that came by email. Existing items read as items of the watched folder
 * through the default of source_kind; nothing is converted. A deleted mailbox stays as a soft-deleted row with its
 * records, so every foreign key restricts and is never broken by the application. The folder of a record compares
 * byte for byte, because names of IMAP folders other than INBOX are case-sensitive and UIDVALIDITY holds per folder.
 */
return new class extends Migration
{
    /**
     * Creates the two tables and adds the columns of the mail source to inbox_items.
     */
    public function up(): void
    {
        Schema::create('mail_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->index();
            $table->boolean('enabled')->default(false);
            $table->string('auth', 16);
            $table->string('host', 255);
            $table->unsignedSmallInteger('port');
            $table->string('encryption', 8);
            $table->boolean('private_network')->default(false);
            $table->string('username', 255);
            $table->text('secret')->nullable();
            $table->string('tenant_id', 64)->nullable();
            $table->string('client_id', 64)->nullable();
            $table->date('secret_expires_on')->nullable();
            $table->unsignedInteger('epoch')->default(1);
            $table->string('folder', 255)->default('INBOX');
            $table->string('after_action', 8)->default('move');
            $table->string('processed_folder', 255)->nullable();
            $table->date('fetch_from');
            $table->timestamp('fetch_requested_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->string('last_error', 32)->nullable();
            $table->json('last_summary')->nullable();
            $table->string('notice', 32)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('mail_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mail_account_id')->constrained('mail_accounts')->restrictOnDelete();
            $table->unsignedInteger('epoch');
            $table->string('folder', 255)->collation('utf8mb4_bin');
            $table->unsignedInteger('uidvalidity');
            $table->unsignedInteger('uid');
            $table->char('message_id_hash', 64)->nullable();
            $table->string('outcome', 16);
            $table->unsignedSmallInteger('items')->default(0);
            $table->string('action', 8)->default('none');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->unique(['mail_account_id', 'epoch', 'folder', 'uidvalidity', 'uid'], 'mail_messages_epoch_uid_unique');
            $table->index(['mail_account_id', 'message_id_hash']);
        });

        Schema::table('inbox_items', function (Blueprint $table) {
            $table->string('source_kind', 8)->default('folder')->after('source_fingerprint');
            $table->foreignId('mail_account_id')->nullable()->after('source_kind')->constrained('mail_accounts')->restrictOnDelete();
            $table->foreignId('mail_message_id')->nullable()->after('mail_account_id')->constrained('mail_messages')->restrictOnDelete();
            $table->string('mail_from_address', 320)->nullable()->after('mail_message_id');
            $table->string('mail_from_name', 255)->nullable()->after('mail_from_address');
            $table->string('mail_forwarded_by', 320)->nullable()->after('mail_from_name');
            $table->string('mail_subject', 500)->nullable()->after('mail_forwarded_by');
            $table->timestamp('mail_date')->nullable()->after('mail_subject');
            $table->index(['source_kind', 'status']);
        });
    }

    /**
     * Removes the columns, keys and index of inbox_items first, then the records and the mailboxes.
     */
    public function down(): void
    {
        Schema::table('inbox_items', function (Blueprint $table) {
            $table->dropIndex(['source_kind', 'status']);
            $table->dropConstrainedForeignId('mail_message_id');
            $table->dropConstrainedForeignId('mail_account_id');
            $table->dropColumn(['source_kind', 'mail_from_address', 'mail_from_name', 'mail_forwarded_by', 'mail_subject', 'mail_date']);
        });

        Schema::dropIfExists('mail_messages');
        Schema::dropIfExists('mail_accounts');
    }
};
