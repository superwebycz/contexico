<?php

namespace Tests\Feature;

use AiSuggest\Text\Folding;
use App\Documents\DocumentAccess;
use App\Documents\DocumentAssistantScope;
use App\Enums\ApprovalInstanceStatus;
use App\Enums\ApprovalStepStatus;
use App\Enums\DocumentStatus;
use App\Enums\ExtractionMethod;
use App\Enums\ExtractionStatus;
use App\Extraction\TextExtractor;
use App\Extraction\ToolExtractor;
use App\Models\ApprovalInstance;
use App\Models\ApprovalStep;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Search\TextFolder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsDocumentAssistantCases;
use Tests\Concerns\BuildsDocumentAssistantModule;
use Tests\Concerns\DocumentAssistantCases;
use Tests\Concerns\FakesDocumentAssistant;
use Tests\TestCase;

/**
 * Milestone 25, part 0: the verification set is what its names claim — who sees which document, which attachments are
 * active and what text they have, where the sentence of the long contract lies against the start and end a 12 000
 * character limit keeps, the approval states and which department and type the exclusion settings match.
 */
#[Group('extraction-binaries')]
class DocumentAssistantCasesTest extends TestCase
{
    use BuildsDocumentAssistantCases, BuildsDocumentAssistantModule, FakesDocumentAssistant, RefreshDatabase;

    private DocumentAssistantCases $cases;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__, 2).'/modules/ai-suggest/src/Text/Folding.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cases = $this->buildDocumentAssistantCases();
    }

    /**
     * @return array<string, list<string>>
     */
    private static function expectedVisibility(): array
    {
        $all = ['twoAttachments', 'longContract', 'withoutText', 'pendingText', 'inApproval', 'approved', 'excludedByDepartment', 'excludedByType', 'nearMiss', 'hidden'];

        return [
            'admin' => $all,
            'author' => $all,
            'viewer' => array_values(array_diff($all, ['hidden'])),
            'approver' => ['inApproval', 'approved'],
            'outsider' => [],
        ];
    }

    public function test_every_user_sees_exactly_the_expected_documents(): void
    {
        $documents = $this->cases->documents();
        $ids = array_map(fn (Document $document) => $document->id, $documents);

        foreach ($this->cases->users() as $key => $user) {
            $visible = app(DocumentAccess::class)->visibleTo(Document::query()->whereIn('documents.id', array_values($ids)), $user)->pluck('documents.id')->map(fn (mixed $id) => (int) $id)->all();

            $this->assertSame(self::expectedVisibility()[$key], array_keys(array_filter($ids, fn (int $id) => in_array($id, $visible, true))), $key);
        }
    }

    public function test_the_detail_answers_like_the_visibility(): void
    {
        foreach ($this->cases->users() as $key => $user) {
            Sanctum::actingAs($user);
            foreach ($this->cases->documents() as $case => $document) {
                $this->getJson("/api/documents/{$document->id}")->assertStatus(in_array($case, self::expectedVisibility()[$key], true) ? 200 : 404);
            }
        }
    }

    public function test_the_author_owns_every_document_and_the_viewer_and_approver_are_neither_author_nor_admin(): void
    {
        $cases = $this->cases;

        $this->assertTrue($cases->admin->isAdmin());
        foreach ([$cases->author, $cases->viewer, $cases->approver, $cases->outsider] as $user) {
            $this->assertFalse($user->isAdmin(), $user->name);
        }
        foreach ($cases->documents() as $case => $document) {
            $this->assertSame($cases->author->id, $document->created_by, $case);
        }

        $this->assertTrue($cases->viewer->role->sees_all_documents);
        $this->assertSame([$cases->invoiceType->id, $cases->contractType->id, $cases->excludedType->id, $cases->nearMissType->id], $cases->viewer->role->typeIds());
        foreach ([$cases->approver, $cases->outsider] as $user) {
            $this->assertFalse($user->role->sees_all_documents, $user->name);
            $this->assertSame([], $user->role->typeIds(), 'The approver sees a document only as a participant.');
        }
        $this->assertFalse($cases->author->role->sees_all_documents, 'The author sees the documents as their author, not through the role.');
    }

    public function test_the_two_attachment_document_has_two_active_texts_and_a_removed_attachment_with_a_stale_text(): void
    {
        $cases = $this->cases;

        $this->assertSame([$cases->invoiceFile->id, $cases->deliveryNoteFile->id], $cases->twoAttachments->activeFiles()->pluck('id')->all());
        $this->assertSame([$cases->removedFile->id, $cases->invoiceFile->id, $cases->deliveryNoteFile->id], $cases->twoAttachments->files()->orderBy('id')->pluck('id')->all());
        $this->assertTrue($cases->removedFile->isRemoved());
        $this->assertSame(['faktura-FV-2027-0315.pdf', 'dodaci-list-DL-0412.pdf'], $cases->twoAttachments->activeFiles()->pluck('original_name')->all());

        $invoice = $this->textOf($cases->invoiceFile);
        $delivery = $this->textOf($cases->deliveryNoteFile);
        $removed = $this->textOf($cases->removedFile);
        foreach ([$invoice, $delivery, $removed] as $text) {
            $this->assertSame(ExtractionStatus::Done, $text->status);
            $this->assertSame(ExtractionMethod::TextLayer, $text->method);
            $this->assertFalse($text->content_truncated);
        }
        $this->assertStringContainsString(DocumentAssistantCases::INVOICE_QUOTE, (string) $invoice->content);
        $this->assertStringContainsString(DocumentAssistantCases::DELIVERY_QUOTE, (string) $delivery->content);
        $this->assertStringContainsString(DocumentAssistantCases::REMOVED_QUOTE, (string) $removed->content, 'The removed attachment keeps a text a citation could match.');
        foreach ([$invoice, $delivery] as $text) {
            $this->assertStringNotContainsString(DocumentAssistantCases::REMOVED_QUOTE, (string) $text->content);
        }
        $this->assertStringNotContainsString(DocumentAssistantCases::DELIVERY_QUOTE, (string) $invoice->content);
        $this->assertStringNotContainsString(DocumentAssistantCases::INVOICE_QUOTE, (string) $delivery->content);
    }

    public function test_the_sentence_of_the_long_contract_lies_outside_what_a_limit_of_12000_characters_keeps(): void
    {
        $file = $this->cases->longContractFile;
        $this->assertSame([$file->id], $this->cases->longContract->activeFiles()->pluck('id')->all());

        $text = $this->textOf($file);
        $this->assertSame(ExtractionStatus::Done, $text->status);
        $this->assertSame(14, $text->pages);
        $this->assertFalse($text->content_truncated);
        $content = (string) $text->content;
        $length = mb_strlen($content);
        $this->assertGreaterThan(30000, $length);
        $this->assertLessThan(40000, $length);
        $this->assertStringNotContainsString("\n\n", $content, 'The text is stored as the extraction normalizes it.');

        $sentence = DocumentAssistantCases::TERMINATION_SENTENCE;
        $this->assertSame(1, mb_substr_count($content, $sentence));
        $position = (int) mb_strpos($content, $sentence);
        $this->assertGreaterThan(0.35, $position / $length, 'The sentence sits near the middle.');
        $this->assertLessThan(0.65, $position / $length, 'The sentence sits near the middle.');

        $head = (int) (DocumentAssistantCases::TEXT_LIMIT * DocumentAssistantCases::HEAD_SHARE);
        $tail = DocumentAssistantCases::TEXT_LIMIT - $head;
        $this->assertGreaterThanOrEqual($head, $position);
        $this->assertLessThanOrEqual($length - $tail, $position + mb_strlen($sentence));

        $folded = TextFolder::fold($content);
        $this->assertSame($length, mb_strlen($folded), 'Folding keeps the positions.');
        foreach (['vypovedni lhut', 'sedm mesic', 'vypoved'] as $word) {
            $found = self::positions($folded, $word);
            $this->assertNotSame([], $found, $word);
            foreach ($found as $at) {
                $this->assertGreaterThanOrEqual($head, $at, "$word must not be in the kept start");
                $this->assertLessThanOrEqual($length - $tail, $at + mb_strlen($word), "$word must not be in the kept end");
            }
        }
        $this->assertCount(1, self::positions($folded, 'sedm mesic'));
    }

    public function test_the_documents_without_a_finished_text(): void
    {
        $cases = $this->cases;

        $this->assertSame([$cases->unreadableFile->id], $cases->withoutText->activeFiles()->pluck('id')->all());
        $this->assertSame('nabidka-oprava-fasady.docx', $cases->unreadableFile->original_name);
        $unreadable = $this->textOf($cases->unreadableFile);
        $this->assertSame(ExtractionStatus::Done, $unreadable->status, 'The empty Word file is read by the real reader and has no text.');
        $this->assertSame(ExtractionMethod::Office, $unreadable->method);
        $this->assertNull($unreadable->error_code);
        $this->assertNull($unreadable->content);

        $this->assertSame([$cases->pendingFile->id], $cases->pendingText->activeFiles()->pluck('id')->all());
        $pending = $this->textOf($cases->pendingFile);
        $this->assertSame(ExtractionStatus::Pending, $pending->status);
        $this->assertSame(0, $pending->attempts);
        $this->assertNull($pending->content);
    }

    public function test_the_assistant_works_with_the_text_of_a_word_attachment_read_by_the_real_reader(): void
    {
        $cases = $this->cases;
        $temp = storage_path('framework/testing/assistant-office-'.getmypid());
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($temp));
        config(['contexico.modules.enabled' => true, 'contexico.modules.allow_private_network' => true, 'contexico.extraction.temp_dir' => $temp]);
        $this->documentAssistantModule();
        $this->fakeDocumentAssistant();
        Sanctum::actingAs($cases->author);
        $id = $this->postJson('/api/documents', $this->documentPayload($cases->contractType, $cases->department, ['name' => 'Rámcová smlouva o dodávkách do skladu', 'metadata' => ['contract_number' => 'RS-2027/044']]))->assertCreated()->json('data.id');
        $document = Document::query()->findOrFail((int) $id);
        $fileId = (int) $this->postFile($document, self::upload('package-text.docx', 'ramcova-smlouva.docx'))->assertCreated()->json('data.id');
        $this->runExtraction($fileId);
        $text = $this->textOf(DocumentFile::query()->findOrFail($fileId));
        $this->assertSame([ExtractionStatus::Done, ExtractionMethod::Office], [$text->status, $text->method]);

        $this->proposeSummary($cases->author, $document)->assertOk()->assertJsonPath('data.summary', 'Faktura za kancelářské potřeby k úhradě do 14. 4.');

        $files = $this->lastAssistantRequest()['files'];
        $this->assertSame([[$fileId, 'ramcova-smlouva.docx']], array_map(fn (array $file) => [$file['id'], $file['name']], $files));
        $this->assertStringContainsString('Česky: dodávka šafránovka pro sklad.', $files[0]['text']);
        $this->assertStringContainsString("IČO\t12345670", $files[0]['text'], 'The table of the Word file keeps its columns.');
        $this->assertStringNotContainsString('delquorin', $files[0]['text'], 'No deleted revision.');
        $this->assertStringNotContainsString('remarkova', $files[0]['text'], 'No comment.');

        $this->summaryProposalOfTheEmptyWordFile();
    }

    /**
     * The document whose only attachment is the empty Word file still has no readable text (SC-163).
     */
    private function summaryProposalOfTheEmptyWordFile(): void
    {
        $count = count($this->assistantSent);

        $this->proposeSummary($this->cases->author, $this->cases->withoutText)->assertStatus(422)->assertJsonPath('error.code', 'no_text');
        $this->assertCount($count, $this->assistantSent, 'Nothing is sent without a readable text.');
    }

    public function test_every_other_document_has_exactly_one_active_attachment_with_a_finished_text(): void
    {
        $cases = $this->cases;

        foreach (['inApproval' => $cases->inApproval, 'approved' => $cases->approved, 'excludedByDepartment' => $cases->excludedByDepartment, 'excludedByType' => $cases->excludedByType, 'nearMiss' => $cases->nearMiss, 'hidden' => $cases->hidden] as $case => $document) {
            $files = $document->activeFiles()->get();
            $this->assertCount(1, $files, $case);
            $file = $files->first();
            $this->assertInstanceOf(DocumentFile::class, $file);
            $text = $this->textOf($file);
            $this->assertSame(ExtractionStatus::Done, $text->status, $case);
            $this->assertNotSame('', (string) $text->content, $case);
        }
    }

    public function test_the_approval_states_come_from_submit_and_approve(): void
    {
        $cases = $this->cases;

        $this->assertSame(DocumentStatus::InApproval->value, $cases->inApproval->status);
        $running = ApprovalInstance::query()->where('document_id', $cases->inApproval->id)->sole();
        $this->assertSame(ApprovalInstanceStatus::InProgress, $running->status);
        $this->assertSame($cases->author->id, $running->submitted_by);
        $active = ApprovalStep::query()->where('approval_instance_id', $running->id)->sole();
        $this->assertSame(ApprovalStepStatus::Active, $active->status);
        $this->assertSame([$cases->approver->id], $active->approvers()->pluck('users.id')->all());
        $this->assertNull($active->decided_by);

        $this->assertSame(DocumentStatus::Approved->value, $cases->approved->status);
        $finished = ApprovalInstance::query()->where('document_id', $cases->approved->id)->sole();
        $this->assertSame(ApprovalInstanceStatus::Approved, $finished->status);
        $decided = ApprovalStep::query()->where('approval_instance_id', $finished->id)->sole();
        $this->assertSame(ApprovalStepStatus::Approved, $decided->status);
        $this->assertSame($cases->approver->id, $decided->decided_by);

        foreach (['twoAttachments', 'longContract', 'withoutText', 'pendingText', 'excludedByDepartment', 'excludedByType', 'nearMiss', 'hidden'] as $case) {
            $this->assertSame(DocumentStatus::Draft->value, $this->cases->documents()[$case]->status, $case);
        }
    }

    public function test_the_exclusion_settings_match_whole_entries_after_folding(): void
    {
        $cases = $this->cases;
        $departments = DocumentAssistantCases::EXCLUDE_DEPARTMENTS;
        $types = DocumentAssistantCases::EXCLUDE_TYPES;

        $this->assertSame($cases->excludedDepartment->id, $cases->excludedByDepartment->department_id);
        $this->assertSame($cases->excludedType->id, $cases->excludedByType->document_type_id);
        $this->assertSame($cases->nearMissDepartment->id, $cases->nearMiss->department_id);
        $this->assertSame($cases->nearMissType->id, $cases->nearMiss->document_type_id);

        $department = (string) $cases->excludedDepartment->name;
        $code = (string) $cases->excludedType->code;
        $this->assertNotSame($department, Str::ascii($department), 'The department name has diacritics.');
        $this->assertStringNotContainsString($department, $departments, 'The setting differs in case and spaces.');
        $this->assertStringNotContainsString($code, $types, 'The setting has the code in another case.');
        $this->assertTrue(str_starts_with(TextFolder::fold((string) $cases->nearMissDepartment->name), TextFolder::fold($department)), 'The near miss shares the start of the name.');
        $this->assertTrue(str_starts_with((string) $cases->nearMissType->code, $code), 'The near miss shares the start of the code.');

        $expected = [
            [$department, $departments, true],
            [(string) $cases->nearMissDepartment->name, $departments, false],
            [(string) $cases->department->name, $departments, false],
            [$code, $types, true],
            [(string) $cases->nearMissType->code, $types, false],
            [(string) $cases->contractType->code, $types, false],
            [(string) $cases->invoiceType->code, $types, false],
        ];
        foreach ($expected as [$value, $setting, $match]) {
            $this->assertSame($match, self::excluded($value, $setting), "core: $value");
            $this->assertSame($match, self::excludedByModule($value, $setting), "module: $value");
        }
    }

    public function test_the_hidden_document_is_outside_the_role_of_the_viewer(): void
    {
        $cases = $this->cases;

        $this->assertSame($cases->hiddenType->id, $cases->hidden->document_type_id);
        $this->assertFalse(app(DocumentAccess::class)->canView($cases->viewer, $cases->hidden));
        $this->assertTrue(app(DocumentAccess::class)->canView($cases->viewer, $cases->twoAttachments));
        $this->assertFalse(app(DocumentAccess::class)->allowsType($cases->viewer, $cases->hiddenType->id));
    }

    public function test_building_leaves_nobody_signed_in_and_restores_the_extraction(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
        $this->assertInstanceOf(ToolExtractor::class, $this->app->make(TextExtractor::class));
        $this->assertDirectoryDoesNotExist(storage_path('framework/testing/assistant-cases-'.getmypid()));
        $this->assertNotSame(storage_path('framework/testing/assistant-cases-'.getmypid()), config('contexico.extraction.temp_dir'));
        $this->assertCount(DocumentFile::query()->count(), Storage::disk('documents')->allFiles());
    }

    /**
     * Character positions of every occurrence of the needle.
     *
     * @return list<int>
     */
    private static function positions(string $haystack, string $needle): array
    {
        $found = [];
        $offset = 0;
        while (($at = mb_strpos($haystack, $needle, $offset)) !== false) {
            $found[] = $at;
            $offset = $at + 1;
        }

        return $found;
    }

    /**
     * The comparison of the brief (refinement 2): folded with TextFolder, spaces collapsed, the whole entry.
     */
    private static function excluded(string $value, string $setting): bool
    {
        return DocumentAssistantScope::listed($value, $setting);
    }

    /**
     * The same decision as the AI module makes it (Config::list and Processor::excluded).
     */
    private static function excludedByModule(string $value, string $setting): bool
    {
        $wanted = Folding::normalize($value);
        $entries = array_filter(array_map('trim', explode(',', $setting)), fn (string $entry) => $entry !== '');

        return $wanted !== '' && in_array($wanted, array_map(Folding::normalize(...), $entries), true);
    }
}
