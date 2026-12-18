<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * The removal of the sign-in of Microsoft 365 (decision of the user on 2026-11-28): up() switches off and soft-deletes
 * every mailbox with the sign-in type m365 without its secret, closes what it left open like deleting a mailbox does,
 * keeps its records and items and drops the three columns of Microsoft 365; a mailbox with a password stays as it
 * was. down() adds the columns back empty while the mailboxes stay deleted. DDL commits, so the test runs on committed
 * data and always ends with the schema after all migrations.
 */
class Microsoft365RemovalMigrationTest extends TestCase
{
    use CommitsFulltextData;

    private const MIGRATION = 'database/migrations/2026_11_28_120000_remove_microsoft_365_from_mail_accounts.php';

    private const COLUMNS = ['tenant_id', 'client_id', 'secret_expires_on'];

    protected function tearDown(): void
    {
        if (Schema::hasColumn('mail_accounts', 'tenant_id')) {
            (require base_path(self::MIGRATION))->up();
        }

        parent::tearDown();
    }

    /**
     * Columns in their order with type and nullability, indexes and foreign keys of mail_accounts.
     *
     * @return list<mixed>
     */
    private static function schema(): array
    {
        return [
            array_map(fn (array $column) => [$column['name'], $column['type'], $column['nullable']], Schema::getColumns('mail_accounts')),
            collect(Schema::getIndexes('mail_accounts'))->map(fn (array $index) => [$index['columns'], $index['unique']])->sortBy(fn (array $index) => implode(',', $index[0]))->values()->all(),
            collect(Schema::getForeignKeys('mail_accounts'))->map(fn (array $key) => [$key['columns'], $key['foreign_table'], strtolower((string) $key['on_delete'])])->sortBy(fn (array $key) => implode(',', $key[0]))->values()->all(),
        ];
    }

    /**
     * A mailbox row with the columns that have no default.
     *
     * @param  array<string, mixed>  $overrides
     */
    private static function insertAccount(int $createdBy, array $overrides): int
    {
        return DB::table('mail_accounts')->insertGetId([
            'auth' => 'password', 'host' => 'imap.example.test', 'port' => 993, 'encryption' => 'ssl', 'username' => 'faktury@example.test',
            'fetch_from' => '2026-11-19', 'created_by' => $createdBy, 'created_at' => '2026-11-27 10:00:00', 'updated_at' => '2026-11-27 10:00:00', ...$overrides,
        ]);
    }

    /**
     * An item of a mailbox with the columns that have no default.
     */
    private static function insertItem(int $accountId, string $status, string $name): int
    {
        return DB::table('inbox_items')->insertGetId([
            'status' => $status, 'original_name' => $name, 'source_name' => 'mail:'.$accountId.'/'.$name, 'source_fingerprint' => hash('sha256', $accountId.$name),
            'attempts' => 0, 'source_kind' => 'mail', 'mail_account_id' => $accountId, 'mail_from_address' => 'dodavatel@example.test', 'mail_subject' => 'Faktura '.$name,
        ]);
    }

    public function test_up_deletes_the_microsoft_365_mailboxes_keeps_their_evidence_and_drops_the_columns(): void
    {
        $after = self::schema();
        (require base_path(self::MIGRATION))->down();
        $user = User::factory()->create();
        $password = self::insertAccount($user->id, ['name' => 'Faktury', 'enabled' => true, 'secret' => 'stored-password-value']);
        $microsoft = self::insertAccount($user->id, ['name' => 'Microsoft 365', 'enabled' => true, 'auth' => 'm365', 'host' => 'outlook.office365.com', 'secret' => 'stored-client-secret',
            'tenant_id' => '00000000-0000-4000-8000-000000000001', 'client_id' => '00000000-0000-4000-8000-000000000002', 'secret_expires_on' => '2027-01-31']);
        $deleted = self::insertAccount($user->id, ['name' => 'Microsoft 365 smazaná', 'auth' => 'm365', 'host' => 'outlook.office365.com', 'deleted_at' => '2026-11-27 12:00:00']);
        $processing = DB::table('mail_messages')->insertGetId(['mail_account_id' => $microsoft, 'epoch' => 1, 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => 1, 'outcome' => 'processing']);
        $imported = DB::table('mail_messages')->insertGetId(['mail_account_id' => $microsoft, 'epoch' => 1, 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => 2, 'outcome' => 'imported', 'items' => 1, 'action' => 'done']);
        $importing = self::insertItem($microsoft, 'importing', 'rozpracovana.pdf');
        $taken = self::insertItem($microsoft, 'new', 'prevzata.pdf');
        $passwordImporting = self::insertItem($password, 'importing', 'heslo.pdf');
        $this->travelTo(Carbon::parse('2026-11-28 09:00:00'));

        (require base_path(self::MIGRATION))->up();

        $this->assertSame($after, self::schema(), 'The schema after all migrations.');
        foreach (self::COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('mail_accounts', $column), $column);
        }
        $this->assertSame(3, DB::table('mail_accounts')->count(), 'Every mailbox keeps its row.');
        $this->assertSame([0, null, '2026-11-28 09:00:00'], self::state($microsoft), 'Switched off, without the client secret, deleted now.');
        $this->assertSame([0, null, '2026-11-27 12:00:00'], self::state($deleted), 'A mailbox deleted before keeps its day of deletion.');
        $this->assertSame([1, 'stored-password-value', null], self::state($password), 'A mailbox with a password stays as it was.');
        $this->assertSame(['Microsoft 365', 'faktury@example.test'], array_values((array) DB::table('mail_accounts')->where('id', $microsoft)->first(['name', 'username'])), 'The label of its items stays.');
        $this->assertSame(['gone', 'skipped'], array_values((array) DB::table('mail_messages')->where('id', $processing)->first(['outcome', 'action'])));
        $this->assertSame(['imported', 'done'], array_values((array) DB::table('mail_messages')->where('id', $imported)->first(['outcome', 'action'])), 'A finished record stays.');
        $this->assertSame(['failed', 'message_gone'], array_values((array) DB::table('inbox_items')->where('id', $importing)->first(['status', 'error_code'])), 'No item stays being taken over.');
        $this->assertSame(['new', null, 'dodavatel@example.test', 'Faktura prevzata.pdf'], array_values((array) DB::table('inbox_items')->where('id', $taken)->first(['status', 'error_code', 'mail_from_address', 'mail_subject'])));
        $this->assertSame(['importing', null], array_values((array) DB::table('inbox_items')->where('id', $passwordImporting)->first(['status', 'error_code'])), 'The items of a mailbox with a password are not touched.');
    }

    public function test_down_adds_the_three_columns_back_empty_and_the_mailboxes_stay_deleted(): void
    {
        $after = self::schema();
        (require base_path(self::MIGRATION))->down();
        $user = User::factory()->create();
        $microsoft = self::insertAccount($user->id, ['name' => 'Microsoft 365', 'enabled' => true, 'auth' => 'm365', 'secret' => 'stored-client-secret', 'tenant_id' => 'contoso.onmicrosoft.com']);
        (require base_path(self::MIGRATION))->up();

        (require base_path(self::MIGRATION))->down();

        $columns = collect(Schema::getColumns('mail_accounts'))->keyBy('name');
        $names = array_map('strval', $columns->keys()->all());
        $this->assertSame(['secret', 'tenant_id', 'client_id', 'secret_expires_on', 'epoch'], array_slice($names, (int) array_search('secret', $names, true), 5), 'Back after secret, in their order.');
        $this->assertSame([['varchar(64)', true], ['varchar(64)', true], ['date', true]], array_map(fn (string $column) => [$columns[$column]['type'], $columns[$column]['nullable']], self::COLUMNS));
        $this->assertSame([null, null, null], array_values((array) DB::table('mail_accounts')->where('id', $microsoft)->first(self::COLUMNS)), 'The columns come back empty.');
        $this->assertNotNull(DB::table('mail_accounts')->where('id', $microsoft)->value('deleted_at'), 'The mailbox stays deleted.');

        (require base_path(self::MIGRATION))->up();

        $this->assertSame($after, self::schema());
    }

    /**
     * Whether the mailbox is switched on, its stored secret and when it was deleted.
     *
     * @return array{0: int, 1: string|null, 2: string|null}
     */
    private static function state(int $id): array
    {
        $row = DB::table('mail_accounts')->where('id', $id)->first(['enabled', 'secret', 'deleted_at']);

        return [(int) $row?->enabled, $row?->secret, $row?->deleted_at];
    }
}
