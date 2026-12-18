<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsSearchData;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

class SummaryMigrationTest extends TestCase
{
    use BuildsSearchData, CommitsFulltextData;

    private const MIGRATION = 'database/migrations/2026_10_22_100000_add_summary_to_documents.php';

    protected function tearDown(): void
    {
        (require base_path(self::MIGRATION))->up();

        parent::tearDown();
    }

    public function test_the_summary_columns_and_index_come_and_go_and_existing_documents_keep_an_empty_summary(): void
    {
        $document = $this->searchable(User::factory()->create(), 'Starší doklad');
        $migration = require base_path(self::MIGRATION);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('documents', 'summary'));
        $this->assertFalse(Schema::hasIndex('documents', 'documents_summary_fulltext'));
        $this->assertFalse(Schema::hasColumn('inbox_item_external_suggestions', 'summary'));
        $this->assertSame('Starší doklad', DB::table('documents')->where('id', $document->id)->value('name'));

        $migration->up();
        $migration->up();
        $column = collect(Schema::getColumns('documents'))->firstWhere('name', 'summary');
        $this->assertTrue((bool) ($column['nullable'] ?? false));
        $this->assertSame('varchar(600)', $column['type'] ?? null);
        $this->assertTrue(collect(Schema::getIndexes('documents'))->contains(fn (array $index) => $index['name'] === 'documents_summary_fulltext' && $index['columns'] === ['summary'] && $index['type'] === 'fulltext'));
        $this->assertTrue(Schema::hasColumn('inbox_item_external_suggestions', 'summary'));
        $this->assertNull(DB::table('documents')->where('id', $document->id)->value('summary'), 'No summary is computed for existing documents.');
    }
}
