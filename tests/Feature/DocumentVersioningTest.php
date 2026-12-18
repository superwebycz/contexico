<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class DocumentVersioningTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $user;

    private DocumentType $type;

    private int $documentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);

        $this->type = $this->makeType([
            ['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'payment_method', 'name' => 'Způsob úhrady', 'data_type' => 'select', 'required' => false, 'options' => ['transfer', 'cash']],
        ]);
        $this->documentId = (int) $this->postJson('/api/documents', $this->documentPayload($this->type, null, ['metadata' => ['invoice_number' => 'FV-1', 'payment_method' => 'cash']]))->assertCreated()->json('data.id');

        $this->type->replaceFields([
            ['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'payment_method', 'name' => 'Způsob úhrady', 'data_type' => 'select', 'required' => true, 'options' => ['transfer', 'card']],
            ['key' => 'variable_symbol', 'name' => 'Variabilní symbol', 'data_type' => 'text', 'required' => true, 'options' => null],
        ]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function update(array $metadata): array
    {
        return ['name' => 'Faktura', 'department_id' => Department::firstOrFail()->id, 'metadata' => $metadata];
    }

    public function test_type_moved_to_version_2(): void
    {
        $this->assertSame(2, $this->type->fresh()?->version);
    }

    public function test_document_on_version_1_is_still_read_according_to_version_1(): void
    {
        $this->getJson("/api/documents/{$this->documentId}")
            ->assertOk()
            ->assertJsonPath('data.type_version', 1)
            ->assertJsonPath('data.metadata', ['invoice_number' => 'FV-1', 'payment_method' => 'cash']);

        $fields = $this->getJson("/api/document-types/{$this->type->id}?version=1")->assertOk()->json('data.fields');
        $this->assertSame(['invoice_number', 'payment_method'], array_column($fields, 'key'));
        $this->assertSame(['transfer', 'cash'], $fields[1]['options']);
    }

    public function test_document_on_version_1_is_validated_according_to_version_1(): void
    {
        $this->putJson("/api/documents/{$this->documentId}", $this->update(['invoice_number' => 'FV-2', 'payment_method' => 'cash']))
            ->assertOk()->assertJsonPath('data.type_version', 1)->assertJsonPath('data.metadata.payment_method', 'cash');

        $this->putJson("/api/documents/{$this->documentId}", $this->update(['invoice_number' => 'FV-2', 'payment_method' => 'card']))
            ->assertUnprocessable()->assertJsonValidationErrors('metadata.payment_method');
        $this->putJson("/api/documents/{$this->documentId}", $this->update(['invoice_number' => 'FV-2', 'variable_symbol' => '123']))
            ->assertUnprocessable()->assertJsonValidationErrors('metadata.variable_symbol');
    }

    public function test_new_document_uses_version_2(): void
    {
        $this->postJson('/api/documents', $this->documentPayload($this->type, null, ['metadata' => ['invoice_number' => 'FV-3', 'payment_method' => 'cash']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['metadata.payment_method', 'metadata.variable_symbol']);

        $this->postJson('/api/documents', $this->documentPayload($this->type, null, ['metadata' => ['invoice_number' => 'FV-3', 'payment_method' => 'card', 'variable_symbol' => '123']]))
            ->assertCreated()->assertJsonPath('data.type_version', 2);
    }

    public function test_cosmetic_type_change_does_not_affect_existing_document_version(): void
    {
        $this->type->replaceFields([
            ['key' => 'invoice_number', 'name' => 'Číslo dokladu', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'payment_method', 'name' => 'Úhrada', 'data_type' => 'select', 'required' => true, 'options' => ['transfer', 'card']],
            ['key' => 'variable_symbol', 'name' => 'VS', 'data_type' => 'text', 'required' => true, 'options' => null],
        ]);

        $this->assertSame(2, $this->type->fresh()?->version);
        $this->getJson("/api/documents/{$this->documentId}")->assertJsonPath('data.type_version', 1);
        $this->assertSame('Způsob úhrady', $this->getJson("/api/document-types/{$this->type->id}?version=1")->json('data.fields.1.name'));
    }

    public function test_deactivated_type_keeps_existing_documents_readable_and_editable_but_blocks_new_ones(): void
    {
        $this->type->update(['active' => false]);

        $this->getJson("/api/documents/{$this->documentId}")->assertOk();
        $this->putJson("/api/documents/{$this->documentId}", $this->update(['invoice_number' => 'FV-9']))->assertOk();
        $this->postJson('/api/documents', $this->documentPayload($this->type, null, ['metadata' => ['invoice_number' => 'FV-3']]))
            ->assertUnprocessable()->assertJsonValidationErrors('document_type_id');
    }
}
