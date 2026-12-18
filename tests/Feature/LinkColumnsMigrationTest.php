<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * The two migrations of milestone 19 on document_links (the basis of a link a person added, part A5, and the checks
 * of a link, part A4) come and go without touching the columns of milestone 18 or the links, and repeat safely: a run
 * that stopped before the foreign key completes it. DDL commits, so the test runs without the RefreshDatabase
 * transaction and puts the columns back whatever happens.
 */
class LinkColumnsMigrationTest extends TestCase
{
    use BuildsLinks, CommitsFulltextData;

    private const BASIS = 'database/migrations/2026_11_01_120000_add_basis_to_document_links_table.php';

    private const CHECKS = 'database/migrations/2026_11_01_130000_add_checks_to_document_links_table.php';

    private const COLUMNS = ['basis', 'basis_number', 'basis_source', 'basis_source_key', 'basis_document_id', 'basis_quote',
        'counterparty_check', 'counterparty_compared', 'counterparty_review_at', 'counterparty_kept_by', 'counterparty_kept_at', 'counterparty_kept', 'currency_check'];

    protected function tearDown(): void
    {
        (require base_path(self::BASIS))->up();
        (require base_path(self::CHECKS))->up();

        parent::tearDown();
    }

    private function keptByKey(): bool
    {
        return collect(Schema::getForeignKeys('document_links'))->contains(fn (array $key) => $key['columns'] === ['counterparty_kept_by'] && $key['foreign_table'] === 'users' && strtolower((string) $key['on_delete']) === 'set null');
    }

    public function test_the_basis_and_the_checks_come_and_go_and_the_links_of_milestone_18_stay(): void
    {
        $user = User::factory()->create();
        $type = $this->linkType('Faktura', 'fa');
        $first = $this->linkDocument($user, $type, 'První faktura');
        $second = $this->linkDocument($user, $type, 'Druhá faktura');
        DB::table('document_links')->insert(['document_a_id' => $first->id, 'document_b_id' => $second->id, 'direction' => 'a_to_b', 'origin' => 'rule', 'number' => 'FV-2026-1',
            'source' => 'text', 'kept_candidates' => json_encode([$second->id]), 'confirmed_by' => $user->id, 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $links = fn () => DB::table('document_links')->get(['document_a_id', 'document_b_id', 'direction', 'origin', 'number', 'source', 'kept_candidates', 'confirmed_by', 'confirmed_at'])
            ->map(fn ($row) => (array) $row)->all();
        $before = $links();
        $columns = array_column(Schema::getColumns('document_links'), 'name');

        (require base_path(self::CHECKS))->down();
        (require base_path(self::BASIS))->down();
        $this->assertSame([], array_values(array_intersect(self::COLUMNS, array_column(Schema::getColumns('document_links'), 'name'))));
        $this->assertFalse(collect(Schema::getForeignKeys('document_links'))->contains(fn (array $key) => $key['columns'] === ['counterparty_kept_by']));
        $this->assertSame($before, $links(), 'The links of milestone 18 stay as they were.');

        (require base_path(self::BASIS))->up();
        (require base_path(self::CHECKS))->up();
        (require base_path(self::BASIS))->up();
        (require base_path(self::CHECKS))->up();
        $this->assertSame($columns, array_column(Schema::getColumns('document_links'), 'name'), 'The same columns in the same order, also when run twice.');
        $this->assertTrue($this->keptByKey());
        $this->assertSame($before, $links());
        $this->assertSame([[null, null, null]], DB::table('document_links')->get(['basis', 'counterparty_check', 'counterparty_review_at'])->map(fn ($row) => array_values((array) $row))->all(), 'Nothing is derived for an existing link.');

        Schema::table('document_links', function (Blueprint $table) {
            $table->dropForeign(['counterparty_kept_by']);
        });
        (require base_path(self::CHECKS))->up();
        $this->assertTrue($this->keptByKey(), 'A run that stopped after the columns completes the foreign key when repeated.');
    }
}
