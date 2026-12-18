<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Milestone 30, part A (T2): the one migration of the import from email. Two tables (mailboxes and the record of
 * their messages) and eight columns of incoming items; existing items read as items of the watched folder through the
 * default of source_kind, nothing is converted. A deleted mailbox is a soft-deleted row, so its name is not unique in
 * the database (the request checks it among the mailboxes that are not deleted) and every foreign key restricts.
 */
class Milestone30SchemaTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_11_26_100000_create_mail_import_tables.php';

    private const REMOVAL = '2026_11_28_120000_remove_microsoft_365_from_mail_accounts.php';

    private const MICROSOFT = '2026_12_05_100000_add_microsoft_sign_in_to_mail_accounts.php';

    /**
     * Every column in the order of the table with its type and whether it is nullable.
     *
     * @return array<string, string>
     */
    private static function columns(string $table): array
    {
        return collect(Schema::getColumns($table))->mapWithKeys(fn (array $c) => [$c['name'] => $c['type'].($c['nullable'] ? ' null' : '')])->all();
    }

    /**
     * Every foreign key of the table as column => foreign table/on delete.
     *
     * @return array<string, string>
     */
    private static function foreignKeys(string $table): array
    {
        return collect(Schema::getForeignKeys($table))->mapWithKeys(fn (array $key) => [implode(',', $key['columns']) => $key['foreign_table'].'/'.strtolower((string) $key['on_delete'])])->sortKeys()->all();
    }

    /**
     * Every index except the primary key as columns => unique.
     *
     * @return array<string, bool>
     */
    private static function indexes(string $table): array
    {
        return collect(Schema::getIndexes($table))->reject(fn (array $i) => $i['primary'])->mapWithKeys(fn (array $i) => [implode(',', $i['columns']) => (bool) $i['unique']])->sortKeys()->all();
    }

    /**
     * A mailbox row with only the columns that have no default.
     *
     * @param  array<string, mixed>  $overrides
     */
    private static function insertAccount(int $createdBy, array $overrides = []): int
    {
        return DB::table('mail_accounts')->insertGetId([
            'name' => 'Faktury', 'auth' => 'password', 'host' => 'imap.example.test', 'port' => 993, 'encryption' => 'ssl',
            'username' => 'faktury@example.test', 'fetch_from' => '2026-11-19', 'created_by' => $createdBy, ...$overrides,
        ]);
    }

    /**
     * A record row with only the columns that have no default.
     *
     * @param  array<string, mixed>  $overrides
     */
    private static function insertMessage(int $accountId, array $overrides = []): int
    {
        return DB::table('mail_messages')->insertGetId(['mail_account_id' => $accountId, 'epoch' => 1, 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 1, 'outcome' => 'processing', ...$overrides]);
    }

    public function test_mail_accounts_has_exactly_the_specified_columns_types_and_nullability(): void
    {
        $this->assertSame([
            'id' => 'bigint(20) unsigned', 'name' => 'varchar(120)', 'enabled' => 'tinyint(1)', 'auth' => 'varchar(16)', 'host' => 'varchar(255)',
            'port' => 'smallint(5) unsigned', 'encryption' => 'varchar(8)', 'private_network' => 'tinyint(1)', 'username' => 'varchar(255)',
            'secret' => 'text null',
            'epoch' => 'int(10) unsigned', 'folder' => 'varchar(255)', 'after_action' => 'varchar(8)', 'processed_folder' => 'varchar(255) null', 'fetch_from' => 'date',
            'fetch_requested_at' => 'datetime null', 'last_run_at' => 'datetime null', 'last_success_at' => 'datetime null',
            'last_error_at' => 'datetime null', 'last_error' => 'varchar(32) null', 'last_summary' => 'json null', 'notice' => 'varchar(32) null',
            'created_by' => 'bigint(20) unsigned', 'deleted_at' => 'datetime null', 'created_at' => 'datetime null', 'updated_at' => 'datetime null',
            'ms_client_id' => 'varchar(64) null', 'ms_tenant' => 'varchar(255) null', 'ms_account' => 'varchar(255) null', 'ms_connected_at' => 'datetime null',
        ], self::columns('mail_accounts'));
        $this->assertFalse(Schema::hasColumn('mail_accounts', 'password'), 'The column of the secret is called secret (P-21).');
    }

    public function test_mail_messages_has_exactly_the_specified_columns_types_and_nullability(): void
    {
        $this->assertSame([
            'id' => 'bigint(20) unsigned', 'mail_account_id' => 'bigint(20) unsigned', 'epoch' => 'int(10) unsigned', 'folder' => 'varchar(255)', 'uidvalidity' => 'int(10) unsigned',
            'uid' => 'int(10) unsigned', 'message_id_hash' => 'char(64) null', 'outcome' => 'varchar(16)', 'items' => 'smallint(5) unsigned',
            'action' => 'varchar(8)', 'attempts' => 'tinyint(3) unsigned', 'received_at' => 'datetime null', 'created_at' => 'datetime null', 'updated_at' => 'datetime null',
        ], self::columns('mail_messages'));
        $this->assertSame('utf8mb4_bin', collect(Schema::getColumns('mail_messages'))->firstWhere('name', 'folder')['collation'] ?? null, 'Folder names other than INBOX are case-sensitive in IMAP.');
    }

    public function test_the_new_columns_of_inbox_items_have_their_types(): void
    {
        $columns = self::columns('inbox_items');

        $this->assertSame([
            'source_kind' => 'varchar(8)', 'mail_account_id' => 'bigint(20) unsigned null', 'mail_message_id' => 'bigint(20) unsigned null',
            'mail_from_address' => 'varchar(320) null', 'mail_from_name' => 'varchar(255) null', 'mail_forwarded_by' => 'varchar(320) null',
            'mail_subject' => 'varchar(500) null', 'mail_date' => 'datetime null',
        ], array_intersect_key($columns, array_flip(['source_kind', 'mail_account_id', 'mail_message_id', 'mail_from_address', 'mail_from_name', 'mail_forwarded_by', 'mail_subject', 'mail_date'])));
        $this->assertSame(['source_name', 'source_fingerprint'], array_values(array_filter(['source_name', 'source_fingerprint'], fn (string $c) => ! str_ends_with($columns[$c], ' null'))), 'Both stay NOT NULL; an item from email has a synthetic name and fingerprint.');
    }

    public function test_indexes_unique_keys_and_foreign_keys_of_both_tables(): void
    {
        $this->assertSame(['created_by' => false, 'name' => false], self::indexes('mail_accounts'), 'The name is indexed but not unique: a deleted mailbox keeps its name.');
        $this->assertSame(['mail_account_id,epoch,folder,uidvalidity,uid' => true, 'mail_account_id,message_id_hash' => false], self::indexes('mail_messages'), 'The Message-ID is looked up across the epochs of a mailbox.');
        $this->assertFalse(self::indexes('inbox_items')['source_kind,status'] ?? true, 'The list of incoming items filters by source and status.');

        $this->assertSame(['created_by' => 'users/restrict'], self::foreignKeys('mail_accounts'));
        $this->assertSame(['mail_account_id' => 'mail_accounts/restrict'], self::foreignKeys('mail_messages'));
        $this->assertSame('mail_accounts/restrict', self::foreignKeys('inbox_items')['mail_account_id'] ?? null);
        $this->assertSame('mail_messages/restrict', self::foreignKeys('inbox_items')['mail_message_id'] ?? null);
    }

    public function test_defaults_keep_a_new_mailbox_off_and_existing_items_from_the_folder(): void
    {
        $user = User::factory()->create();
        $account = self::insertAccount($user->id);
        $message = self::insertMessage($account);
        DB::table('inbox_items')->insert(['status' => 'new', 'original_name' => 'a.pdf', 'source_name' => 'a.pdf', 'source_fingerprint' => str_repeat('a', 64), 'attempts' => 0]);

        $this->assertSame(
            ['enabled' => 0, 'private_network' => 0, 'epoch' => 1, 'folder' => 'INBOX', 'after_action' => 'move', 'secret' => null, 'processed_folder' => null, 'last_summary' => null, 'notice' => null, 'deleted_at' => null],
            (array) DB::table('mail_accounts')->where('id', $account)->first(['enabled', 'private_network', 'epoch', 'folder', 'after_action', 'secret', 'processed_folder', 'last_summary', 'notice', 'deleted_at']),
            'A new mailbox is saved switched off (refinement 1), the action is a move (refinement 2) and the private network is off (refinement 4).',
        );
        $this->assertSame(['items' => 0, 'action' => 'none', 'attempts' => 0, 'message_id_hash' => null], (array) DB::table('mail_messages')->where('id', $message)->first(['items', 'action', 'attempts', 'message_id_hash']));
        $this->assertThrows(fn () => DB::table('mail_messages')->insert(['mail_account_id' => $account, 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 2, 'outcome' => 'processing']), QueryException::class);
        $this->assertSame(
            ['source_kind' => 'folder', 'mail_account_id' => null, 'mail_message_id' => null, 'mail_from_address' => null, 'mail_from_name' => null, 'mail_forwarded_by' => null, 'mail_subject' => null, 'mail_date' => null],
            (array) DB::table('inbox_items')->first(['source_kind', 'mail_account_id', 'mail_message_id', 'mail_from_address', 'mail_from_name', 'mail_forwarded_by', 'mail_subject', 'mail_date']),
        );
    }

    public function test_a_message_is_recorded_once_per_mailbox_folder_uidvalidity_and_uid(): void
    {
        $user = User::factory()->create();
        $account = self::insertAccount($user->id);
        $other = self::insertAccount($user->id, ['name' => 'Smlouvy']);
        self::insertMessage($account, ['uid' => 4294967295, 'uidvalidity' => 4294967295]);
        self::insertMessage($account, ['folder' => 'Faktury', 'uid' => 7]);
        self::insertMessage($account, ['folder' => 'faktury', 'uid' => 7]);
        self::insertMessage($account, ['uidvalidity' => 2, 'uid' => 4294967295]);
        self::insertMessage($other, ['uid' => 4294967295, 'uidvalidity' => 4294967295]);
        self::insertMessage($account, ['epoch' => 2, 'folder' => 'Faktury', 'uid' => 7]);
        self::insertMessage($account, ['epoch' => 4294967295, 'uid' => 4294967295, 'uidvalidity' => 4294967295]);

        $this->assertSame(7, DB::table('mail_messages')->count(), 'The largest UID and UIDVALIDITY fit; folders differing in case, another epoch and another mailbox are other messages.');
        $this->assertThrows(fn () => self::insertMessage($account, ['folder' => 'Faktury', 'uid' => 7]), QueryException::class);
        $this->assertThrows(fn () => self::insertMessage($account, ['epoch' => 2, 'folder' => 'Faktury', 'uid' => 7]), QueryException::class);
    }

    public function test_a_deleted_mailbox_keeps_its_name_its_records_and_its_items(): void
    {
        $user = User::factory()->create();
        $deleted = self::insertAccount($user->id, ['deleted_at' => now()]);
        $again = self::insertAccount($user->id);
        $message = self::insertMessage($deleted);
        DB::table('inbox_items')->insert(['status' => 'failed', 'original_name' => 'a.pdf', 'source_name' => 'mail:1/1/1/2', 'source_fingerprint' => str_repeat('b', 64), 'attempts' => 0, 'source_kind' => 'mail', 'mail_account_id' => $deleted, 'mail_message_id' => $message]);

        $this->assertSame(2, DB::table('mail_accounts')->where('name', 'Faktury')->count(), 'A mailbox added again under the same name is a new row (refinement 11).');
        $this->assertNotSame($deleted, $again);
        $this->assertThrows(fn () => DB::table('mail_messages')->where('id', $message)->delete(), QueryException::class);
        $this->assertThrows(fn () => DB::table('mail_accounts')->where('id', $deleted)->delete(), QueryException::class);
        DB::table('inbox_items')->update(['mail_message_id' => null]);
        $this->assertThrows(fn () => DB::table('mail_accounts')->where('id', $deleted)->delete(), QueryException::class);
        $this->assertThrows(fn () => DB::table('users')->where('id', $user->id)->delete(), QueryException::class);
    }

    public function test_the_migration_sorts_after_milestone_29_and_converts_nothing(): void
    {
        $migrations = array_map('basename', glob(database_path('migrations/*.php')) ?: []);
        sort($migrations);

        $this->assertContains(self::MIGRATION, $migrations);
        $this->assertGreaterThan('2026_11_25_100000', substr(self::MIGRATION, 0, 17));
        $this->assertSame([self::REMOVAL, self::MICROSOFT], array_values(array_filter($migrations, fn (string $name) => $name !== self::MIGRATION && str_contains($name, 'mail'))), 'Milestone 30 has one migration; the later ones remove Microsoft 365 and add the sign-in with Microsoft 365 of milestone 33.');
        $this->assertDoesNotMatchRegularExpression('/InboxScanner|InboxImporter|Artisan::call|->update\(|->insert\(|DB::/', (string) file_get_contents(database_path('migrations/'.self::MIGRATION)));
        foreach (['mail_accounts', 'mail_messages'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }
}
