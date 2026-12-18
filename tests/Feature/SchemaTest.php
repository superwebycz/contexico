<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_table_has_expected_columns(): void
    {
        foreach (['id', 'name', 'email', 'password', 'role_id', 'remember_token', 'locale', 'created_at', 'updated_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('users', $column), "users.$column missing");
        }
    }

    public function test_departments_table_has_exactly_expected_columns(): void
    {
        $columns = Schema::getColumnListing('departments');
        sort($columns);

        $this->assertSame(['active', 'created_at', 'id', 'name', 'updated_at'], $columns);
    }

    public function test_departments_has_no_foreign_keys_and_users_has_no_department_column(): void
    {
        $this->assertSame([], Schema::getForeignKeys('departments'));
        $this->assertFalse(Schema::hasColumn('users', 'department_id'));
        $this->assertSame([['role_id']], array_column(Schema::getForeignKeys('users'), 'columns'), 'Only the role (milestone 14).');
    }

    public function test_users_email_has_unique_index(): void
    {
        $unique = collect(Schema::getIndexes('users'))->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['email']);

        $this->assertTrue($unique);
    }

    public function test_every_user_has_a_role_from_the_roles_table(): void
    {
        $column = collect(Schema::getColumns('users'))->firstWhere('name', 'role_id');

        $this->assertIsArray($column);
        $this->assertNotTrue($column['nullable']);
        $this->assertFalse(Schema::hasColumn('users', 'role'), 'The text role of milestones 1–13 is gone.');
        $this->assertTrue(collect(Schema::getForeignKeys('users'))->contains(fn (array $key) => $key['columns'] === ['role_id'] && $key['foreign_table'] === 'roles' && strtolower((string) $key['on_delete']) === 'restrict'));
    }

    public function test_database_rejects_a_user_with_an_unknown_role(): void
    {
        $this->expectException(QueryException::class);
        DB::table('users')->insert(['name' => 'X', 'email' => 'x@example.test', 'password' => 'x', 'role_id' => 999999]);
    }

    public function test_roles_and_their_document_types_have_the_milestone_14_schema(): void
    {
        $this->assertSame(['id', 'name', 'name_key', 'description', 'is_system', 'is_admin', 'is_default', 'all_types', 'sees_all_documents', 'can_process_inbox', 'created_at', 'updated_at'], array_column(Schema::getColumns('roles'), 'name'));
        $this->assertTrue(collect(Schema::getIndexes('roles'))->contains(fn (array $index) => $index['columns'] === ['name_key'] && $index['unique']));
        $this->assertSame(['varchar(60)', 'varchar(300)'], array_values(collect(Schema::getColumns('roles'))->whereIn('name', ['name', 'name_key'])->pluck('type')->all()));
        $this->assertTrue(collect(Schema::getIndexes('role_document_types'))->contains(fn (array $index) => $index['columns'] === ['role_id', 'document_type_id'] && $index['primary']));
        $keys = collect(Schema::getForeignKeys('role_document_types'));
        foreach (['role_id' => 'roles', 'document_type_id' => 'document_types'] as $column => $table) {
            $this->assertTrue($keys->contains(fn (array $key) => $key['columns'] === [$column] && $key['foreign_table'] === $table && strtolower((string) $key['on_delete']) === 'cascade'), $column);
        }
    }

    public function test_document_groups_hold_types_and_leave_them_when_deleted(): void
    {
        $this->assertSame(['id', 'name', 'name_key', 'sort_order', 'created_at', 'updated_at'], array_column(Schema::getColumns('document_groups'), 'name'));
        $this->assertTrue(collect(Schema::getIndexes('document_groups'))->contains(fn (array $index) => $index['columns'] === ['name_key'] && $index['unique']));
        $this->assertSame(['varchar(40)', 'varchar(200)'], array_values(collect(Schema::getColumns('document_groups'))->whereIn('name', ['name', 'name_key'])->pluck('type')->all()));
        $this->assertTrue(collect(Schema::getForeignKeys('document_types'))->contains(fn (array $key) => $key['columns'] === ['group_id'] && $key['foreign_table'] === 'document_groups' && strtolower((string) $key['on_delete']) === 'set null'));
        $this->assertTrue(collect(Schema::getColumns('document_types'))->firstWhere('name', 'group_id')['nullable'] ?? false);
    }

    public function test_a_clean_installation_has_exactly_the_two_system_roles(): void
    {
        $this->assertSame([
            ['Správce', 'spravce', 1, 1, 1, 1],
            ['Uživatel', 'uzivatel', 1, 0, 1, 1],
        ], DB::table('roles')->orderBy('id')->get()->map(fn ($role) => [$role->name, $role->name_key, (int) $role->is_system, (int) $role->is_admin, (int) $role->all_types, (int) $role->can_process_inbox])->all());
    }

    public function test_personal_filters_have_the_milestone_26_schema_and_go_with_their_owner(): void
    {
        $columns = collect(Schema::getColumns('document_filters'))->keyBy('name');
        $this->assertSame(['id', 'user_id', 'name', 'name_key', 'criteria', 'sort', 'sort_order', 'created_at', 'updated_at'], $columns->keys()->all());
        $this->assertSame([
            'name' => ['varchar(60)', false], 'name_key' => ['varchar(300)', false], 'sort' => ['varchar(20)', true], 'sort_order' => ['int(10) unsigned', false],
        ], $columns->only(['name', 'name_key', 'sort', 'sort_order'])->map(fn (array $column) => [$column['type'], $column['nullable']])->all());
        $this->assertSame('utf8mb4_bin', $columns['name_key']['collation'], 'The key is compared byte for byte: a name in another script falls back to its lower case.');
        $this->assertContains($columns['criteria']['type_name'], ['json', 'longtext'], 'MariaDB keeps a json column as longtext with a check of its validity.');
        $this->assertFalse($columns['criteria']['nullable']);
        $indexes = collect(Schema::getIndexes('document_filters'));
        $this->assertTrue($indexes->contains(fn (array $index) => $index['unique'] && $index['columns'] === ['user_id', 'name_key']), 'A name is unique per owner.');
        $this->assertTrue($indexes->contains(fn (array $index) => ! $index['unique'] && $index['columns'] === ['user_id', 'sort_order']), 'The menu reads the filters of a user in their order along an index.');
        $this->assertSame([[['user_id'], 'users', 'cascade']], collect(Schema::getForeignKeys('document_filters'))
            ->map(fn (array $key) => [$key['columns'], $key['foreign_table'], strtolower((string) $key['on_delete'])])->all(), 'The filters go with their owner, the first cascade on users (T7).');
        $tables = collect(Schema::getTables())->pluck('name');
        foreach (['saved_filters', 'saved_searches', 'document_filter_roles', 'document_filter_shares', 'role_document_filters'] as $absent) {
            $this->assertFalse($tables->contains($absent), "$absent: personal filters are not shared (decision 2).");
        }
    }

    public function test_sanctum_tokens_table_exists(): void
    {
        $this->assertTrue(Schema::hasTable('personal_access_tokens'));
        $this->assertTrue(Schema::hasColumns('personal_access_tokens', ['tokenable_type', 'tokenable_id', 'name', 'token', 'abilities', 'expires_at']));
    }

    public function test_only_expected_business_tables_exist(): void
    {
        $tables = collect(Schema::getTables())->pluck('name');

        foreach (['workflows', 'files', 'document_relations', 'link_types', 'retention_policies', 'permissions', 'role_permissions', 'role_user', 'user_roles', 'saved_filters'] as $forbidden) {
            $this->assertFalse($tables->contains($forbidden), "$forbidden is out of scope");
        }
    }

    public function test_links_between_documents_have_the_milestone_18_schema_and_go_with_their_documents_and_types(): void
    {
        $this->assertSame(['id', 'document_a_id', 'document_b_id', 'direction', 'origin', 'number', 'source', 'source_key', 'created_by', 'client_id', 'source_document_id', 'review_document_id', 'kept_candidates', 'needs_review_at', 'confirmed_by', 'confirmed_at', 'removed_by', 'removed_at', 'created_at', 'updated_at',
            'basis', 'basis_number', 'basis_source', 'basis_source_key', 'basis_document_id', 'basis_quote',
            'counterparty_check', 'counterparty_compared', 'counterparty_review_at', 'counterparty_kept_by', 'counterparty_kept_at', 'counterparty_kept', 'currency_check'], array_column(Schema::getColumns('document_links'), 'name'));
        $this->assertTrue(collect(Schema::getIndexes('document_links'))->contains(fn (array $index) => $index['columns'] === ['document_a_id', 'document_b_id'] && $index['unique']), 'One row per pair.');
        $this->assertTrue(collect(Schema::getForeignKeys('document_links'))->contains(fn (array $key) => $key['columns'] === ['counterparty_kept_by'] && $key['foreign_table'] === 'users' && strtolower((string) $key['on_delete']) === 'set null'),
            'Who kept a link despite another counterparty goes with the account, the link stays (milestone 19).');
        $this->assertTrue(collect(Schema::getIndexes('document_references'))->contains(fn (array $index) => $index['columns'] === ['kind', 'type_id', 'canonical']), 'Numbers are matched through a B-tree index, never LIKE.');
        foreach ([
            'document_links' => ['document_a_id' => 'documents', 'document_b_id' => 'documents'],
            'document_references' => ['document_id' => 'documents', 'type_id' => 'document_types', 'document_file_id' => 'document_files', 'client_id' => 'api_clients'],
            'document_type_linking' => ['document_type_id' => 'document_types'],
            'document_type_link_targets' => ['document_type_id' => 'document_types', 'target_type_id' => 'document_types'],
        ] as $table => $columns) {
            $keys = collect(Schema::getForeignKeys($table));
            foreach ($columns as $column => $foreign) {
                $this->assertTrue($keys->contains(fn (array $key) => $key['columns'] === [$column] && $key['foreign_table'] === $foreign && strtolower((string) $key['on_delete']) === 'cascade'), "$table.$column cascades with $foreign (scenario cleanup).");
            }
        }
    }

    public function test_identifiers_of_documents_have_the_milestone_19_schema_and_go_with_their_documents_and_attachments(): void
    {
        $this->assertSame(['id', 'document_id', 'kind', 'value', 'source', 'source_key', 'document_file_id', 'remembered_name_id', 'created_at'], array_column(Schema::getColumns('document_identifiers'), 'name'));
        $this->assertTrue(collect(Schema::getColumns('document_identifiers'))->firstWhere('name', 'document_file_id')['nullable'] ?? false, 'Identifiers from a field or the name have no attachment.');
        $this->assertTrue(collect(Schema::getIndexes('document_identifiers'))->contains(fn (array $index) => $index['columns'] === ['kind', 'value']), 'Identifiers are compared through a B-tree index.');
        $keys = collect(Schema::getForeignKeys('document_identifiers'));
        foreach (['document_id' => 'documents', 'document_file_id' => 'document_files', 'remembered_name_id' => 'remembered_names'] as $column => $foreign) {
            $this->assertTrue($keys->contains(fn (array $key) => $key['columns'] === [$column] && $key['foreign_table'] === $foreign && strtolower((string) $key['on_delete']) === 'cascade'), "document_identifiers.$column cascades with $foreign (scenario cleanup).");
        }
    }

    public function test_remembered_names_have_the_milestone_19_schema_and_stay_when_their_documents_go(): void
    {
        $this->assertSame(['id', 'name', 'folded', 'ico', 'dic', 'counterparty_id', 'document_id', 'source_document_id', 'proposed_by', 'approved_by', 'approved_at', 'created_at', 'updated_at'], array_column(Schema::getColumns('remembered_names'), 'name'));
        $this->assertTrue(collect(Schema::getIndexes('remembered_names'))->contains(fn (array $index) => $index['unique'] && $index['columns'] === ['folded']), 'A name is remembered once (folded).');
        $this->assertTrue(collect(Schema::getIndexes('remembered_names'))->contains(fn (array $index) => $index['columns'] === ['counterparty_id']), 'The other names of a counterparty are found through an index (milestone 22).');
        $keys = collect(Schema::getForeignKeys('remembered_names'));
        foreach (['document_id' => 'documents', 'source_document_id' => 'documents', 'proposed_by' => 'users', 'approved_by' => 'users', 'counterparty_id' => 'counterparties'] as $column => $foreign) {
            $this->assertTrue($keys->contains(fn (array $key) => $key['columns'] === [$column] && $key['foreign_table'] === $foreign && strtolower((string) $key['on_delete']) === 'set null'), "remembered_names.$column: the name is a rule of its own and stays (the scenario cleanup removes names by the run code).");
        }
    }

    public function test_counterparties_have_the_milestone_22_schema_and_their_rows_go_with_their_documents(): void
    {
        $this->assertSame(['id', 'name', 'name_source', 'named_by', 'merged_into_id', 'merged_by', 'merged_at', 'created_at', 'updated_at'], array_column(Schema::getColumns('counterparties'), 'name'));
        $this->assertSame(['id', 'counterparty_id', 'kind', 'value', 'added_by', 'created_at'], array_column(Schema::getColumns('counterparty_identifiers'), 'name'));
        $this->assertSame(['id', 'document_id', 'counterparty_id', 'source', 'set_by', 'created_at'], array_column(Schema::getColumns('document_counterparties'), 'name'));
        $this->assertSame(['varchar(150)', 'varchar(10)', 'varchar(40)', 'varchar(6)'], [
            collect(Schema::getColumns('counterparties'))->firstWhere('name', 'name')['type'] ?? null,
            collect(Schema::getColumns('counterparty_identifiers'))->firstWhere('name', 'kind')['type'] ?? null,
            collect(Schema::getColumns('counterparty_identifiers'))->firstWhere('name', 'value')['type'] ?? null,
            collect(Schema::getColumns('document_counterparties'))->firstWhere('name', 'source')['type'] ?? null,
        ]);
        $this->assertTrue(collect(Schema::getColumns('counterparties'))->firstWhere('name', 'name')['nullable'] ?? false, 'A counterparty has no name until someone names it.');
        $source = collect(Schema::getColumns('counterparties'))->firstWhere('name', 'name_source');
        $this->assertSame(['varchar(10)', true], [$source['type'] ?? null, $source['nullable'] ?? null], 'Where the name comes from (document, person, system; part A3b), null without a name.');
        $this->assertContains($source['default'] ?? null, [null, 'NULL'], 'No source unless a name is given (MariaDB reports the default NULL as text).');
        $this->assertTrue(collect(Schema::getIndexes('counterparties'))->contains(fn (array $index) => $index['columns'] === ['name'] && $index['type'] === 'fulltext'), 'Names are searched with MATCH … AGAINST, never LIKE (P-18).');
        $this->assertTrue(collect(Schema::getIndexes('counterparties'))->contains(fn (array $index) => $index['columns'] === ['merged_into_id']));
        $this->assertTrue(collect(Schema::getIndexes('counterparty_identifiers'))->contains(fn (array $index) => $index['unique'] && $index['columns'] === ['kind', 'value']), 'One identifier belongs to one counterparty.');
        $this->assertTrue(collect(Schema::getIndexes('counterparty_identifiers'))->contains(fn (array $index) => $index['columns'] === ['counterparty_id']));
        $this->assertTrue(collect(Schema::getIndexes('document_counterparties'))->contains(fn (array $index) => $index['unique'] && $index['columns'] === ['document_id', 'counterparty_id']), 'One row per document and counterparty.');
        $this->assertTrue(collect(Schema::getIndexes('document_counterparties'))->contains(fn (array $index) => $index['columns'] === ['counterparty_id', 'document_id']), 'The documents of a counterparty are counted through an index.');
        foreach ([
            'counterparties' => ['named_by' => ['users', 'set null'], 'merged_into_id' => ['counterparties', 'set null'], 'merged_by' => ['users', 'set null']],
            'counterparty_identifiers' => ['counterparty_id' => ['counterparties', 'cascade'], 'added_by' => ['users', 'set null']],
            'document_counterparties' => ['document_id' => ['documents', 'cascade'], 'counterparty_id' => ['counterparties', 'cascade'], 'set_by' => ['users', 'set null']],
        ] as $table => $columns) {
            $keys = collect(Schema::getForeignKeys($table));
            foreach ($columns as $column => [$foreign, $onDelete]) {
                $this->assertTrue($keys->contains(fn (array $key) => $key['columns'] === [$column] && $key['foreign_table'] === $foreign && strtolower((string) $key['on_delete']) === $onDelete), "$table.$column: on delete of $foreign $onDelete (scenario cleanup, an account deleted).");
            }
        }
        $this->assertSame(['datetime', true], [collect(Schema::getColumns('documents'))->firstWhere('name', 'counterparties_refreshed_at')['type'] ?? null, collect(Schema::getColumns('documents'))->firstWhere('name', 'counterparties_refreshed_at')['nullable'] ?? null]);
        $switch = collect(Schema::getColumns('document_types'))->firstWhere('name', 'counterparties');
        $this->assertSame(['tinyint(1)', false, '0'], [$switch['type'] ?? null, $switch['nullable'] ?? null, $switch['default'] ?? null], 'The switch Protistrany of a type is off unless switched on.');
    }

    public function test_hints_of_documents_and_their_rejections_have_the_milestone_19_schema_and_go_with_their_documents(): void
    {
        $this->assertSame(['id', 'document_id', 'type_id', 'quote', 'dates', 'document_file_id', 'client_id', 'created_at'], array_column(Schema::getColumns('document_relation_hints'), 'name'));
        $this->assertSame(['id', 'document_id', 'candidate_id', 'rejected_by', 'created_at'], array_column(Schema::getColumns('document_hint_rejections'), 'name'));
        $this->assertTrue(Schema::hasColumn('inbox_item_external_suggestions', 'relations'), 'The checked mentions of a module wait with its suggestion.');
        $this->assertTrue(collect(Schema::getIndexes('document_hint_rejections'))->contains(fn (array $index) => $index['unique'] && $index['columns'] === ['document_id', 'candidate_id']), 'A rejection is one row per pair.');
        foreach ([
            'document_relation_hints' => ['document_id' => 'documents', 'type_id' => 'document_types', 'document_file_id' => 'document_files', 'client_id' => 'api_clients'],
            'document_hint_rejections' => ['document_id' => 'documents', 'candidate_id' => 'documents'],
        ] as $table => $columns) {
            $keys = collect(Schema::getForeignKeys($table));
            foreach ($columns as $column => $foreign) {
                $this->assertTrue($keys->contains(fn (array $key) => $key['columns'] === [$column] && $key['foreign_table'] === $foreign && strtolower((string) $key['on_delete']) === 'cascade'), "$table.$column cascades with $foreign (scenario cleanup).");
            }
        }
        $this->assertTrue(collect(Schema::getForeignKeys('document_hint_rejections'))->contains(fn (array $key) => $key['columns'] === ['rejected_by'] && $key['foreign_table'] === 'users' && strtolower((string) $key['on_delete']) === 'set null'),
            'A rejection stays when the account that made it is deleted.');
    }
}
