<?php

namespace Tests\Feature;

use App\Models\DocumentType;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class DocumentTypeVersioningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function baseFields(): array
    {
        return [
            ['name' => 'Částka', 'key' => 'amount', 'data_type' => 'amount', 'required' => true],
            ['name' => 'Stav', 'key' => 'status', 'data_type' => 'select', 'required' => false, 'options' => ['new', 'paid']],
        ];
    }

    /**
     * @param  array<mixed>|null  $fields
     * @return array<string, mixed>
     */
    private function body(?array $fields): array
    {
        return ['name' => 'Faktura', 'code' => 'invoice'] + ($fields === null ? [] : ['fields' => $fields]);
    }

    private function createType(): int
    {
        return (int) $this->postJson('/api/document-types', $this->body(self::baseFields()))->assertCreated()->json('data.id');
    }

    /**
     * @param  array<mixed>|null  $fields
     * @return TestResponse<Response>
     */
    private function update(int $id, ?array $fields): TestResponse
    {
        return $this->putJson("/api/document-types/$id", $this->body($fields))->assertOk();
    }

    /**
     * @return array<string, array{Closure(array<mixed>): array<mixed>}>
     */
    public static function structuralChanges(): array
    {
        return [
            'field added' => [fn (array $f) => [...$f, ['name' => 'Nové', 'key' => 'extra', 'data_type' => 'text']]],
            'field removed' => [fn (array $f) => [$f[0]]],
            'all fields removed' => [fn (array $f) => []],
            'required changed' => [function (array $f) {
                $f[0]['required'] = false;

                return $f;
            }],
            'data type changed' => [function (array $f) {
                $f[0]['data_type'] = 'number';

                return $f;
            }],
            'option added' => [function (array $f) {
                $f[1]['options'][] = 'cancelled';

                return $f;
            }],
            'option removed' => [function (array $f) {
                $f[1]['options'] = ['new'];

                return $f;
            }],
            'option renamed' => [function (array $f) {
                $f[1]['options'] = ['new', 'done'];

                return $f;
            }],
            'key changed' => [function (array $f) {
                $f[0]['key'] = 'total';

                return $f;
            }],
            'select turned into text' => [function (array $f) {
                $f[1] = ['name' => 'Stav', 'key' => 'status', 'data_type' => 'text'];

                return $f;
            }],
        ];
    }

    /**
     * @param  callable(array<mixed>): array<mixed>  $change
     */
    #[DataProvider('structuralChanges')]
    public function test_structural_change_increments_version_and_keeps_the_previous_one(callable $change): void
    {
        $id = $this->createType();

        $this->update($id, $change(self::baseFields()))->assertJsonPath('data.version', 2);

        $this->assertDatabaseHas('document_types', ['id' => $id, 'version' => 2]);
        $old = $this->getJson("/api/document-types/$id?version=1")->assertOk()->assertJsonPath('data.fields_version', 1);
        $this->assertSame(['amount', 'status'], array_column($old->json('data.fields'), 'key'));
        $this->assertSame('amount', $old->json('data.fields.0.data_type'));
        $this->assertTrue($old->json('data.fields.0.required'));
        $this->assertSame(['new', 'paid'], $old->json('data.fields.1.options'));
    }

    public function test_current_version_returns_new_definition_and_old_rows_stay_in_database(): void
    {
        $id = $this->createType();
        $fields = self::baseFields();
        $fields[0]['data_type'] = 'number';

        $this->update($id, $fields);

        $this->assertSame('number', $this->getJson("/api/document-types/$id")->json('data.fields.0.data_type'));
        $this->assertSame('amount', $this->getJson("/api/document-types/$id?version=1")->json('data.fields.0.data_type'));
        $this->assertSame('number', $this->getJson("/api/document-types/$id?version=2")->json('data.fields.0.data_type'));
        $this->assertDatabaseCount('document_type_fields', 4);
        $this->assertDatabaseHas('document_type_fields', ['document_type_id' => $id, 'version' => 1, 'key' => 'amount', 'data_type' => 'amount']);
        $this->getJson("/api/document-types/$id?version=3")->assertNotFound();
    }

    public function test_versions_keep_increasing_with_every_structural_change(): void
    {
        $id = $this->createType();
        $fields = self::baseFields();

        $fields[0]['required'] = false;
        $this->update($id, $fields)->assertJsonPath('data.version', 2);
        $fields[0]['required'] = true;
        $this->update($id, $fields)->assertJsonPath('data.version', 3);
        $this->update($id, [])->assertJsonPath('data.version', 4);

        $this->assertSame(2, count($this->getJson("/api/document-types/$id?version=1")->json('data.fields')));
        $this->assertSame(2, count($this->getJson("/api/document-types/$id?version=3")->json('data.fields')));
        $this->assertSame([], $this->getJson("/api/document-types/$id?version=4")->json('data.fields'));
    }

    public function test_sending_the_same_definition_again_is_idempotent(): void
    {
        $id = $this->createType();

        $this->update($id, self::baseFields())->assertJsonPath('data.version', 1);
        $this->update($id, self::baseFields())->assertJsonPath('data.version', 1);

        $this->assertDatabaseCount('document_type_fields', 2);
    }

    public function test_reordering_or_renaming_fields_does_not_create_a_new_version(): void
    {
        $id = $this->createType();
        $fields = array_reverse(self::baseFields());
        $fields[1]['name'] = 'Celková částka';
        $fields[0]['options'] = ['paid', 'new'];

        $response = $this->update($id, $fields)->assertJsonPath('data.version', 1);

        $this->assertSame(['status', 'amount'], array_column($response->json('data.fields'), 'key'));
        $this->assertSame([0, 1], array_column($response->json('data.fields'), 'position'));
        $this->assertSame('Celková částka', $response->json('data.fields.1.name'));
        $this->assertSame(['paid', 'new'], $response->json('data.fields.0.options'));
        $this->assertDatabaseCount('document_type_fields', 2);
    }

    public function test_reordering_select_options_is_saved_without_a_new_version(): void
    {
        $id = $this->createType();
        $fields = self::baseFields();
        $fields[1]['options'] = ['paid', 'new'];

        $this->update($id, $fields)->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.fields.1.options', ['paid', 'new']);

        $this->assertSame(['paid', 'new'], $this->getJson("/api/document-types/$id")->json('data.fields.1.options'));
        $this->assertSame(['paid', 'new'], $this->getJson("/api/document-types/$id?version=1")->json('data.fields.1.options'));
        $this->assertDatabaseCount('document_type_fields', 2);
    }

    public function test_reordering_options_again_keeps_the_latest_order(): void
    {
        $id = $this->createType();
        $first = self::baseFields();
        $first[1]['options'] = ['paid', 'new'];
        $this->update($id, $first)->assertOk();
        $this->update($id, self::baseFields())->assertOk()->assertJsonPath('data.version', 1);

        $this->assertSame(['new', 'paid'], $this->getJson("/api/document-types/$id")->json('data.fields.1.options'));
    }

    public function test_changing_the_set_of_options_still_creates_a_new_version_and_keeps_old_order(): void
    {
        $id = $this->createType();
        $fields = self::baseFields();
        $fields[1]['options'] = ['paid', 'new', 'cancelled'];

        $this->update($id, $fields)->assertJsonPath('data.version', 2);

        $this->assertSame(['new', 'paid'], $this->getJson("/api/document-types/$id?version=1")->json('data.fields.1.options'));
        $this->assertSame(['paid', 'new', 'cancelled'], $this->getJson("/api/document-types/$id")->json('data.fields.1.options'));
    }

    public function test_update_without_fields_keeps_fields_and_version(): void
    {
        $id = $this->createType();

        $this->update($id, null)->assertJsonPath('data.version', 1)->assertJsonCount(2, 'data.fields');
        $this->assertDatabaseCount('document_type_fields', 2);
    }

    public function test_renaming_the_type_only_does_not_create_a_new_version(): void
    {
        $id = $this->createType();

        $this->putJson("/api/document-types/$id", ['name' => 'Přejmenováno', 'code' => 'invoice', 'fields' => self::baseFields()])->assertOk()->assertJsonPath('data.version', 1);
    }

    public function test_adding_first_fields_to_a_type_without_fields_creates_version_two(): void
    {
        $id = (int) $this->postJson('/api/document-types', $this->body(null))->assertCreated()->json('data.id');

        $this->update($id, self::baseFields())->assertJsonPath('data.version', 2);

        $this->assertSame([], $this->getJson("/api/document-types/$id?version=1")->json('data.fields'));
    }

    public function test_failed_update_does_not_change_version_or_fields(): void
    {
        $id = $this->createType();
        $fields = self::baseFields();
        $fields[0]['key'] = 'Bad Key';

        $this->putJson("/api/document-types/$id", $this->body($fields))->assertUnprocessable();

        $this->assertSame(1, DocumentType::findOrFail($id)->version);
        $this->assertDatabaseCount('document_type_fields', 2);
    }

    public function test_deactivated_type_keeps_all_versions(): void
    {
        $id = $this->createType();
        $this->update($id, [])->assertJsonPath('data.version', 2);

        $this->postJson("/api/document-types/$id/deactivate")->assertOk();

        $this->assertCount(2, $this->getJson("/api/document-types/$id?version=1")->json('data.fields'));
        $this->assertDatabaseCount('document_type_fields', 2);
    }

    public function test_versions_of_one_type_do_not_affect_another_type(): void
    {
        $a = $this->createType();
        $b = (int) $this->postJson('/api/document-types', ['name' => 'Smlouva', 'code' => 'contract', 'fields' => self::baseFields()])->json('data.id');

        $this->update($a, []);

        $this->assertSame(1, DocumentType::findOrFail($b)->version);
        $this->assertCount(2, $this->getJson("/api/document-types/$b")->json('data.fields'));
    }
}
