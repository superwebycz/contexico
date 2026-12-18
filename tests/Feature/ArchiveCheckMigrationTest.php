<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 29, part B (T5): the one migration of the archive check adds the two tables, verified_at with its index
 * to attachments and incoming items and the index of inbox_items.storage_key; down() removes all of it and changes
 * nothing else. DDL commits, so the test runs on committed data.
 */
class ArchiveCheckMigrationTest extends TestCase
{
    use CommitsFulltextData;

    private const MIGRATION = 'database/migrations/2026_11_25_100000_create_archive_check_tables.php';

    protected function tearDown(): void
    {
        if (! Schema::hasTable('archive_check_runs')) {
            (require base_path(self::MIGRATION))->up();
        }

        parent::tearDown();
    }

    /**
     * @return list<string>
     */
    private static function indexes(string $table): array
    {
        return array_values(collect(Schema::getIndexes($table))->pluck('columns')->map(fn (array $columns) => implode(',', $columns))->all());
    }

    public function test_down_removes_the_tables_columns_and_indexes_and_up_brings_them_back(): void
    {
        $before = [Schema::getColumnListing('document_files'), Schema::getColumnListing('inbox_items'), self::indexes('document_files'), self::indexes('inbox_items')];
        $this->assertContains('storage_key', self::indexes('inbox_items'));

        (require base_path(self::MIGRATION))->down();

        $this->assertFalse(Schema::hasTable('archive_check_runs'));
        $this->assertFalse(Schema::hasTable('archive_check_findings'));
        $this->assertFalse(Schema::hasColumn('document_files', 'verified_at'));
        $this->assertFalse(Schema::hasColumn('inbox_items', 'verified_at'));
        $this->assertNotContains('storage_key', self::indexes('inbox_items'));
        $this->assertNotContains('verified_at,id', self::indexes('document_files'));

        (require base_path(self::MIGRATION))->up();

        $this->assertSame($before, [Schema::getColumnListing('document_files'), Schema::getColumnListing('inbox_items'), self::indexes('document_files'), self::indexes('inbox_items')]);
        $this->assertTrue(Schema::hasTable('archive_check_findings'));
    }
}
