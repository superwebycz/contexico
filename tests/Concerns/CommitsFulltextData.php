<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;

/**
 * InnoDB applies FULLTEXT index changes only on commit, so search tests cannot run inside the
 * RefreshDatabase transaction. Data is committed and the tables are truncated before and after
 * each test (the currencies list is seeded by a migration and stays; the two system roles, also
 * created by a migration, are put back after every truncation).
 */
trait CommitsFulltextData
{
    use DatabaseTruncation;

    /**
     * @var list<string>
     */
    protected array $exceptTables = ['currencies'];

    protected function setUpCommitsFulltextData(): void
    {
        $this->beforeApplicationDestroyed(function () {
            $this->truncateTablesForAllConnections();
            self::restoreSystemRoles();
        });
    }

    protected function afterTruncatingDatabase(): void
    {
        self::restoreSystemRoles();
    }

    private static function restoreSystemRoles(): void
    {
        $now = now();
        DB::table('roles')->insert([
            ['name' => 'Správce', 'name_key' => 'spravce', 'is_system' => true, 'is_admin' => true, 'is_default' => false, 'all_types' => true, 'can_process_inbox' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Uživatel', 'name_key' => 'uzivatel', 'is_system' => true, 'is_admin' => false, 'is_default' => true, 'all_types' => true, 'can_process_inbox' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }
}
