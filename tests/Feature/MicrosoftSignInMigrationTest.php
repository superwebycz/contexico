<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

class MicrosoftSignInMigrationTest extends TestCase
{
    use CommitsFulltextData;

    private const MIGRATION = 'database/migrations/2026_12_05_100000_add_microsoft_sign_in_to_mail_accounts.php';

    private const COLUMNS = ['ms_client_id', 'ms_tenant', 'ms_account', 'ms_connected_at'];

    protected function tearDown(): void
    {
        if (! Schema::hasColumn('mail_accounts', 'ms_client_id')) {
            (require base_path(self::MIGRATION))->up();
        }

        parent::tearDown();
    }

    /**
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    private static function columns(): array
    {
        return array_values(array_map(fn (array $column) => [(string) $column['name'], (string) $column['type'], (bool) $column['nullable']], Schema::getColumns('mail_accounts')));
    }

    public function test_the_columns_come_last_and_down_removes_them_and_switches_off_microsoft_365_without_its_token(): void
    {
        $after = self::columns();
        $this->assertSame([['updated_at', 'datetime', true], ['ms_client_id', 'varchar(64)', true], ['ms_tenant', 'varchar(255)', true], ['ms_account', 'varchar(255)', true], ['ms_connected_at', 'datetime', true]], array_slice($after, -5));
        $this->assertSame([], array_values(array_intersect(['tenant_id', 'client_id', 'secret_expires_on'], array_column($after, 0))), 'The names never meet the columns of milestone 30.');
        $user = User::factory()->create();
        $id = DB::table('mail_accounts')->insertGetId(['name' => 'Faktury M365', 'auth' => 'microsoft', 'host' => 'outlook.office365.com', 'port' => 993, 'encryption' => 'ssl', 'username' => 'faktury@contoso.test',
            'secret' => 'stored-token-value', 'enabled' => true, 'ms_client_id' => '3c4d5e6f-7a8b-4c9d-8e0f-1a2b3c4d5e6f', 'ms_tenant' => 'contoso.test', 'ms_account' => 'jan@contoso.test',
            'ms_connected_at' => '2026-12-05 09:00:00', 'fetch_from' => '2026-11-28', 'created_by' => $user->id, 'updated_at' => '2026-12-05 09:00:00']);
        $password = DB::table('mail_accounts')->insertGetId(['name' => 'Faktury heslo', 'auth' => 'password', 'host' => 'imap.example.test', 'port' => 993, 'encryption' => 'ssl', 'username' => 'faktury@example.test',
            'secret' => 'stored-password-value', 'enabled' => true, 'fetch_from' => '2026-11-28', 'created_by' => $user->id, 'updated_at' => '2026-12-05 09:00:00']);

        (require base_path(self::MIGRATION))->down();

        foreach (self::COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('mail_accounts', $column), $column);
        }
        $this->assertSame(array_slice($after, 0, -4), self::columns());
        $this->assertSame(['Faktury M365', 'microsoft', null, 0], array_values((array) DB::table('mail_accounts')->where('id', $id)->first(['name', 'auth', 'secret', 'enabled'])), 'Older code never sends the token as a password.');
        $this->assertNotSame('2026-12-05 09:00:00', DB::table('mail_accounts')->where('id', $id)->value('updated_at'));
        $this->assertSame(['Faktury heslo', 'password', 'stored-password-value', 1, '2026-12-05 09:00:00'], array_values((array) DB::table('mail_accounts')->where('id', $password)->first(['name', 'auth', 'secret', 'enabled', 'updated_at'])));

        (require base_path(self::MIGRATION))->up();

        $this->assertSame($after, self::columns());
        $this->assertSame([null, null, null, null], array_values((array) DB::table('mail_accounts')->where('id', $id)->first(self::COLUMNS)));
    }
}
