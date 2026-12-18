<?php

namespace Tests\Feature;

use App\Documents\DocumentAssistantText;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsDocumentAssistantCases;
use Tests\Concerns\BuildsDocumentAssistantModule;
use Tests\Concerns\DocumentAssistantCases;
use Tests\TestCase;

/**
 * Milestone 25, verified right after part A2 on the verification set of part 0: a question about the long contract gets
 * the sentence from its middle that the start and end of a summary (and the AI module's shortening for Příchozí) leave
 * out, and says the text is incomplete; a question about something absent still gets the start of every attachment; the
 * removed attachment never goes. The detail answers the state of the assistant for every user and document of the set.
 */
#[Group('extraction-binaries')]
class DocumentAssistantSelectionTest extends TestCase
{
    use BuildsDocumentAssistantCases, BuildsDocumentAssistantModule, RefreshDatabase;

    /**
     * @param  'summary'|'question'  $task
     * @return list<array{id: int, name: string, text: string}>
     */
    private function files(User $user, Document $document, string $task, string $question = ''): array
    {
        $payload = app(DocumentAssistantText::class)->compose($user, $document->fresh() ?? $document, $task, DocumentAssistantCases::TEXT_LIMIT, $question);
        $files = $payload->body['files'];
        $this->assertIsArray($files);
        $this->assertLessThanOrEqual(DocumentAssistantCases::TEXT_LIMIT, $payload->sentChars);

        return array_values($files);
    }

    public function test_a_question_finds_the_sentence_in_the_middle_of_the_long_contract(): void
    {
        $cases = $this->buildDocumentAssistantCases();
        $sentence = DocumentAssistantCases::TERMINATION_SENTENCE;
        $contract = $cases->longContract;
        $start = 'SMLOUVA O DÍLO č. SD-2027/118';

        $payload = app(DocumentAssistantText::class)->compose($cases->viewer, $contract, DocumentAssistantText::QUESTION, DocumentAssistantCases::TEXT_LIMIT, 'Jaká je výpovědní lhůta?');
        $files = $payload->body['files'];
        $this->assertIsArray($files);
        $this->assertCount(1, $files);
        $this->assertSame([$cases->longContractFile->id, 'smlouva-o-dilo-SD-2027-118.pdf'], [$files[0]['id'], $files[0]['name']]);
        $this->assertStringContainsString($sentence, $files[0]['text'], 'The sentence from the middle reaches the module.');
        $this->assertStringStartsWith($start, $files[0]['text'], 'With the start of the contract.');
        $this->assertFalse($payload->complete, 'The module learns it did not get the whole contract.');
        $this->assertFalse($payload->body['complete']);
        $this->assertLessThanOrEqual(DocumentAssistantCases::TEXT_LIMIT, $payload->sentChars);
        $original = (string) $payload->original($cases->longContractFile->id);
        $this->assertGreaterThan(30000, mb_strlen($original), 'The whole contract stays for the citations.');
        $this->assertStringContainsString($sentence, $original);

        $summary = $this->files($cases->author, $contract, DocumentAssistantText::SUMMARY);
        $this->assertStringStartsWith($start, $summary[0]['text']);
        $this->assertSame(1, substr_count($summary[0]['text'], DocumentAssistantText::GAP));
        $this->assertStringNotContainsString($sentence, $summary[0]['text'], 'A summary gets the start and the end like Příchozí.');

        $absent = $this->files($cases->viewer, $contract, DocumentAssistantText::QUESTION, 'Kdo dodal kancelářský papír?');
        $this->assertStringStartsWith($start, $absent[0]['text'], 'Nothing matches: the first chunk still goes.');
        $this->assertStringNotContainsString($sentence, $absent[0]['text']);

        $invoice = $this->files($cases->viewer, $cases->twoAttachments, DocumentAssistantText::QUESTION, 'Kolik je k úhradě?');
        $this->assertSame([[$cases->invoiceFile->id, 'faktura-FV-2027-0315.pdf'], [$cases->deliveryNoteFile->id, 'dodaci-list-DL-0412.pdf']], array_map(fn (array $file) => [$file['id'], $file['name']], $invoice));
        $this->assertStringContainsString(DocumentAssistantCases::INVOICE_QUOTE, $invoice[0]['text']);
        $this->assertStringContainsString(DocumentAssistantCases::DELIVERY_QUOTE, $invoice[1]['text']);
        $this->assertStringNotContainsString(DocumentAssistantCases::REMOVED_QUOTE, implode("\n", array_column($invoice, 'text')), 'The removed attachment never goes.');

        $this->assertSame([], $this->files($cases->author, $cases->withoutText, DocumentAssistantText::QUESTION, 'Co nabízí?'));
        $this->assertSame([], $this->files($cases->author, $cases->pendingText, DocumentAssistantText::QUESTION, 'Kolik je k úhradě?'));
    }

    public function test_the_detail_answers_the_state_of_the_assistant_for_every_user_and_document(): void
    {
        $cases = $this->buildDocumentAssistantCases();
        config(['contexico.modules.enabled' => true]);
        $this->documentAssistantModule(settings: ['exclude_departments' => DocumentAssistantCases::EXCLUDE_DEPARTMENTS, 'exclude_types' => DocumentAssistantCases::EXCLUDE_TYPES]);
        $reasons = ['twoAttachments' => null, 'longContract' => null, 'withoutText' => 'no_text', 'pendingText' => 'text_pending', 'inApproval' => null, 'approved' => null,
            'excludedByDepartment' => 'excluded', 'excludedByType' => 'excluded', 'nearMiss' => null, 'hidden' => null];
        $all = array_keys($reasons);
        $visible = ['admin' => $all, 'author' => $all, 'viewer' => array_values(array_diff($all, ['hidden'])), 'approver' => ['inApproval', 'approved'], 'outsider' => []];

        foreach ($cases->users() as $role => $user) {
            Sanctum::actingAs($user);
            foreach ($cases->documents() as $case => $document) {
                $response = $this->getJson('/api/documents/'.$document->id);
                if (! in_array($case, $visible[$role], true)) {
                    $response->assertNotFound();

                    continue;
                }
                $excluded = $reasons[$case] === 'excluded';
                $response->assertOk()->assertJsonPath('data.assistant', ['summary' => ! $excluded && in_array($role, ['admin', 'author'], true), 'questions' => ! $excluded, 'reason' => $reasons[$case]]);
            }
        }
    }
}
