<?php

namespace Tests\Feature;

use App\Models\Document;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsApprovals;
use Tests\Concerns\BuildsDocumentAssistantModule;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\FakesDocumentAssistant;
use Tests\TestCase;

/**
 * Milestone 25, refinement 8: the module of the document assistant gets the data and the texts of the one document and
 * nothing else of the archive — no approval comments, no history or audit (old names, values and summaries), no linked
 * document, no other document of the same author and no removed attachment. Every such place holds a canary that is
 * really in the database, and no request of either endpoint carries any of them.
 */
class DocumentAssistantPrivacyTest extends TestCase
{
    use BuildsApprovals, BuildsDocumentAssistantModule, BuildsFileTexts, FakesDocumentAssistant, RefreshDatabase;

    private const NAME = 'Faktura FV-2026-77 za kancelářský papír';

    private const NUMBER = 'FV-2026-77';

    private const TEXT = 'Celkem k úhradě: 48 400 Kč. Dodavatel Papírna Jasan, splatnost 14. 4. 2026.';

    private const SUMMARY = 'Faktura za kancelářský papír od Papírny Jasan.';

    private const CANARIES = [
        'rejection comment' => 'KANAR-ZAMITNUTI-4101',
        'approval comment' => 'KANAR-SCHVALENI-4102',
        'old name in the history' => 'KANAR-STARY-NAZEV-4103',
        'old field value in the history' => 'KANAR-STARE-CISLO-4104',
        'old summary in the history' => 'KANAR-STARE-SHRNUTI-4105',
        'name of the linked document' => 'KANAR-VAZBA-NAZEV-4106',
        'field value of the linked document' => 'KANAR-VAZBA-CISLO-4107',
        'attachment text of the linked document' => 'KANAR-VAZBA-TEXT-4108',
        'summary of the linked document' => 'KANAR-VAZBA-SHRNUTI-4109',
        'name of another document of the author' => 'KANAR-JINY-NAZEV-4110',
        'field value of another document of the author' => 'KANAR-JINY-CISLO-4111',
        'attachment text of another document of the author' => 'KANAR-JINY-TEXT-4112',
        'summary of another document of the author' => 'KANAR-JINY-SHRNUTI-4113',
        'text of a removed attachment' => 'KANAR-ODEBRANA-TEXT-4114',
        'name of a removed attachment' => 'KANAR-ODEBRANA-NAZEV-4115',
        'name of an attachment removed through the API' => 'KANAR-ODEBRANA-API-4116',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        config(['contexico.modules.enabled' => true, 'contexico.modules.allow_private_network' => true, 'contexico.documents.document_assistant_per_minute' => 100]);
        $this->setUpApprovals();
        $this->documentAssistantModule();
        $this->fakeDocumentAssistant();
    }

    /**
     * Another document of the author with a canary in its name, a field, its summary and the text of its attachment.
     */
    private function canaryDocument(string $prefix): Document
    {
        $document = $this->makeDocument($this->author, metadata: ['invoice_number' => self::CANARIES["field value of $prefix"]]);
        $document->forceFill(['name' => self::CANARIES["name of $prefix"], 'summary' => self::CANARIES["summary of $prefix"].' je shrnutí jiného dokladu.'])->save();
        $this->indexedFile($document, 'Text přílohy: '.self::CANARIES["attachment text of $prefix"], 'jina-priloha.pdf');

        return $document;
    }

    /**
     * The canary is somewhere in the database, so its absence from a request means something.
     */
    private function assertPlanted(string $canary, string $where): void
    {
        foreach (DB::select('SHOW TABLES') as $row) {
            $table = (string) array_values((array) $row)[0];
            if (str_contains((string) json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR), $canary)) {
                return;
            }
        }
        $this->fail("The $where is not in the database.");
    }

    public function test_the_module_gets_this_document_alone_and_nothing_else_of_the_archive(): void
    {
        $this->document->forceFill(['name' => self::CANARIES['old name in the history'], 'metadata' => ['invoice_number' => self::CANARIES['old field value in the history']]])->save();
        $own = $this->indexedFile($this->document, self::TEXT, 'faktura.pdf');
        $removed = $this->indexedFile($this->document, 'Text odebrané přílohy: '.self::CANARIES['text of a removed attachment'], self::CANARIES['name of a removed attachment'].'.pdf');
        $removed->forceFill(['removed_at' => now()])->save();
        $deleted = $this->indexedFile($this->document, 'Text přílohy odebrané uživatelem.', self::CANARIES['name of an attachment removed through the API'].'.pdf');
        $linked = $this->canaryDocument('the linked document');
        $this->canaryDocument('another document of the author');

        $this->actAs($this->author);
        $this->putJson('/api/documents/'.$this->document->id, ['name' => self::NAME, 'department_id' => $this->department->id, 'metadata' => ['invoice_number' => self::NUMBER]])->assertOk();
        $this->putJson('/api/documents/'.$this->document->id.'/summary', ['summary' => self::CANARIES['old summary in the history'].' je dřívější shrnutí.'])->assertOk();
        $this->putJson('/api/documents/'.$this->document->id.'/summary', ['summary' => self::SUMMARY])->assertOk();
        $this->deleteJson('/api/documents/'.$this->document->id.'/files/'.$deleted->id)->assertNoContent();
        $this->postJson('/api/documents/'.$this->document->id.'/related', ['document_id' => $linked->id])->assertCreated();
        $this->submit();
        $this->actAs($this->first)->postJson('/api/documents/'.$this->document->id.'/approval/steps/'.$this->stepId().'/reject', ['comment' => self::CANARIES['rejection comment'].' chybí podpis'])->assertOk();
        $this->submit();
        $this->actAs($this->first)->postJson('/api/documents/'.$this->document->id.'/approval/steps/'.$this->stepId().'/approve', ['comment' => self::CANARIES['approval comment'].' v pořádku'])->assertOk();
        $this->assertSame('in_approval', $this->document->refresh()->status);
        foreach (self::CANARIES as $where => $canary) {
            $this->assertPlanted($canary, $where);
        }

        $this->proposeSummary($this->author, $this->document)->assertOk();
        $this->askAbout($this->author, $this->document, ['question' => 'Co napsal schvalovatel a jaký byl původní název, číslo a shrnutí?'])->assertOk();
        $this->askAbout($this->admin, $this->document, ['question' => 'Které doklady jsou propojené a co obsahují odebrané přílohy?'])->assertOk();

        $this->assertCount(3, $this->assistantSent);
        foreach ($this->assistantSent as $i => $sent) {
            $body = (array) json_decode($sent['body'], true);
            $task = $body['task'].' '.$i;
            foreach (self::CANARIES as $where => $canary) {
                $this->assertStringNotContainsString($canary, $sent['body'], "$task: the $where never goes to the module.");
            }
            $this->assertStringNotContainsString('KANAR', $sent['body'], $task);
            $this->assertSame([$own->id], array_column($body['files'], 'id'), $task);
            $this->assertSame(self::TEXT, $body['files'][0]['text'], $task);
            $this->assertStringContainsString('Název: '.self::NAME, $body['document']['data'], $task);
            $this->assertStringContainsString('Číslo faktury: '.self::NUMBER, $body['document']['data'], $task);
            $this->assertSame($body['task'] === 'question', str_contains($body['document']['data'], 'Shrnutí: '.self::SUMMARY), $task.': the saved summary goes with a question only.');
            $this->assertSame('Finance', $body['document']['department'], $task);
        }
    }
}
