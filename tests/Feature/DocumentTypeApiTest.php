<?php

namespace Tests\Feature;

use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DocumentTypeApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function field(array $overrides = []): array
    {
        return $overrides + ['name' => 'Částka', 'key' => 'amount', 'data_type' => 'amount', 'required' => true];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + ['name' => 'Faktura', 'code' => 'invoice'];
    }

    public function test_store_creates_type_without_fields(): void
    {
        $response = $this->postJson('/api/document-types', $this->payload())->assertCreated();

        $response->assertJsonPath('data.name', 'Faktura')
            ->assertJsonPath('data.code', 'invoice')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.fields', []);
        $response->assertJsonStructure(['data' => ['id', 'name', 'code', 'version', 'active', 'created_at', 'updated_at', 'fields']]);
        $this->assertDatabaseHas('document_types', ['code' => 'invoice', 'version' => 1, 'active' => true]);
    }

    public function test_store_creates_type_with_all_field_data_types_in_given_order(): void
    {
        $fields = [
            $this->field(['name' => 'Text', 'key' => 'f_text', 'data_type' => 'text', 'required' => false]),
            $this->field(['name' => 'Číslo', 'key' => 'f_number', 'data_type' => 'number']),
            $this->field(['name' => 'Datum', 'key' => 'f_date', 'data_type' => 'date']),
            $this->field(['name' => 'Částka', 'key' => 'f_amount', 'data_type' => 'amount']),
            $this->field(['name' => 'Stav', 'key' => 'f_select', 'data_type' => 'select', 'options' => ['new', 'paid']]),
            $this->field(['name' => 'Oddělení', 'key' => 'f_department', 'data_type' => 'department_ref']),
            $this->field(['name' => 'Autor', 'key' => 'f_user', 'data_type' => 'user_ref']),
        ];

        $response = $this->postJson('/api/document-types', $this->payload(['fields' => $fields]))->assertCreated();

        $data = $response->json('data.fields');
        $this->assertSame(['f_text', 'f_number', 'f_date', 'f_amount', 'f_select', 'f_department', 'f_user'], array_column($data, 'key'));
        $this->assertSame([0, 1, 2, 3, 4, 5, 6], array_column($data, 'position'));
        $this->assertSame(['new', 'paid'], $data[4]['options']);
        $this->assertNull($data[0]['options']);
        $this->assertFalse($data[0]['required']);
        $this->assertTrue($data[1]['required']);
        $response->assertJsonStructure(['data' => ['fields' => [['id', 'name', 'key', 'data_type', 'required', 'position', 'options']]]]);
        $this->assertDatabaseCount('document_type_fields', 7);
    }

    public function test_field_required_defaults_to_false(): void
    {
        $field = ['name' => 'X', 'key' => 'x', 'data_type' => 'text'];

        $this->postJson('/api/document-types', $this->payload(['fields' => [$field]]))->assertCreated()->assertJsonPath('data.fields.0.required', false);
    }

    public function test_store_can_create_inactive_type(): void
    {
        $this->postJson('/api/document-types', $this->payload(['active' => false]))->assertCreated()->assertJsonPath('data.active', false);
    }

    public function test_boundary_lengths_are_accepted(): void
    {
        $fields = [$this->field(['name' => str_repeat('n', 255), 'key' => 'k'.str_repeat('a', 63), 'data_type' => 'select', 'options' => [str_repeat('o', 100)]])];

        $this->postJson('/api/document-types', ['name' => str_repeat('a', 255), 'code' => 'c'.str_repeat('b', 63), 'fields' => $fields])->assertCreated();
    }

    public function test_maximum_number_of_fields_and_options_is_accepted(): void
    {
        $fields = [];
        for ($i = 0; $i < 100; $i++) {
            $fields[] = ['name' => "F$i", 'key' => "f$i", 'data_type' => 'text'];
        }
        $fields[0] = ['name' => 'S', 'key' => 's', 'data_type' => 'select', 'options' => array_map(fn (int $i) => "o$i", range(1, 100))];

        $this->postJson('/api/document-types', $this->payload(['fields' => $fields]))->assertCreated();
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidTypeInput(): array
    {
        return [
            'missing name' => [['code' => 'a'], 'name'],
            'empty name' => [['name' => '', 'code' => 'a'], 'name'],
            'array name' => [['name' => ['x'], 'code' => 'a'], 'name'],
            'too long name' => [['name' => str_repeat('a', 256), 'code' => 'a'], 'name'],
            'missing code' => [['name' => 'A'], 'code'],
            'empty code' => [['name' => 'A', 'code' => ''], 'code'],
            'array code' => [['name' => 'A', 'code' => ['a']], 'code'],
            'uppercase code' => [['name' => 'A', 'code' => 'Invoice'], 'code'],
            'code with space' => [['name' => 'A', 'code' => 'my invoice'], 'code'],
            'code with dash' => [['name' => 'A', 'code' => 'my-invoice'], 'code'],
            'code starting with digit' => [['name' => 'A', 'code' => '1invoice'], 'code'],
            'code starting with underscore' => [['name' => 'A', 'code' => '_invoice'], 'code'],
            'code with diacritics' => [['name' => 'A', 'code' => 'faktura_č'], 'code'],
            'sql injection code' => [['name' => 'A', 'code' => "a'; DROP TABLE document_types; --"], 'code'],
            'too long code' => [['name' => 'A', 'code' => str_repeat('a', 65)], 'code'],
            'invalid active' => [['name' => 'A', 'code' => 'a', 'active' => 'maybe'], 'active'],
            'fields not array' => [['name' => 'A', 'code' => 'a', 'fields' => 'x'], 'fields'],
            'too many fields' => [['name' => 'A', 'code' => 'a', 'fields' => array_map(fn (int $i) => ['name' => 'F', 'key' => "f$i", 'data_type' => 'text'], range(1, 101))], 'fields'],
            'field is string' => [['name' => 'A', 'code' => 'a', 'fields' => ['x']], 'fields.0'],
            'field without name' => [['name' => 'A', 'code' => 'a', 'fields' => [['key' => 'k', 'data_type' => 'text']]], 'fields.0.name'],
            'field name too long' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => str_repeat('a', 256), 'key' => 'k', 'data_type' => 'text']]], 'fields.0.name'],
            'field name array' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => ['x'], 'key' => 'k', 'data_type' => 'text']]], 'fields.0.name'],
            'field without key' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'data_type' => 'text']]], 'fields.0.key'],
            'field key uppercase' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'Key', 'data_type' => 'text']]], 'fields.0.key'],
            'field key with space' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'a b', 'data_type' => 'text']]], 'fields.0.key'],
            'field key too long' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => str_repeat('a', 65), 'data_type' => 'text']]], 'fields.0.key'],
            'field key injection' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => '$.a\'--', 'data_type' => 'text']]], 'fields.0.key'],
            'duplicate field keys' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'text'], ['name' => 'M', 'key' => 'k', 'data_type' => 'number']]], 'fields.1.key'],
            'missing data type' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k']]], 'fields.0.data_type'],
            'unknown data type' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'file']]], 'fields.0.data_type'],
            'data type array' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => ['text']]]], 'fields.0.data_type'],
            'data type uppercase' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'TEXT']]], 'fields.0.data_type'],
            'required not boolean' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'text', 'required' => 'yes']]], 'fields.0.required'],
            'select without options' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'select']]], 'fields.0.options'],
            'select with null options' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'select', 'options' => null]]], 'fields.0.options'],
            'select with empty options' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'select', 'options' => []]]], 'fields.0.options'],
            'options not array' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'select', 'options' => 'a,b']]], 'fields.0.options'],
            'options with empty item' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'select', 'options' => ['a', '']]]], 'fields.0.options.1'],
            'options with integer item' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'select', 'options' => [1, 2]]]], 'fields.0.options.0'],
            'options with nested array' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'select', 'options' => [['a']]]]], 'fields.0.options.0'],
            'options with duplicates' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'select', 'options' => ['a', 'a']]]], 'fields.0.options.0'],
            'option too long' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'select', 'options' => [str_repeat('a', 101)]]]], 'fields.0.options.0'],
            'too many options' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'select', 'options' => array_map(fn (int $i) => "o$i", range(1, 101))]]], 'fields.0.options'],
            'options on text field' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'text', 'options' => ['a']]]], 'fields.0.options'],
            'options on department ref' => [['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'department_ref', 'options' => ['a']]]], 'fields.0.options'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('invalidTypeInput')]
    public function test_store_validates_input_and_persists_nothing(array $payload, string $errorKey): void
    {
        $this->postJson('/api/document-types', $payload)->assertUnprocessable()->assertJsonValidationErrors($errorKey);

        $this->assertDatabaseCount('document_types', 0);
        $this->assertDatabaseCount('document_type_fields', 0);
    }

    public function test_store_rejects_duplicate_code_also_of_inactive_type(): void
    {
        DocumentType::factory()->inactive()->create(['code' => 'invoice']);

        $this->postJson('/api/document-types', $this->payload())->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertDatabaseCount('document_types', 1);
    }

    public function test_same_field_key_may_be_used_in_different_types(): void
    {
        $this->postJson('/api/document-types', $this->payload(['fields' => [$this->field()]]))->assertCreated();
        $this->postJson('/api/document-types', $this->payload(['code' => 'contract', 'fields' => [$this->field()]]))->assertCreated();
    }

    public function test_failed_store_with_invalid_second_field_does_not_leave_a_partial_type(): void
    {
        $fields = [$this->field(), $this->field(['key' => 'bad key'])];

        $this->postJson('/api/document-types', $this->payload(['fields' => $fields]))->assertUnprocessable();

        $this->assertDatabaseCount('document_types', 0);
    }

    public function test_store_keeps_xss_payloads_as_plain_data(): void
    {
        $xss = '<script>alert(1)</script>';

        $this->postJson('/api/document-types', $this->payload(['name' => $xss, 'fields' => [$this->field(['name' => $xss])]]))
            ->assertCreated()
            ->assertJsonPath('data.name', $xss)
            ->assertJsonPath('data.fields.0.name', $xss);
    }

    public function test_store_ignores_mass_assignment_of_id_and_version(): void
    {
        $this->postJson('/api/document-types', $this->payload(['id' => 999, 'version' => 50]))->assertCreated()->assertJsonPath('data.version', 1);

        $this->assertDatabaseMissing('document_types', ['id' => 999]);
    }

    public function test_index_lists_types_sorted_by_name_without_fields(): void
    {
        DocumentType::factory()->create(['name' => 'Smlouva', 'code' => 'contract']);
        DocumentType::factory()->create(['name' => 'Faktura', 'code' => 'invoice']);

        $response = $this->getJson('/api/document-types')->assertOk();

        $this->assertSame(['invoice', 'contract'], array_column($response->json('data'), 'code'));
        $response->assertJsonStructure(['data' => [['id', 'name', 'code', 'version', 'active', 'created_at', 'updated_at']]]);
        $this->assertArrayNotHasKey('fields', $response->json('data.0'));
    }

    public function test_index_is_empty_without_types(): void
    {
        $this->getJson('/api/document-types')->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_index_filters_active_types(): void
    {
        DocumentType::factory()->create(['code' => 'a']);
        DocumentType::factory()->inactive()->create(['code' => 'b']);

        $this->assertSame(['a'], array_column($this->getJson('/api/document-types?active=1')->json('data'), 'code'));
        $this->assertSame(['b'], array_column($this->getJson('/api/document-types?active=0')->json('data'), 'code'));
        $this->assertCount(2, $this->getJson('/api/document-types')->json('data'));
        $this->getJson('/api/document-types?active=abc')->assertUnprocessable();
    }

    public function test_index_active_filter_accepts_true_and_false_words(): void
    {
        DocumentType::factory()->create(['code' => 'a']);
        DocumentType::factory()->inactive()->create(['code' => 'b']);

        $this->assertSame(['a'], array_column($this->getJson('/api/document-types?active=true')->json('data'), 'code'));
        $this->assertSame(['b'], array_column($this->getJson('/api/document-types?active=false')->json('data'), 'code'));
        $this->assertSame(['a'], array_column($this->getJson('/api/document-types?active=TRUE')->json('data'), 'code'));
        $this->assertSame(['b'], array_column($this->getJson('/api/document-types?active=False')->json('data'), 'code'));
    }

    public function test_show_returns_detail_with_fields(): void
    {
        $id = $this->postJson('/api/document-types', $this->payload(['fields' => [$this->field()]]))->json('data.id');

        $this->getJson("/api/document-types/$id")
            ->assertOk()
            ->assertJsonPath('data.code', 'invoice')
            ->assertJsonPath('data.fields.0.key', 'amount')
            ->assertJsonPath('data.fields_version', 1);
    }

    public function test_show_rejects_unknown_version_and_invalid_version_param(): void
    {
        $type = DocumentType::factory()->create();

        $this->getJson("/api/document-types/{$type->id}?version=2")->assertNotFound();
        $this->getJson("/api/document-types/{$type->id}?version=0")->assertUnprocessable();
        $this->getJson("/api/document-types/{$type->id}?version=abc")->assertUnprocessable();
        $this->getJson("/api/document-types/{$type->id}?version=1")->assertOk();
    }

    public function test_show_unknown_or_malformed_id_returns_404(): void
    {
        $this->getJson('/api/document-types/9999')->assertNotFound();
        $this->getJson('/api/document-types/abc')->assertNotFound();
        $this->getJson('/api/document-types/1.5')->assertNotFound();
    }

    public function test_update_changes_name_without_new_version(): void
    {
        $type = DocumentType::factory()->create(['name' => 'Old', 'code' => 'old']);

        $this->putJson("/api/document-types/{$type->id}", ['name' => 'New', 'code' => 'old'])
            ->assertOk()
            ->assertJsonPath('data.name', 'New')
            ->assertJsonPath('data.code', 'old')
            ->assertJsonPath('data.version', 1);
    }

    public function test_update_without_code_keeps_it(): void
    {
        $type = DocumentType::factory()->create(['name' => 'Old', 'code' => 'old']);

        $this->putJson("/api/document-types/{$type->id}", ['name' => 'New'])->assertOk()->assertJsonPath('data.code', 'old');
        $this->assertSame('old', $type->fresh()?->code);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function changedCodes(): array
    {
        return [
            'new free code' => ['new'],
            'code of other type' => ['b'],
            'uppercase variant' => ['A'],
            'empty' => [''],
            'null' => [null],
            'array' => [['a']],
        ];
    }

    #[DataProvider('changedCodes')]
    public function test_update_rejects_any_code_change(mixed $code): void
    {
        $a = DocumentType::factory()->create(['code' => 'a']);
        DocumentType::factory()->create(['code' => 'b']);

        $this->putJson("/api/document-types/{$a->id}", ['name' => 'A', 'code' => $code])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertSame('a', $a->fresh()?->code);
    }

    public function test_code_change_error_is_localised(): void
    {
        $type = DocumentType::factory()->create(['code' => 'a']);

        $this->putJson("/api/document-types/{$type->id}", ['name' => 'A', 'code' => 'b'])
            ->assertJsonValidationErrors(['code' => __('dms.validation.code_immutable')]);
    }

    public function test_update_validates_input_like_store(): void
    {
        $type = DocumentType::factory()->create();

        $this->putJson("/api/document-types/{$type->id}", [])->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->putJson("/api/document-types/{$type->id}", ['name' => 'A', 'code' => 'a', 'fields' => [['name' => 'N', 'key' => 'k', 'data_type' => 'select']]])->assertUnprocessable();
    }

    public function test_update_can_reactivate(): void
    {
        $type = DocumentType::factory()->inactive()->create(['name' => 'N', 'code' => 'n']);

        $this->putJson("/api/document-types/{$type->id}", ['name' => 'N', 'code' => 'n', 'active' => true])->assertOk()->assertJsonPath('data.active', true);
    }

    public function test_update_of_unknown_type_returns_404(): void
    {
        $this->putJson('/api/document-types/9999', $this->payload())->assertNotFound();
    }

    public function test_deactivate_keeps_row_and_fields_and_is_idempotent(): void
    {
        $id = $this->postJson('/api/document-types', $this->payload(['fields' => [$this->field()]]))->json('data.id');

        $this->postJson("/api/document-types/$id/deactivate")->assertOk()->assertJsonPath('data.active', false)->assertJsonPath('data.version', 1);
        $this->postJson("/api/document-types/$id/deactivate")->assertOk()->assertJsonPath('data.active', false);

        $this->assertDatabaseHas('document_types', ['id' => $id, 'active' => false]);
        $this->assertDatabaseCount('document_type_fields', 1);
        $this->getJson("/api/document-types/$id")->assertOk()->assertJsonCount(1, 'data.fields');
    }

    public function test_deactivate_affects_only_the_given_type(): void
    {
        $a = DocumentType::factory()->create();
        $b = DocumentType::factory()->create();

        $this->postJson("/api/document-types/{$a->id}/deactivate")->assertOk();

        $this->assertTrue((bool) $b->fresh()?->active);
    }

    public function test_deactivate_unknown_type_returns_404(): void
    {
        $this->postJson('/api/document-types/9999/deactivate')->assertNotFound();
    }

    public function test_wrong_http_methods_return_405_and_there_is_no_delete(): void
    {
        $type = DocumentType::factory()->create();

        $this->deleteJson("/api/document-types/{$type->id}")->assertStatus(405);
        $this->patchJson("/api/document-types/{$type->id}", $this->payload())->assertStatus(405);
        $this->getJson("/api/document-types/{$type->id}/deactivate")->assertStatus(405);
        $this->putJson('/api/document-types', $this->payload())->assertStatus(405);
        $this->assertDatabaseCount('document_types', 1);
    }

    public function test_responses_do_not_leak_secrets(): void
    {
        $this->postJson('/api/document-types', $this->payload(['fields' => [$this->field()]]));
        $content = (string) $this->getJson('/api/document-types')->getContent().$this->getJson('/api/departments')->getContent();

        $this->assertStringNotContainsString((string) config('app.key'), $content);
        $this->assertStringNotContainsString('password', $content);
    }

    public function test_regular_user_can_read_types_but_not_change_them(): void
    {
        $type = DocumentType::factory()->create(['code' => 'invoice']);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/document-types')->assertOk()->assertJsonPath('data.0.code', 'invoice');
        $this->getJson("/api/document-types/{$type->id}?version=1")->assertOk()->assertJsonPath('data.fields_version', 1);
        $this->postJson('/api/document-types', ['name' => 'X', 'code' => 'x'])->assertForbidden();
        $this->putJson("/api/document-types/{$type->id}", ['name' => 'X'])->assertForbidden();
        $this->postJson("/api/document-types/{$type->id}/deactivate")->assertForbidden();
        $this->assertTrue($type->fresh()?->active);
    }
}
