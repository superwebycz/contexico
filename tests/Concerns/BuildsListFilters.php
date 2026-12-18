<?php

namespace Tests\Concerns;

use App\Documents\MetadataSchema;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * The test set of the list filters of milestone 23 (part 0.1 of the brief): the type Faktura in three versions
 * (version 1: due_date a date, amount_due a number, supplier and vs text; version 2: amount_due an amount; version 3:
 * the choice payment), a contract whose due_date is text (the same key, another data type), and documents whose
 * metadata are stored exactly as given — wrong values too (an impossible date, an empty string, a number as text,
 * 1.0e15) — with search_text as DocumentCreator writes it.
 */
trait BuildsListFilters
{
    protected function filterInvoiceType(string $name = 'Faktura', bool $counterparties = true): DocumentType
    {
        $type = DocumentType::factory()->create(['name' => $name, 'counterparties' => $counterparties]);
        $type->defineFields(self::filterInvoiceFields(1));
        $type->replaceFields(self::filterInvoiceFields(2));
        $type->replaceFields(self::filterInvoiceFields(3));

        return $type->refresh();
    }

    /**
     * @return list<array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}>
     */
    protected static function filterInvoiceFields(int $version): array
    {
        $fields = [
            ['key' => 'due_date', 'name' => 'Datum splatnosti', 'data_type' => 'date', 'required' => false, 'options' => null],
            ['key' => 'amount_due', 'name' => 'Celkem k úhradě', 'data_type' => $version === 1 ? 'number' : 'amount', 'required' => false, 'options' => null],
            ['key' => 'supplier', 'name' => 'Dodavatel', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'vs', 'name' => 'Variabilní symbol', 'data_type' => 'text', 'required' => false, 'options' => null],
        ];
        if ($version >= 3) {
            $fields[] = ['key' => 'payment', 'name' => 'Úhrada', 'data_type' => 'select', 'required' => false, 'options' => ['zaplaceno', 'nezaplaceno']];
        }

        return $fields;
    }

    protected function filterContractType(string $name = 'Smlouva'): DocumentType
    {
        $type = DocumentType::factory()->create(['name' => $name, 'counterparties' => true]);
        $type->defineFields([
            ['key' => 'due_date', 'name' => 'Splatnost', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text', 'required' => false, 'options' => null],
        ]);

        return $type->refresh();
    }

    /**
     * A document of the type in the version (the current one when null) with the metadata stored as given.
     *
     * @param  array<string, mixed>  $metadata
     */
    protected function filterDocument(DocumentType $type, User $owner, array $metadata, ?int $version = null, string $name = 'Doklad', ?CarbonInterface $createdAt = null): Document
    {
        $version ??= $type->version;

        return Document::factory()->ownedBy($owner)->create([
            'document_type_id' => $type->id,
            'type_version' => $version,
            'department_id' => Department::query()->value('id') ?? Department::factory()->create()->id,
            'name' => $name,
            'metadata' => $metadata,
            'search_text' => (new MetadataSchema($type->fieldsAtVersion($version)->get()))->searchText($metadata),
            ...($createdAt === null ? [] : ['created_at' => $createdAt, 'updated_at' => $createdAt]),
        ]);
    }

    /**
     * Ids of the documents, sorted, for comparing with the ids of a list.
     *
     * @param  list<Document>  $documents
     * @return list<int>
     */
    protected static function filterIds(array $documents): array
    {
        $ids = array_map(fn (Document $document) => $document->id, $documents);
        sort($ids);

        return $ids;
    }
}
