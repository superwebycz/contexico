<?php

namespace Tests\Concerns;

use App\Documents\DocumentLinks;
use App\Documents\LinkingSettings;
use App\Documents\ReferenceNumbers;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentReference;
use App\Models\DocumentType;
use App\Models\DocumentTypeLinking;
use App\Models\DocumentTypeLinkTarget;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;

/**
 * Documents, numbers in the register and linking settings for the tests of milestone 18, and the measurement set of
 * tests/Fixtures/linking (milestones 18 and 19).
 */
trait BuildsLinks
{
    use BuildsFileTexts;

    protected function linkType(string $name, string $code): DocumentType
    {
        $type = DocumentType::factory()->create(['name' => $name, 'code' => $code]);
        $type->defineFields([
            ['key' => 'number', 'name' => 'Číslo', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'order_number', 'name' => 'Číslo objednávky', 'data_type' => 'text', 'required' => false, 'options' => null],
            ['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text', 'required' => false, 'options' => null],
        ]);

        return $type;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    protected function linkDocument(User $owner, DocumentType $type, string $name, array $metadata = [], ?string $status = null): Document
    {
        return Document::factory()->ownedBy($owner)->create([
            'document_type_id' => $type->id,
            'type_version' => $type->version,
            'department_id' => Department::query()->value('id') ?? Department::factory()->create()->id,
            'name' => $name,
            'metadata' => $metadata,
            ...($status === null ? [] : ['status' => $status]),
        ]);
    }

    protected function ownNumber(Document $document, string $number, string $source = DocumentReference::FROM_FIELD): void
    {
        DocumentReference::query()->create(['document_id' => $document->id, 'kind' => DocumentReference::OWN, 'type_id' => $document->document_type_id,
            'number' => $number, 'canonical' => ReferenceNumbers::canonical($number), 'source' => $source, 'source_key' => $source === DocumentReference::FROM_FIELD ? 'number' : null]);
    }

    protected function cites(Document $document, DocumentType $target, string $number, string $source = DocumentReference::FROM_TEXT, ?int $clientId = null): void
    {
        DocumentReference::query()->create(['document_id' => $document->id, 'kind' => DocumentReference::REFERENCE, 'type_id' => $target->id,
            'number' => $number, 'canonical' => ReferenceNumbers::canonical($number), 'source' => $source,
            'source_key' => $source === DocumentReference::FROM_TEXT ? 'Číslo objednávky' : null, 'client_id' => $clientId]);
    }

    /**
     * @param  array<int, array{fields?: list<string>, labels?: list<string>}>  $targets  target type id => where the number is
     * @param  list<string>  $ownLabels
     * @param  list<string>  $ownFields
     * @param  list<string>  $words
     */
    protected function configureLinking(DocumentType $type, array $targets = [], array $ownLabels = [], array $ownFields = ['number'], bool $fromName = false, array $words = []): void
    {
        DocumentTypeLinking::query()->updateOrCreate(['document_type_id' => $type->id], ['own_fields' => $ownFields, 'own_labels' => $ownLabels, 'own_from_name' => $fromName, 'search_words' => $words]);
        DocumentTypeLinkTarget::query()->where('document_type_id', $type->id)->delete();
        foreach ($targets as $targetId => $where) {
            DocumentTypeLinkTarget::query()->create(['document_type_id' => $type->id, 'target_type_id' => $targetId, 'fields' => $where['fields'] ?? [], 'labels' => $where['labels'] ?? []]);
        }
    }

    /**
     * The measurement set of tests/Fixtures/linking: its three types with the recommended Propojení settings, every
     * document with its attachment text, recomputed together (bulk) or one by one in order (sequential) or reversed.
     *
     * @return array{types: array<string, DocumentType>, documents: array<string, Document>, expected: array<string, mixed>}
     */
    protected function loadMeasurementSet(User $owner, string $mode = 'bulk'): array
    {
        /** @var array{documents: array<string, array{type: string, name: string, file: string, fields: array<string, mixed>}>, types: array<string, string>} $expected */
        $expected = json_decode((string) file_get_contents(base_path('tests/Fixtures/linking/expected.json')), true);
        $fields = [
            'invoice' => [['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => false, 'options' => null], ['key' => 'order_number', 'name' => 'Číslo objednávky', 'data_type' => 'text', 'required' => false, 'options' => null], ['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text', 'required' => false, 'options' => null], ['key' => 'supplier_ico', 'name' => 'IČO dodavatele', 'data_type' => 'text', 'required' => false, 'options' => null], ['key' => 'amount_total', 'name' => 'Celkem k úhradě', 'data_type' => 'amount', 'required' => false, 'options' => null]],
            'order' => [['key' => 'amount_total', 'name' => 'Celkem', 'data_type' => 'amount', 'required' => false, 'options' => null]],
            'contract' => [['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text', 'required' => false, 'options' => null], ['key' => 'parent_contract', 'name' => 'Navazuje na smlouvu', 'data_type' => 'text', 'required' => false, 'options' => null], ['key' => 'contract_value', 'name' => 'Hodnota smlouvy', 'data_type' => 'amount', 'required' => false, 'options' => null]],
        ];
        $types = [];
        foreach ($expected['types'] as $kind => $name) {
            $types[$kind] = DocumentType::factory()->create(['name' => $name, 'code' => $kind]);
            $types[$kind]->defineFields($fields[$kind]);
        }
        $settings = app(LinkingSettings::class);
        foreach ($types as $type) {
            $recommendation = $settings->recommend($type);
            Assert::assertNotNull($recommendation, $type->name.' is recognised.');
            $settings->save(Request::create('/'), $type, LinkingSettings::asSettings($recommendation));
        }

        $documents = [];
        foreach ($expected['documents'] as $key => $row) {
            $documents[$key] = $this->linkDocument($owner, $types[$row['type']], $row['name'], $row['fields']);
            $this->indexedFile($documents[$key], (string) file_get_contents(base_path('tests/Fixtures/linking/'.$row['file'])), $key.'.txt');
        }
        $links = app(DocumentLinks::class);
        if ($mode === 'bulk') {
            $links->refreshMany();
        } else {
            foreach ($mode === 'reversed' ? array_reverse($documents) : $documents as $document) {
                $links->refresh($document);
            }
        }

        return ['types' => $types, 'documents' => $documents, 'expected' => $expected];
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    protected function activeLinks(): array
    {
        return array_values(DB::table('document_links')->whereNull('removed_at')->orderBy('document_a_id')->orderBy('document_b_id')->get(['document_a_id', 'document_b_id'])
            ->map(fn ($row) => [(int) $row->document_a_id, (int) $row->document_b_id])->all());
    }
}
