<?php

namespace Tests\Concerns;

use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

trait BuildsDocuments
{
    /**
     * @return list<array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}>
     */
    protected static function invoiceFields(): array
    {
        return [
            ['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'quantity', 'name' => 'Množství', 'data_type' => 'number', 'required' => false, 'options' => null],
            ['key' => 'due_date', 'name' => 'Datum splatnosti', 'data_type' => 'date', 'required' => false, 'options' => null],
            ['key' => 'amount_total', 'name' => 'Částka celkem', 'data_type' => 'amount', 'required' => false, 'options' => null],
            ['key' => 'payment_method', 'name' => 'Způsob úhrady', 'data_type' => 'select', 'required' => false, 'options' => ['transfer', 'cash']],
            ['key' => 'cost_department', 'name' => 'Nákladové oddělení', 'data_type' => 'department_ref', 'required' => false, 'options' => null],
            ['key' => 'approver', 'name' => 'Schvalovatel', 'data_type' => 'user_ref', 'required' => false, 'options' => null],
        ];
    }

    /**
     * @param  list<array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}>|null  $fields
     */
    protected function makeType(?array $fields = null, bool $active = true): DocumentType
    {
        $type = DocumentType::factory()->create(['active' => $active]);
        $type->defineFields($fields ?? self::invoiceFields());

        return $type;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    protected function makeDocument(User $owner, ?DocumentType $type = null, array $metadata = ['invoice_number' => 'FV-1']): Document
    {
        $type ??= $this->makeType();

        return Document::factory()->ownedBy($owner)->create([
            'document_type_id' => $type->id,
            'type_version' => $type->version,
            'metadata' => $metadata,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function documentPayload(DocumentType $type, ?Department $department = null, array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Faktura FV-1',
            'document_type_id' => $type->id,
            'department_id' => ($department ?? Department::factory()->create())->id,
            'metadata' => ['invoice_number' => 'FV-1'],
        ];
    }

    protected static function fixture(string $name): string
    {
        return base_path('tests/Fixtures/files/'.$name);
    }

    protected static function upload(string $fixture, ?string $clientName = null, ?string $clientMime = null): UploadedFile
    {
        $file = UploadedFile::fake()->createWithContent($clientName ?? $fixture, (string) file_get_contents(self::fixture($fixture)));

        return $clientMime === null ? $file : $file->mimeType($clientMime);
    }

    /**
     * @return TestResponse<Response>
     */
    protected function postFile(Document $document, UploadedFile $file): TestResponse
    {
        return $this->post("/api/documents/{$document->id}/files", ['file' => $file], ['Accept' => 'application/json']);
    }
}
