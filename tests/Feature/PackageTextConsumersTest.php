<?php

namespace Tests\Feature;

use App\Classification\InboxClassifier;
use App\Documents\DocumentLinks;
use App\Enums\ExtractionMethod;
use App\Enums\ExtractionStatus;
use App\Enums\SuggestionStatus;
use App\Extraction\InboxTextProcessor;
use App\Jobs\ClassifyInboxItem;
use App\Jobs\ExtractInboxItemText;
use App\Models\Document;
use App\Models\DocumentCounterparty;
use App\Models\DocumentFile;
use App\Models\DocumentReference;
use App\Models\InboxItem;
use App\Models\InboxItemSuggestion;
use App\Models\InboxItemText;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsClassification;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsInbox;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\BuildsPackages;
use Tests\TestCase;

/**
 * Milestone 27, Kvalita / Konzumenti: the text of Office files read by the real reader in its subprocess goes to the
 * consumers unchanged — a rule by text catches a workbook in the inbox, a negated condition is decided by the real
 * text, the IČO of a Word file makes a business partner (with Naše firma filled in) and the number of an order in
 * a table of a Word file links the documents in Propojení.
 */
#[Group('extraction-binaries')]
class PackageTextConsumersTest extends TestCase
{
    use BuildsClassification, BuildsCounterparties, BuildsDocuments, BuildsInbox, BuildsLinks, BuildsPackages, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requirePackageReader();
        Storage::fake('documents');
        $temp = storage_path('framework/testing/package-consumers-'.getmypid());
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($temp));
        config(['contexico.extraction.temp_dir' => $temp]);
        $this->admin = User::factory()->admin()->create();
    }

    /**
     * An item taken over from the watched folder; its text job and then its classification run as the worker runs them.
     */
    private function arrive(string $name, string $fixture): InboxItem
    {
        $queue = Queue::fake();
        $item = $this->newItem($name, $fixture);
        foreach ($queue->pushed(ExtractInboxItemText::class) as $job) {
            $job->handle($this->app->make(InboxTextProcessor::class));
        }
        foreach ($queue->pushed(ClassifyInboxItem::class) as $job) {
            $job->handle($this->app->make(InboxClassifier::class));
        }

        $text = InboxItemText::query()->where('inbox_item_id', $item->id)->sole();
        $this->assertSame([ExtractionStatus::Done, ExtractionMethod::Office], [$text->status, $text->method], $name);

        return $item->refresh();
    }

    /**
     * An attachment the admin uploads through the API, read by the real reader.
     */
    private function attach(Document $document, UploadedFile $upload): DocumentFile
    {
        Sanctum::actingAs($this->admin);
        $file = DocumentFile::query()->findOrFail((int) $this->postFile($document, $upload)->assertCreated()->json('data.id'));
        $this->runExtraction($file);
        $this->assertSame([ExtractionStatus::Done, ExtractionMethod::Office], [$this->textOf($file)->status, $this->textOf($file)->method]);

        return $file;
    }

    /**
     * A Word file with a paragraph and a table of label and value rows, built at test time.
     *
     * @param  list<array{string, string}>  $rows
     */
    private function wordTable(string $paragraph, array $rows): UploadedFile
    {
        $cell = fn (string $text) => '<w:tc><w:p><w:r><w:t>'.htmlspecialchars($text, ENT_XML1).'</w:t></w:r></w:p></w:tc>';
        $table = '<w:tbl>'.implode('', array_map(fn (array $row) => '<w:tr>'.$cell($row[0]).$cell($row[1]).'</w:tr>', $rows)).'</w:tbl>';
        $parts = $this->packageParts('docx');
        $parts['word/document.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            .'<w:p><w:r><w:t>'.htmlspecialchars($paragraph, ENT_XML1).'</w:t></w:r></w:p>'.$table.'</w:body></w:document>';

        return UploadedFile::fake()->createWithContent('faktura.docx', (string) file_get_contents($this->writePackage($parts, 'docx')));
    }

    public function test_a_rule_by_text_catches_a_workbook_in_the_inbox(): void
    {
        $type = $this->makeType();
        $rule = $this->classificationRule('Ceníky skladu', [['text', 'contains_any', 'jantarek']], ['document_type_id' => $type->id]);

        $item = $this->arrive('cenik-skladu.xlsx', 'package-sheet.xlsx');

        $suggestion = InboxItemSuggestion::query()->where('inbox_item_id', $item->id)->sole();
        $this->assertSame([SuggestionStatus::Suggested, $rule->id, $type->id], [$suggestion->status, $suggestion->rule_id, $suggestion->document_type_id]);
        $this->assertSame(1, $rule->refresh()->matched_count);
    }

    public function test_a_negated_condition_is_decided_by_the_real_text(): void
    {
        $type = $this->makeType();
        $rule = $this->classificationRule('Bez jantarku', [['text', 'contains_any', 'jantarek', true]], ['document_type_id' => $type->id]);

        $sheet = $this->arrive('cenik-skladu.xlsx', 'package-sheet.xlsx');
        $word = $this->arrive('smlouva.docx', 'package-text.docx');

        $this->assertSame(SuggestionStatus::None, InboxItemSuggestion::query()->where('inbox_item_id', $sheet->id)->sole()->status, 'The workbook contains the word, so "does not contain" no longer holds as it did without text.');
        $word = InboxItemSuggestion::query()->where('inbox_item_id', $word->id)->sole();
        $this->assertSame([SuggestionStatus::Suggested, $rule->id], [$word->status, $word->rule_id]);
    }

    public function test_the_ico_of_a_word_file_makes_a_business_partner_and_our_company_never_does(): void
    {
        $this->ours();
        $document = $this->linkDocument($this->admin, $this->partyType('Faktura'), 'Faktura za dodávku');
        $this->attach($document, self::upload('package-text.docx', 'faktura-dodavatele.docx'));

        $this->app->make(DocumentLinks::class)->refresh($document);

        $partner = $this->holder('company 12345670');
        $this->assertNotNull($partner, 'IČO from the table of the Word file.');
        $this->assertSame(['company 12345670', 'vat CZ12345670'], $this->identifiersOf($partner));
        $this->assertSame([$partner => DocumentCounterparty::AUTO], $this->rowsOf($document));
        $this->assertNull($this->holder('company 87654321'));
        $this->getJson('/api/documents/'.$document->id.'/counterparty')->assertOk()->assertJsonPath('data.state', 'auto')
            ->assertJsonPath('data.counterparties.0.id', $partner)->assertJsonPath('data.counterparties.0.identifiers.0', ['kind' => 'company', 'value' => '12345670']);
    }

    public function test_the_number_of_an_order_in_a_table_of_a_word_file_links_the_documents(): void
    {
        $invoice = $this->linkType('Faktura', 'fa');
        $order = $this->linkType('Objednávka', 'obj');
        $this->configureLinking($invoice, [$order->id => ['labels' => ['Číslo objednávky']]]);
        $this->configureLinking($order);
        $links = $this->app->make(DocumentLinks::class);
        $target = $this->linkDocument($this->admin, $order, 'Objednávka kancelářských židlí', ['number' => 'OBJ-8001']);
        $other = $this->linkDocument($this->admin, $order, 'Jiná objednávka', ['number' => 'OBJ-8002']);
        $links->refresh($target);
        $links->refresh($other);
        $citing = $this->linkDocument($this->admin, $invoice, 'Faktura za židle');

        $file = $this->attach($citing, $this->wordTable('Faktura – daňový doklad', [['Dodavatel', 'Kalcitovna s.r.o.'], ['Číslo objednávky', 'OBJ-8001'], ['Celkem', '48 400 Kč']]));
        $this->assertStringContainsString("Číslo objednávky\tOBJ-8001", (string) $this->textOf($file)->content, 'A row of the table is one line, its cells divided.');
        $links->refresh($citing);

        $this->assertSame([[$target->id, $citing->id]], $this->activeLinks());
        $reference = DocumentReference::query()->where('document_id', $citing->id)->where('kind', DocumentReference::REFERENCE)->sole();
        $this->assertSame(['OBJ-8001', DocumentReference::FROM_TEXT, $file->id], [$reference->number, $reference->source, $reference->document_file_id]);
    }
}
