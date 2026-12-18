<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentBatchItem;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Milestone 31, part B (T1): the one migration of the bulk changes. Two tables with exactly the specified columns; a
 * change keeps its author and who stopped it (restrict), an undo points at the change it undoes (restrict) and holds
 * active_undo_of unique while it is queued, running or done (several NULLs are allowed, so a stopped or failed undo can
 * run again); an item goes with its change and restricts the deletion of its document, one item per document of a
 * change. The models cast the values and relate the author, who stopped it, the undone change and the items.
 */
class DocumentBatchSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_11_28_100000_create_document_batches_tables.php';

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
     * A change row with only the columns that have no default.
     *
     * @param  array<string, mixed>  $overrides
     */
    private static function insertBatch(int $userId, array $overrides = []): int
    {
        return DB::table('document_batches')->insertGetId(['user_id' => $userId, 'action' => 'department', 'value' => '{"department_id":1}', 'selection' => 'ids', 'status' => 'done', 'total' => 1, ...$overrides]);
    }

    public function test_document_batches_has_exactly_the_specified_columns_types_and_nullability(): void
    {
        $this->assertSame([
            'id' => 'bigint(20) unsigned', 'user_id' => 'bigint(20) unsigned', 'action' => 'varchar(24)', 'value' => 'json', 'selection' => 'varchar(8)',
            'criteria' => 'json null', 'undo_of' => 'bigint(20) unsigned null', 'active_undo_of' => 'bigint(20) unsigned null', 'status' => 'varchar(12)',
            'total' => 'int(10) unsigned', 'counts' => 'json null', 'error' => 'varchar(32) null', 'ip_address' => 'varchar(45) null',
            'stopped_by' => 'bigint(20) unsigned null', 'started_at' => 'datetime null', 'finished_at' => 'datetime null', 'created_at' => 'datetime null', 'updated_at' => 'datetime null',
        ], self::columns('document_batches'));
    }

    public function test_document_batch_items_has_exactly_the_specified_columns_types_and_nullability(): void
    {
        $this->assertSame([
            'id' => 'bigint(20) unsigned', 'document_batch_id' => 'bigint(20) unsigned', 'document_id' => 'bigint(20) unsigned', 'position' => 'int(10) unsigned',
            'outcome' => 'varchar(12)', 'reason' => 'varchar(32) null', 'previous_value' => 'json null', 'written_value' => 'json null',
            'audit_event_id' => 'bigint(20) unsigned null', 'created_at' => 'datetime null', 'updated_at' => 'datetime null',
        ], self::columns('document_batch_items'));
    }

    public function test_indexes_unique_keys_and_foreign_keys_of_both_tables(): void
    {
        $this->assertSame(['active_undo_of' => true, 'status' => false, 'stopped_by' => false, 'undo_of' => false, 'user_id,id' => false], self::indexes('document_batches'), 'The changes of a user are read along (user_id, id); no key has a second index.');
        $this->assertSame(['document_batch_id,document_id' => true, 'document_batch_id,outcome,position' => false, 'document_id' => false], self::indexes('document_batch_items'), 'One item per document of a change; the pending items are read in their order.');
        $this->assertSame(['stopped_by' => 'users/restrict', 'undo_of' => 'document_batches/restrict', 'user_id' => 'users/restrict'], self::foreignKeys('document_batches'));
        $this->assertSame(['document_batch_id' => 'document_batches/cascade', 'document_id' => 'documents/restrict'], self::foreignKeys('document_batch_items'));
        $this->assertFalse(collect(Schema::getForeignKeys('document_batch_items'))->contains(fn (array $key) => $key['columns'] === ['audit_event_id']), 'The audit event is only a reference.');
    }

    public function test_a_change_is_undone_once_while_stopped_or_failed_undos_may_run_again(): void
    {
        $user = User::factory()->create();
        $change = self::insertBatch($user->id);
        self::insertBatch($user->id, ['undo_of' => $change, 'active_undo_of' => null, 'status' => 'stopped', 'value' => '{}']);
        self::insertBatch($user->id, ['undo_of' => $change, 'active_undo_of' => null, 'status' => 'failed', 'value' => '{}']);
        self::insertBatch($user->id, ['undo_of' => $change, 'active_undo_of' => $change, 'status' => 'running', 'value' => '{}']);

        $this->assertSame(3, DB::table('document_batches')->where('undo_of', $change)->count(), 'Two inactive undos (NULL) and one active.');
        $this->assertThrows(fn () => self::insertBatch($user->id, ['undo_of' => $change, 'active_undo_of' => $change, 'status' => 'queued', 'value' => '{}']), QueryException::class);
        $this->assertThrows(fn () => DB::table('document_batches')->where('id', $change)->delete(), QueryException::class);
        $this->assertThrows(fn () => DB::table('users')->where('id', $user->id)->delete(), QueryException::class);
    }

    public function test_an_item_goes_with_its_change_restricts_its_document_and_is_one_per_document(): void
    {
        $user = User::factory()->create();
        $document = Document::factory()->ownedBy($user)->create();
        $change = self::insertBatch($user->id);
        DB::table('document_batch_items')->insert(['document_batch_id' => $change, 'document_id' => $document->id, 'position' => 1, 'outcome' => 'pending']);

        $this->assertThrows(fn () => DB::table('document_batch_items')->insert(['document_batch_id' => $change, 'document_id' => $document->id, 'position' => 2, 'outcome' => 'pending']), QueryException::class);
        $this->assertThrows(fn () => DB::table('documents')->where('id', $document->id)->delete(), QueryException::class);
        $this->assertThrows(fn () => DB::table('users')->where('id', $user->id)->delete(), QueryException::class);
        DB::table('document_batches')->where('id', $change)->delete();
        $this->assertSame(0, DB::table('document_batch_items')->count());
    }

    public function test_the_models_cast_their_values_and_relate_the_author_the_undone_change_and_the_items(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $document = Document::factory()->ownedBy($user)->create();
        $other = Document::factory()->ownedBy($user)->create();
        $change = DocumentBatch::query()->forceCreate([
            'user_id' => $user->id, 'action' => DocumentBatch::FIELD, 'value' => ['document_type_id' => 3, 'key' => 'amount', 'value' => ['value' => 1250, 'currency' => 'CZK']],
            'selection' => DocumentBatch::SELECTION_FILTER, 'criteria' => ['document_type_id' => '3'], 'status' => DocumentBatch::DONE, 'total' => 2,
            'counts' => ['changed' => 1, 'unchanged' => 0, 'skipped' => ['state' => 1]], 'ip_address' => '10.0.0.1', 'stopped_by' => $admin->id,
            'started_at' => Carbon::parse('2026-11-28 10:00:00'), 'finished_at' => Carbon::parse('2026-11-28 10:00:05'),
        ]);
        $undo = DocumentBatch::query()->forceCreate(['user_id' => $admin->id, 'action' => DocumentBatch::FIELD, 'value' => [], 'selection' => DocumentBatch::SELECTION_IDS, 'undo_of' => $change->id, 'active_undo_of' => $change->id, 'status' => DocumentBatch::QUEUED, 'total' => 1]);
        DocumentBatchItem::query()->forceCreate(['document_batch_id' => $change->id, 'document_id' => $other->id, 'position' => 2, 'outcome' => DocumentBatchItem::SKIPPED, 'reason' => 'state']);
        $item = DocumentBatchItem::query()->forceCreate(['document_batch_id' => $change->id, 'document_id' => $document->id, 'position' => 1, 'outcome' => DocumentBatchItem::CHANGED, 'previous_value' => null, 'written_value' => ['value' => 1250, 'currency' => 'CZK'], 'audit_event_id' => 7]);
        DocumentBatchItem::query()->forceCreate(['document_batch_id' => $undo->id, 'document_id' => $document->id, 'position' => 1, 'outcome' => DocumentBatchItem::PENDING, 'previous_value' => 12, 'written_value' => 'text']);

        $fresh = DocumentBatch::query()->findOrFail($change->id);
        $this->assertSame(['document_type_id' => 3, 'key' => 'amount', 'value' => ['value' => 1250, 'currency' => 'CZK']], $fresh->value);
        $this->assertSame(['document_type_id' => '3'], $fresh->criteria);
        $this->assertSame(['changed' => 1, 'unchanged' => 0, 'skipped' => ['state' => 1]], $fresh->counts);
        $this->assertSame([2, $user->id, $admin->id, null, null], [$fresh->total, $fresh->user_id, $fresh->stopped_by, $fresh->undo_of, $fresh->active_undo_of]);
        $this->assertSame('2026-11-28 10:00:05', $fresh->finished_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-28 10:00:00', $fresh->started_at?->format('Y-m-d H:i:s'));
        $this->assertTrue($fresh->user->is($user));
        $this->assertTrue($fresh->stopper?->is($admin));
        $this->assertNull($fresh->original);
        $this->assertSame([$document->id, $other->id], $fresh->items->pluck('document_id')->all(), 'The items in the order of their processing.');
        $this->assertFalse($fresh->isActive());
        $this->assertFalse($fresh->isUndo());

        $freshUndo = DocumentBatch::query()->findOrFail($undo->id);
        $this->assertTrue($freshUndo->isActive());
        $this->assertTrue($freshUndo->isUndo());
        $this->assertSame([$change->id, $change->id], [$freshUndo->undo_of, $freshUndo->active_undo_of]);
        $this->assertTrue($freshUndo->original?->is($change));
        $this->assertNull($freshUndo->stopper);

        $freshItem = DocumentBatchItem::query()->findOrFail($item->id);
        $this->assertSame([$change->id, $document->id, 1, 7, null, ['value' => 1250, 'currency' => 'CZK']], [$freshItem->document_batch_id, $freshItem->document_id, $freshItem->position, $freshItem->audit_event_id, $freshItem->previous_value, $freshItem->written_value]);
        $this->assertNull(DB::table('document_batch_items')->where('id', $item->id)->value('previous_value'), 'A missing value is NULL.');
        $this->assertTrue($freshItem->batch->is($change));
        $scalar = DocumentBatchItem::query()->where('document_batch_id', $undo->id)->firstOrFail();
        $this->assertSame([12, 'text'], [$scalar->previous_value, $scalar->written_value], 'An id of a department and a value of a field are kept as they are.');
        $this->assertSame([DocumentBatch::DEPARTMENT, DocumentBatch::FIELD, DocumentBatch::COUNTERPARTY_SET, DocumentBatch::COUNTERPARTY_RESTORE], DocumentBatch::ACTIONS);
        $this->assertFalse(method_exists(DocumentBatch::class, 'documents'), 'The documents of a change are read only through DocumentBatches (P-23).');
        $this->assertFalse(method_exists(DocumentBatchItem::class, 'document'));
    }

    public function test_the_migration_sorts_after_milestone_30_and_converts_nothing(): void
    {
        $migrations = array_map('basename', glob(database_path('migrations/*.php')) ?: []);
        sort($migrations);

        $this->assertContains(self::MIGRATION, $migrations);
        $this->assertGreaterThan('2026_11_26_100000', substr(self::MIGRATION, 0, 17));
        $this->assertSame([self::MIGRATION], array_values(array_filter($migrations, fn (string $name) => str_contains($name, 'batch'))), 'Milestone 31 has one migration.');
        $this->assertDoesNotMatchRegularExpression('/->update\(|->insert\(|DB::|Artisan::call/', (string) file_get_contents(database_path('migrations/'.self::MIGRATION)));
        $this->assertSame([0, 0], [DB::table('document_batches')->count(), DB::table('document_batch_items')->count()]);
    }
}
