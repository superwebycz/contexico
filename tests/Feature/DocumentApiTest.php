<?php

namespace Tests\Feature;

use App\Http\Requests\Api\StoreDocumentRequest;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class DocumentApiTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['name' => 'Jana Nováková']);
        Sanctum::actingAs($this->user);
    }

    public function test_store_creates_draft_on_current_type_version_with_exact_shape(): void
    {
        $type = $this->makeType();
        $department = Department::factory()->create(['name' => 'Finance']);

        $response = $this->postJson('/api/documents', $this->documentPayload($type, $department, ['metadata' => ['invoice_number' => 'FV-2026-1', 'quantity' => 3]]))->assertCreated();

        $response->assertJsonStructure(['data' => ['id', 'name', 'status', 'document_type' => ['id', 'name', 'code', 'active'], 'type_version', 'department' => ['id', 'name', 'active'], 'author' => ['id', 'name'], 'metadata', 'files', 'created_at', 'updated_at']]);
        $response->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.type_version', 1)
            ->assertJsonPath('data.document_type.id', $type->id)
            ->assertJsonPath('data.department.name', 'Finance')
            ->assertJsonPath('data.author', ['id' => $this->user->id, 'name' => 'Jana Nováková'])
            ->assertJsonPath('data.metadata', ['invoice_number' => 'FV-2026-1', 'quantity' => 3])
            ->assertJsonPath('data.files', []);
        $this->assertDatabaseHas('documents', ['name' => 'Faktura FV-1', 'created_by' => $this->user->id, 'status' => 'draft', 'type_version' => 1]);
    }

    public function test_author_is_always_the_authenticated_user(): void
    {
        $other = User::factory()->create();

        $this->postJson('/api/documents', $this->documentPayload($this->makeType(), null, ['created_by' => $other->id]))->assertCreated();

        $this->assertSame($this->user->id, Document::firstOrFail()->created_by);
    }

    public function test_store_uses_the_current_version_of_a_versioned_type(): void
    {
        $type = $this->makeType();
        $type->replaceFields([['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text', 'required' => true, 'options' => null]]);

        $this->postJson('/api/documents', $this->documentPayload($type, null, ['metadata' => ['contract_number' => 'S-1']]))->assertCreated()->assertJsonPath('data.type_version', 2);
    }

    public function test_empty_metadata_is_returned_as_json_object(): void
    {
        $type = $this->makeType([]);

        $response = $this->postJson('/api/documents', $this->documentPayload($type, null, ['metadata' => []]))->assertCreated();

        $this->assertStringContainsString('"metadata":{}', (string) $response->getContent());
    }

    public function test_store_without_metadata_key_is_allowed_when_type_has_no_required_fields(): void
    {
        $type = $this->makeType([['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null]]);
        $payload = $this->documentPayload($type);
        unset($payload['metadata']);

        $this->postJson('/api/documents', $payload)->assertCreated()->assertJsonPath('data.metadata', []);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidTopLevelInput(): array
    {
        return [
            'missing name' => [['name' => null], 'name'],
            'empty name' => [['name' => ''], 'name'],
            'array name' => [['name' => ['x']], 'name'],
            'too long name' => [['name' => str_repeat('a', 256)], 'name'],
            'missing type' => [['document_type_id' => null], 'document_type_id'],
            'string type' => [['document_type_id' => 'abc'], 'document_type_id'],
            'unknown type' => [['document_type_id' => 999999], 'document_type_id'],
            'boolean type' => [['document_type_id' => true], 'document_type_id'],
            'decimal type' => [['document_type_id' => 1.5], 'document_type_id'],
            'missing department' => [['department_id' => null], 'department_id'],
            'array department' => [['department_id' => [1]], 'department_id'],
            'unknown department' => [['department_id' => 999999], 'department_id'],
            'boolean department' => [['department_id' => true], 'department_id'],
            'metadata string' => [['metadata' => 'x'], 'metadata'],
            'metadata number' => [['metadata' => 5], 'metadata'],
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('invalidTopLevelInput')]
    public function test_store_validates_top_level_input(array $override, string $error): void
    {
        $payload = array_merge($this->documentPayload($this->makeType()), $override);

        $this->postJson('/api/documents', $payload)->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_type_changed_between_validation_and_save_returns_409_and_stores_nothing(): void
    {
        $type = $this->makeType();
        $this->app->afterResolving(StoreDocumentRequest::class, fn () => $type->replaceFields([
            ['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'number', 'required' => true, 'options' => null],
        ]));

        $this->postJson('/api/documents', $this->documentPayload($type))->assertStatus(409)->assertJsonPath('message', 'The document type has changed. Reload the form.');

        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_type_deactivated_between_validation_and_save_returns_409(): void
    {
        $type = $this->makeType();
        $this->app->afterResolving(StoreDocumentRequest::class, fn () => $type->update(['active' => false]));

        $this->postJson('/api/documents', $this->documentPayload($type))->assertStatus(409);
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_boolean_ids_get_validation_errors_instead_of_an_empty_422(): void
    {
        $this->makeType([]);
        Department::factory()->create();

        $response = $this->postJson('/api/documents', ['name' => 'X', 'document_type_id' => true, 'department_id' => true])->assertUnprocessable();

        $response->assertJsonValidationErrors(['document_type_id', 'department_id']);
        $this->assertNotSame('', $response->json('message'));
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_ids_sent_as_numeric_strings_or_whole_floats_are_accepted_consistently(): void
    {
        $type = $this->makeType([['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => true, 'options' => null]]);
        $department = Department::factory()->create();

        $this->postJson('/api/documents', ['name' => 'A', 'document_type_id' => (string) $type->id, 'department_id' => (string) $department->id, 'metadata' => ['note' => 'x']])->assertCreated();
        $this->postJson('/api/documents', ['name' => 'B', 'document_type_id' => (float) $type->id, 'department_id' => (float) $department->id, 'metadata' => ['note' => 'x']])->assertCreated();
        $this->postJson('/api/documents', ['name' => 'C', 'document_type_id' => (float) $type->id, 'department_id' => $department->id, 'metadata' => []])->assertUnprocessable()->assertJsonValidationErrors('metadata.note');
    }

    public function test_creating_a_document_does_not_take_an_exclusive_lock_on_its_type(): void
    {
        $type = $this->makeType();
        DB::enableQueryLog();

        $this->postJson('/api/documents', $this->documentPayload($type))->assertCreated();

        $typeQueries = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query) => str_contains($query, 'from `document_types`'));
        $this->assertNotEmpty(array_filter($typeQueries, fn (string $query) => str_contains($query, 'lock in share mode')));
        $this->assertEmpty(array_filter($typeQueries, fn (string $query) => str_contains($query, 'for update')));
    }

    public function test_store_accepts_boundary_length_name(): void
    {
        $this->postJson('/api/documents', $this->documentPayload($this->makeType(), null, ['name' => str_repeat('a', 255)]))->assertCreated();
    }

    public function test_deactivated_type_cannot_be_used_for_a_new_document(): void
    {
        $type = $this->makeType(active: false);

        $this->postJson('/api/documents', $this->documentPayload($type))->assertUnprocessable()->assertJsonValidationErrors('document_type_id');
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_inactive_department_cannot_be_used_for_a_new_document(): void
    {
        $department = Department::factory()->inactive()->create();

        $this->postJson('/api/documents', $this->documentPayload($this->makeType(), $department))->assertUnprocessable()->assertJsonValidationErrors('department_id');
    }

    public function test_store_accepts_form_encoded_body_and_request_without_accept_header(): void
    {
        $type = $this->makeType([]);
        $department = Department::factory()->create();

        $this->post('/api/documents', ['name' => 'Form', 'document_type_id' => (string) $type->id, 'department_id' => (string) $department->id], ['Accept' => 'application/json'])->assertCreated();
        $this->call('POST', '/api/documents', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['name' => 'Bez Accept', 'document_type_id' => $type->id, 'department_id' => $department->id]))->assertCreated();

        $this->assertDatabaseCount('documents', 2);
    }

    public function test_xss_and_sql_payloads_are_stored_as_plain_data(): void
    {
        $payload = "<script>alert(1)</script>'; DROP TABLE documents; --";
        $type = $this->makeType();

        $this->postJson('/api/documents', $this->documentPayload($type, null, ['name' => $payload, 'metadata' => ['invoice_number' => $payload]]))
            ->assertCreated()
            ->assertJsonPath('data.name', $payload)
            ->assertJsonPath('data.metadata.invoice_number', $payload);

        $this->assertDatabaseCount('documents', 1);
        $this->getJson('/api/documents?department_id='.urlencode('1 OR 1=1'))->assertUnprocessable();
    }

    public function test_show_returns_document_with_metadata_and_active_files_only(): void
    {
        $document = $this->makeDocument($this->user);
        $document->files()->create(['original_name' => 'a.pdf', 'storage_key' => 'aa/1', 'sha256' => str_repeat('a', 64), 'size' => 10, 'mime_type' => 'application/pdf', 'uploaded_by' => $this->user->id]);
        $removed = $document->files()->create(['original_name' => 'b.pdf', 'storage_key' => 'aa/2', 'sha256' => str_repeat('b', 64), 'size' => 10, 'mime_type' => 'application/pdf', 'uploaded_by' => $this->user->id]);
        $removed->forceFill(['removed_at' => now()])->save();

        $response = $this->getJson("/api/documents/{$document->id}")->assertOk();

        $response->assertJsonPath('data.metadata.invoice_number', 'FV-1')->assertJsonCount(1, 'data.files')->assertJsonPath('data.files.0.name', 'a.pdf');
        $response->assertJsonStructure(['data' => ['files' => [['id', 'name', 'size', 'mime_type', 'sha256', 'created_at']]]]);
        $this->assertStringNotContainsString('storage_key', (string) $response->getContent());
        $this->assertStringNotContainsString('aa/1', (string) $response->getContent());
    }

    public function test_update_changes_name_department_and_metadata_but_keeps_type_and_author(): void
    {
        $document = $this->makeDocument($this->user);
        $department = Department::factory()->create();

        $this->putJson("/api/documents/{$document->id}", ['name' => 'Nový název', 'department_id' => $department->id, 'metadata' => ['invoice_number' => 'FV-2', 'payment_method' => 'cash']])
            ->assertOk()
            ->assertJsonPath('data.name', 'Nový název')
            ->assertJsonPath('data.department.id', $department->id)
            ->assertJsonPath('data.metadata', ['invoice_number' => 'FV-2', 'payment_method' => 'cash'])
            ->assertJsonPath('data.document_type.id', $document->document_type_id)
            ->assertJsonPath('data.author.id', $this->user->id);
    }

    public function test_update_without_metadata_keeps_stored_metadata(): void
    {
        $document = $this->makeDocument($this->user, null, ['invoice_number' => 'FV-9', 'quantity' => 2]);

        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $document->department_id])->assertOk()->assertJsonPath('data.metadata', ['invoice_number' => 'FV-9', 'quantity' => 2]);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function prohibitedUpdateFields(): array
    {
        return [
            'type' => ['document_type_id', 1],
            'type version' => ['type_version', 2],
            'status' => ['status', 'approved'],
            'author' => ['created_by', 1],
        ];
    }

    #[DataProvider('prohibitedUpdateFields')]
    public function test_update_rejects_fields_that_cannot_change(string $field, mixed $value): void
    {
        $document = $this->makeDocument($this->user);

        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $document->department_id, $field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame($document->name, $document->fresh()?->name);
    }

    public function test_update_validates_name_and_department(): void
    {
        $document = $this->makeDocument($this->user);

        $this->putJson("/api/documents/{$document->id}", [])->assertUnprocessable()->assertJsonValidationErrors(['name', 'department_id']);
        $this->putJson("/api/documents/{$document->id}", ['name' => str_repeat('a', 256), 'department_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors(['name', 'department_id']);
        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $document->department_id, 'metadata' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('metadata');
        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => true])->assertUnprocessable()->assertJsonValidationErrors('department_id');
    }

    public function test_update_keeps_a_department_that_was_deactivated_but_refuses_to_switch_to_another_inactive_one(): void
    {
        $document = $this->makeDocument($this->user);
        Department::whereKey($document->department_id)->update(['active' => false]);
        $inactive = Department::factory()->inactive()->create();

        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $document->department_id])->assertOk();
        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $inactive->id])->assertUnprocessable()->assertJsonValidationErrors('department_id');
    }

    public function test_update_is_idempotent_and_does_not_touch_timestamps_or_audit_when_nothing_changes(): void
    {
        $document = $this->makeDocument($this->user);
        $payload = ['name' => 'Stejný', 'department_id' => $document->department_id, 'metadata' => ['invoice_number' => 'FV-1']];

        $this->putJson("/api/documents/{$document->id}", $payload)->assertOk();
        $updatedAt = $document->fresh()?->updated_at;
        $events = DB::table('audit_events')->count();
        $this->travel(5)->minutes();

        $this->putJson("/api/documents/{$document->id}", $payload)->assertOk()->assertJsonPath('data.name', 'Stejný');

        $this->assertEquals($updatedAt, $document->fresh()?->updated_at);
        $this->assertSame($events, DB::table('audit_events')->count());
    }

    public function test_only_draft_documents_can_be_updated(): void
    {
        $document = $this->makeDocument($this->user);
        DB::table('documents')->where('id', $document->id)->update(['status' => 'archived']);

        $this->putJson("/api/documents/{$document->id}", ['name' => 'X', 'department_id' => $document->department_id])->assertStatus(409)->assertJsonPath('message', 'Only draft or rejected documents can be changed.');
        $this->assertSame($document->name, $document->fresh()?->name);
    }

    public function test_index_paginates_and_sorts_newest_first_by_default(): void
    {
        $type = $this->makeType();
        foreach (range(1, 3) as $i) {
            $this->travel(1)->minutes();
            $this->makeDocument($this->user, $type)->update(['name' => "Doklad $i"]);
        }

        $response = $this->getJson('/api/documents?per_page=2')->assertOk();

        $response->assertJsonStructure(['data' => [['id', 'name', 'status', 'document_type', 'department', 'author', 'metadata', 'created_at']], 'links', 'meta' => ['current_page', 'last_page', 'per_page', 'total']]);
        $this->assertSame(['Doklad 3', 'Doklad 2'], array_column($response->json('data'), 'name'));
        $response->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2);
        $this->assertSame(['Doklad 1'], array_column($this->getJson('/api/documents?per_page=2&page=2')->json('data'), 'name'));
        $this->assertArrayNotHasKey('files', $response->json('data.0'));
    }

    public function test_index_sorts_by_name_and_validates_sort_and_paging(): void
    {
        $type = $this->makeType();
        foreach (['Beta', 'Alfa', 'Gama'] as $name) {
            $this->makeDocument($this->user, $type)->update(['name' => $name]);
        }

        $this->assertSame(['Alfa', 'Beta', 'Gama'], array_column($this->getJson('/api/documents?sort=name')->json('data'), 'name'));
        $this->assertSame(['Gama', 'Beta', 'Alfa'], array_column($this->getJson('/api/documents?sort=-name')->json('data'), 'name'));

        foreach (['sort=metadata', 'sort=name;DROP', 'per_page=0', 'per_page=101', 'per_page=abc', 'page=0', 'status=archived', 'document_type_id=x'] as $query) {
            $this->getJson('/api/documents?'.$query)->assertUnprocessable();
        }
        $this->getJson('/api/documents?per_page=100')->assertOk();
    }

    public function test_index_filters_by_type_department_and_status(): void
    {
        $invoice = $this->makeType();
        $contract = $this->makeType();
        $finance = Department::factory()->create();
        $a = $this->makeDocument($this->user, $invoice);
        $a->update(['department_id' => $finance->id]);
        $b = $this->makeDocument($this->user, $contract);

        $this->assertSame([$a->id], array_column($this->getJson("/api/documents?document_type_id={$invoice->id}")->json('data'), 'id'));
        $this->assertSame([$b->id], array_column($this->getJson("/api/documents?document_type_id={$contract->id}")->json('data'), 'id'));
        $this->assertSame([$a->id], array_column($this->getJson("/api/documents?department_id={$finance->id}")->json('data'), 'id'));
        $this->assertCount(2, $this->getJson('/api/documents?status=draft')->json('data'));
        $this->assertCount(2, $this->getJson('/api/documents?document_type_id=&department_id=')->json('data'));
    }

    public function test_index_filters_documents_created_after_a_moment_for_the_week_card(): void
    {
        $type = $this->makeType();
        $old = $this->makeDocument($this->user, $type);
        $this->travel(8)->days();
        $boundary = now()->subDays(7);
        $recent = $this->makeDocument($this->user, $type);
        $this->travel(1)->minutes();
        $newest = $this->makeDocument($this->user, $type);

        $response = $this->getJson('/api/documents?per_page=1&created_after='.urlencode($boundary->toIso8601String()))->assertOk();

        $response->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $newest->id);
        $this->assertSame([$newest->id, $recent->id], array_column($this->getJson('/api/documents?created_after='.urlencode($boundary->toIso8601String()))->json('data'), 'id'));
        $this->getJson('/api/documents?created_after='.urlencode((string) $old->created_at?->toIso8601String()))->assertJsonPath('meta.total', 3);
        $this->getJson('/api/documents?created_after='.urlencode($boundary->copy()->setTimezone('+02:00')->toIso8601String()))->assertJsonPath('meta.total', 2);
        $this->getJson('/api/documents?created_after='.urlencode((string) $recent->created_at?->copy()->setTimezone('Europe/Prague')->addSecond()->toIso8601String()))->assertJsonPath('meta.total', 1);
        $this->assertCount(3, $this->getJson('/api/documents?created_after=')->json('data'));
        foreach (['created_after=yesterday-ish', 'created_after[]=2026-01-01', 'created_after=2026-13-45'] as $query) {
            $this->getJson('/api/documents?'.$query)->assertUnprocessable()->assertJsonValidationErrors('created_after');
        }
    }

    public function test_documents_of_deactivated_type_stay_readable_and_listed(): void
    {
        $document = $this->makeDocument($this->user);
        DocumentType::whereKey($document->document_type_id)->update(['active' => false]);

        $this->getJson("/api/documents/{$document->id}")->assertOk()->assertJsonPath('data.document_type.active', false);
        $this->assertCount(1, $this->getJson('/api/documents')->json('data'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function wrongMethods(): array
    {
        return [
            'delete document' => ['DELETE', '/api/documents/{id}'],
            'patch document' => ['PATCH', '/api/documents/{id}'],
            'put collection' => ['PUT', '/api/documents'],
            'delete collection' => ['DELETE', '/api/documents'],
            'put files' => ['PUT', '/api/documents/{id}/files'],
            'patch file' => ['PATCH', '/api/documents/{id}/files/1'],
        ];
    }

    #[DataProvider('wrongMethods')]
    public function test_unsupported_methods_return_405_and_change_nothing(string $method, string $uri): void
    {
        $document = $this->makeDocument($this->user);

        $this->json($method, str_replace('{id}', (string) $document->id, $uri))->assertStatus(405);
        $this->assertDatabaseCount('documents', 1);
    }

    public function test_unknown_or_malformed_ids_return_404(): void
    {
        foreach (['/api/documents/999999', '/api/documents/abc', '/api/documents/1.5', '/api/documents/1/files/abc'] as $uri) {
            $this->getJson($uri)->assertNotFound();
        }
    }

    public function test_responses_do_not_leak_author_email_or_password(): void
    {
        $document = $this->makeDocument($this->user);

        $content = (string) $this->getJson("/api/documents/{$document->id}")->getContent().$this->getJson('/api/documents')->getContent();

        $this->assertStringNotContainsString($this->user->email, $content);
        $this->assertStringNotContainsString('password', $content);
        $this->assertStringNotContainsString((string) $this->user->password, $content);
    }
}
