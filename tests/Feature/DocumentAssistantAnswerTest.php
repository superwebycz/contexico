<?php

namespace Tests\Feature;

use App\Documents\DocumentAssistant;
use App\Documents\Summary;
use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsDocumentAssistantModule;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\FakesDocumentAssistant;
use Tests\TestCase;

/**
 * Milestone 25, part A4: the answer of the module is not trusted. A citation survives only when its attachment is one
 * whose text this request sent (an active attachment of this document) or the data block, and its quote is found in
 * the original full text compared folded with whitespace collapsed; the quote shown is cut from the original text. The
 * answer and the summary are cleaned like Summary::clean and cut; an answer without its required parts is
 * invalid_answer (502).
 */
class DocumentAssistantAnswerTest extends TestCase
{
    use BuildsDocumentAssistantModule, BuildsDocuments, BuildsFileTexts, FakesDocumentAssistant, RefreshDatabase;

    private const INVOICE = "FAKTURA č. FV-2027-0315\nDodavatel: Kancelářské potřeby Jasan s.r.o.\nSídlo odběratele: Łódź, ul. Piotrkowska 12, Straße 5\nCelkem k úhradě:   48 400 Kč\nSplatnost: 14. 4. 2027";

    private const DELIVERY = "DODACÍ LIST č. DL-0412\nZboží převzato bez výhrad.";

    private User $author;

    private Document $document;

    private DocumentFile $invoice;

    private DocumentFile $delivery;

    private DocumentFile $removed;

    private DocumentFile $foreign;

    private DocumentFile $unread;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        config(['contexico.modules.enabled' => true, 'contexico.modules.allow_private_network' => true, 'contexico.documents.document_assistant_per_minute' => 100]);
        $this->author = User::factory()->create();
        $this->document = $this->makeDocument($this->author);
        $this->document->forceFill(['name' => 'Faktura FV-2027-0315 za papír', 'department_id' => Department::factory()->create(['name' => 'Správa domů'])->id])->save();
        $this->invoice = $this->indexedFile($this->document, self::INVOICE, 'faktura.pdf');
        $this->delivery = $this->indexedFile($this->document, self::DELIVERY, 'dodaci-list.pdf');
        $this->removed = $this->indexedFile($this->document, 'Celkem k úhradě: 51 900 Kč', 'puvodni.pdf');
        $this->removed->forceFill(['removed_at' => now()])->save();
        $this->unread = $this->indexedFile($this->document, null, 'sken.pdf');
        $this->foreign = $this->indexedFile($this->makeDocument($this->author), 'Celkem k úhradě: 99 000 Kč', 'cizi.pdf');
        $this->documentAssistantModule();
        $this->fakeDocumentAssistant();
    }

    /**
     * The citations shown for an answer quoting these places.
     *
     * @param  list<mixed>  $citations
     * @return list<array<string, mixed>>
     */
    private function shown(array $citations, bool $found = true): array
    {
        $this->assistantReply = ['status' => 'ok', 'answer' => 'Odpověď.', 'found' => $found, 'citations' => $citations, 'complete' => true, 'leaves' => 'fake'];
        $citations = $this->askAbout($this->author, $this->document)->assertOk()->json('data.citations');
        $this->assertIsArray($citations);

        return array_values($citations);
    }

    public function test_a_citation_found_in_the_original_text_shows_the_original_text(): void
    {
        $this->assertSame([
            ['file_id' => $this->invoice->id, 'file_name' => 'faktura.pdf', 'quote' => 'Celkem k úhradě: 48 400 Kč'],
            ['file_id' => $this->invoice->id, 'file_name' => 'faktura.pdf', 'quote' => 'Łódź, ul. Piotrkowska 12, Straße 5'],
            ['file_id' => $this->delivery->id, 'file_name' => 'dodaci-list.pdf', 'quote' => 'Zboží převzato bez výhrad.'],
            ['file_id' => $this->invoice->id, 'file_name' => 'faktura.pdf', 'quote' => 'Jasan s.r.o. Sídlo odběratele'],
            ['file_id' => null, 'file_name' => null, 'quote' => 'Faktura FV-2027-0315 za papír'],
        ], $this->shown([
            ['file_id' => $this->invoice->id, 'quote' => 'celkem K UHRADE: 48 400 kc'],
            ['file_id' => $this->invoice->id, 'quote' => '  lodz,   ul. PIOTRKOWSKA 12, strase 5 '],
            ['file_id' => $this->delivery->id, 'quote' => "Zboží\u{2028}převzato\tbez výhrad."],
            ['file_id' => $this->invoice->id, 'quote' => 'jasan s.r.o. sidlo odberatele'],
            ['file_id' => null, 'quote' => 'faktura fv-2027-0315 za papir'],
        ]), 'Case, diacritics and whitespace do not matter; the text shown is the original one, its line breaks collapsed.');
    }

    public function test_a_citation_outside_the_sent_texts_of_this_document_is_dropped(): void
    {
        $this->assertSame([], $this->shown([
            ['file_id' => $this->invoice->id, 'quote' => 'Celkem k úhradě: 48 500 Kč'],
            ['file_id' => $this->delivery->id, 'quote' => 'Celkem k úhradě: 48 400 Kč'],
            ['file_id' => $this->removed->id, 'quote' => 'Celkem k úhradě: 51 900 Kč'],
            ['file_id' => $this->foreign->id, 'quote' => 'Celkem k úhradě: 99 000 Kč'],
            ['file_id' => $this->unread->id, 'quote' => 'Celkem k úhradě'],
        ]), 'Not in the text, from another attachment, from a removed one, from another document, from one without text.');
        $this->assertSame([], $this->shown([
            ['file_id' => null, 'quote' => 'Celkem k úhradě: 48 400 Kč'],
            ['file_id' => (string) $this->invoice->id, 'quote' => 'Celkem k úhradě: 48 400 Kč'],
            ['quote' => 'Celkem k úhradě: 48 400 Kč'],
            ['file_id' => $this->invoice->id, 'quote' => ['Celkem']],
            ['file_id' => $this->invoice->id],
        ]), 'The data block has no such text; an id as text, no id, a quote that is not text are dropped.');
        $this->assertSame([], $this->shown([
            ['file_id' => $this->invoice->id, 'quote' => 'Kč'],
            ['file_id' => $this->invoice->id, 'quote' => '   '],
            ['file_id' => $this->invoice->id, 'quote' => 'Celkem k úhradě: 48 400 Kč […] Splatnost'],
            'Celkem k úhradě: 48 400 Kč',
            ['file_id' => 0, 'quote' => 'Faktura FV-2027-0315 za papír'],
        ]), 'Too short, empty, across a cut, not an object, file 0.');
        $this->assertSame([], $this->shown([['file_id' => $this->removed->id, 'quote' => '51 900']]));
        $this->assistantReply = ['status' => 'ok', 'answer' => 'Odpověď.', 'found' => true, 'citations' => 'Celkem k úhradě', 'complete' => true, 'leaves' => 'fake'];
        $this->askAbout($this->author, $this->document)->assertOk()->assertJsonPath('data.citations', []);
        $this->assistantReply = ['status' => 'ok', 'answer' => 'Odpověď.', 'found' => true, 'complete' => true, 'leaves' => 'fake'];
        $this->askAbout($this->author, $this->document)->assertOk()->assertJsonPath('data.citations', []);
    }

    public function test_at_most_five_citations_of_the_first_five_once_each_and_at_most_300_characters(): void
    {
        $long = 'X'.str_repeat('Ujednání o předání díla a o záruce za jakost. ', 12);
        $file = $this->indexedFile($this->document, $long, 'smlouva.pdf');
        $valid = ['file_id' => $this->invoice->id, 'quote' => 'Celkem k úhradě: 48 400 Kč'];

        $shown = $this->shown([$valid, $valid, ['file_id' => $file->id, 'quote' => $long], ['file_id' => $this->invoice->id, 'quote' => 'neexistující věta'], ['file_id' => $this->delivery->id, 'quote' => 'Zboží převzato'], ['file_id' => $this->delivery->id, 'quote' => 'DODACÍ LIST']]);
        $this->assertSame([
            ['file_id' => $this->invoice->id, 'file_name' => 'faktura.pdf', 'quote' => 'Celkem k úhradě: 48 400 Kč'],
            ['file_id' => $file->id, 'file_name' => 'smlouva.pdf', 'quote' => mb_substr(trim($long), 0, DocumentAssistant::MAX_QUOTE)],
            ['file_id' => $this->delivery->id, 'file_name' => 'dodaci-list.pdf', 'quote' => 'Zboží převzato'],
        ], $shown, 'The same place once, the long quote cut to 300 characters, the sixth citation is not looked at.');
        $this->assertSame(300, mb_strlen($shown[1]['quote']));
        $this->assertSame([5, 300, 2000, 3], [DocumentAssistant::MAX_CITATIONS, DocumentAssistant::MAX_QUOTE, DocumentAssistant::MAX_ANSWER, DocumentAssistant::MIN_QUOTE]);
    }

    public function test_the_quote_is_cut_from_the_original_text_after_characters_of_other_lengths(): void
    {
        $text = str_repeat('Řeřicha ß Łódź Ærø 東京 🐎 ', 40)."\nČlánek 4.2: Výpovědní lhůta činí sedm měsíců.\nKonec.";
        $file = $this->indexedFile($this->document, $text, 'smlouva.pdf');

        $this->assertSame([
            ['file_id' => $file->id, 'file_name' => 'smlouva.pdf', 'quote' => 'Článek 4.2: Výpovědní lhůta činí sedm měsíců.'],
            ['file_id' => $file->id, 'file_name' => 'smlouva.pdf', 'quote' => 'Łódź Ærø 東京 🐎 Řeřicha'],
        ], $this->shown([
            ['file_id' => $file->id, 'quote' => 'clanek 4.2: vypovedni lhuta cini sedm mesicu.'],
            ['file_id' => $file->id, 'quote' => 'LODZ ærø 東京 🐎 RERICHA'],
        ]));
    }

    public function test_the_answer_is_cleaned_and_cut_and_says_whether_everything_was_seen(): void
    {
        $this->unread->forceFill(['removed_at' => now()])->save();
        $this->assistantReply = ['status' => 'ok', 'answer' => "<b>K úhradě</b> je\n\n48 400 Kč.\u{202E}<script>alert(1)</script>", 'found' => true, 'citations' => [], 'complete' => true, 'leaves' => 'local'];
        $this->askAbout($this->author, $this->document)->assertOk()
            ->assertExactJson(['data' => ['answer' => 'K úhradě je 48 400 Kč. alert(1)', 'found' => true, 'complete' => true, 'leaves' => 'local', 'citations' => []]]);

        $this->assistantReply = ['status' => 'ok', 'answer' => str_repeat('a', 2500), 'found' => true, 'citations' => [], 'complete' => false, 'leaves' => 'remote'];
        $data = $this->askAbout($this->author, $this->document)->assertOk()->json('data');
        $this->assertSame([2000, false, 'remote'], [mb_strlen($data['answer']), $data['complete'], $data['leaves']], 'The module cut the text further.');

        $this->assistantReply = ['status' => 'ok', 'answer' => '', 'found' => false, 'citations' => [], 'complete' => true, 'leaves' => 'fake'];
        $this->askAbout($this->author, $this->document)->assertOk()->assertJsonPath('data.found', false)->assertJsonPath('data.answer', '');

        $long = $this->makeDocument($this->author);
        $this->indexedFile($long, str_repeat('Dlouhý text smlouvy. ', 2000), 'dlouha.pdf');
        $this->assistantReply = null;
        $this->askAbout($this->author, $long)->assertOk()->assertJsonPath('data.complete', false);
        $this->assertFalse($this->lastAssistantRequest()['complete'], 'The core cut the text: never complete, whatever the module says.');
    }

    public function test_a_text_the_extraction_stored_only_in_part_is_never_complete_whatever_the_module_says(): void
    {
        $this->textOf($this->delivery)->forceFill(['content_truncated' => true, 'method' => 'ocr', 'pages' => 50])->save();

        $this->assistantReply = ['status' => 'ok', 'answer' => '', 'found' => false, 'citations' => [], 'complete' => true, 'leaves' => 'fake'];
        $this->askAbout($this->author, $this->document, ['question' => 'Co je na straně 70?'])->assertOk()
            ->assertExactJson(['data' => ['answer' => '', 'found' => false, 'complete' => false, 'leaves' => 'fake', 'citations' => []]]);
        $this->assertFalse($this->lastAssistantRequest()['complete']);
        $this->assertSame([self::INVOICE, self::DELIVERY], array_column($this->lastAssistantRequest()['files'], 'text'), 'The core cut nothing.');

        $this->assistantReply = null;
        $this->proposeSummary($this->author, $this->document)->assertOk()->assertJsonPath('data.complete', false);
        $this->assertFalse($this->lastAssistantRequest()['complete']);

        $this->assertSame([false, false], AuditEvent::query()->where('event', AuditEventType::DocumentAssistantUsed->value)->orderBy('id')->get()
            ->map(fn (AuditEvent $event) => $event->context['complete'] ?? null)->all(), 'The audit says the module did not get everything.');
    }

    public function test_an_attachment_without_text_makes_an_answer_that_was_not_found_incomplete(): void
    {
        $this->assistantReply = ['status' => 'ok', 'answer' => 'V části dokladu, kterou AI viděla, to není.', 'found' => false, 'citations' => [], 'complete' => true, 'leaves' => 'fake'];
        $this->askAbout($this->author, $this->document, ['question' => 'Jaká je výpovědní lhůta?'])->assertOk()
            ->assertExactJson(['data' => ['answer' => 'V části dokladu, kterou AI viděla, to není.', 'found' => false, 'complete' => false, 'leaves' => 'fake', 'citations' => []]]);
        $this->assertFalse($this->lastAssistantRequest()['complete'], 'The module learns that sken.pdf was not read.');
        $this->assertSame([self::INVOICE, self::DELIVERY], array_column($this->lastAssistantRequest()['files'], 'text'));

        $this->assistantReply = null;
        $this->proposeSummary($this->author, $this->document)->assertOk()->assertJsonPath('data.complete', false);

        $this->unread->forceFill(['removed_at' => now()])->save();
        $this->askAbout($this->author, $this->document)->assertOk()->assertJsonPath('data.complete', true);
    }

    public function test_comparison_signs_in_the_answer_and_the_summary_are_not_taken_for_tags(): void
    {
        $this->unread->forceFill(['removed_at' => now()])->save();
        $answer = 'Smluvní pokuta činí <5 % a >3 % z ceny. Lhůta je <30 dnů nebo >60 dnů. Pokuta <1000 Kč za den a 5 % při prodlení, a<b, x <= 2.';
        $this->assistantReply = ['status' => 'ok', 'answer' => "<p>$answer</p><!-- poznámka --><br/>", 'found' => true, 'citations' => [], 'complete' => true, 'leaves' => 'fake'];
        $this->askAbout($this->author, $this->document)->assertOk()->assertJsonPath('data.answer', $answer);

        $this->assistantReply = ['status' => 'ok', 'summary' => '<b>Smlouva</b> se smluvní pokutou <5 % a lhůtou >30 dnů.', 'complete' => true, 'leaves' => 'fake'];
        $this->proposeSummary($this->author, $this->document)->assertOk()->assertJsonPath('data.summary', 'Smlouva se smluvní pokutou <5 % a lhůtou >30 dnů.');
        $module = (string) file_get_contents(base_path('modules/ai-suggest/src/Suggestion/Validator.php'));
        $this->assertStringContainsString("public const TAGS = '".Summary::TAGS."';", $module, 'The AI module takes the same for a tag.');
    }

    public function test_the_summary_is_cleaned_like_a_summary_of_a_module(): void
    {
        $this->unread->forceFill(['removed_at' => now()])->save();
        $this->assistantReply = ['status' => 'ok', 'summary' => '<p>Faktura   za papír.</p>'.str_repeat(' Další věta souhrnu.', 50), 'complete' => true, 'leaves' => 'cloud'];
        $data = $this->proposeSummary($this->author, $this->document)->assertOk()->json('data');
        $this->assertSame(['summary', 'complete', 'leaves'], array_keys($data));
        $this->assertSame(600, mb_strlen($data['summary']));
        $this->assertStringStartsWith('Faktura za papír. Další věta souhrnu.', $data['summary']);
        $this->assertSame([true, 'cloud'], [$data['complete'], $data['leaves']]);
    }

    public function test_an_answer_without_its_parts_is_invalid_and_shows_nothing_of_it(): void
    {
        $ok = ['status' => 'ok', 'answer' => 'KANAREK odpověď', 'found' => true, 'citations' => [], 'complete' => true, 'leaves' => 'fake'];
        $summary = ['status' => 'ok', 'summary' => 'KANAREK souhrn', 'complete' => true, 'leaves' => 'fake'];
        $invalid = ['error' => ['code' => 'invalid_answer', 'message' => 'AI modul vrátil odpověď, které Contexico nerozumí.']];

        foreach ([
            'no answer' => [array_diff_key($ok, ['answer' => 0]), 'question'],
            'answer not text' => [[...$ok, 'answer' => ['KANAREK']], 'question'],
            'empty answer that was found' => [[...$ok, 'answer' => '<b> </b>'], 'question'],
            'found not a boolean' => [[...$ok, 'found' => 'yes'], 'question'],
            'no found' => [array_diff_key($ok, ['found' => 0]), 'question'],
            'complete not a boolean' => [[...$ok, 'complete' => 1], 'question'],
            'unknown leaves' => [[...$ok, 'leaves' => 'moon'], 'question'],
            'no leaves' => [array_diff_key($ok, ['leaves' => 0]), 'question'],
            'a summary for a question' => [$summary, 'question'],
            'no summary' => [array_diff_key($summary, ['summary' => 0]), 'summary'],
            'empty summary' => [[...$summary, 'summary' => " \u{0007} "], 'summary'],
            'summary not text' => [[...$summary, 'summary' => ['KANAREK']], 'summary'],
            'an answer for a summary' => [$ok, 'summary'],
            'no complete in a summary' => [array_diff_key($summary, ['complete' => 0]), 'summary'],
        ] as $case => [$reply, $task]) {
            $this->assistantReply = $reply;
            $response = $task === 'summary' ? $this->proposeSummary($this->author, $this->document) : $this->askAbout($this->author, $this->document);
            $response->assertStatus(502)->assertExactJson($invalid);
            $this->assertStringNotContainsString('KANAREK', (string) $response->getContent(), $case);
        }
    }
}
