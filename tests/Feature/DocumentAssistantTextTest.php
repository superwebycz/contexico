<?php

namespace Tests\Feature;

use App\Documents\DocumentAssistantPayload;
use App\Documents\DocumentAssistantText;
use App\Enums\ExtractionStatus;
use App\Models\Counterparty;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\User;
use App\Settings\Locales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\TestCase;

/**
 * Milestone 25, part A2: what the document assistant sends about one document — the data block in the language of the
 * user, the finished texts of the active attachments by id, the character limit of the module, the share of each
 * attachment for a summary, the chunks that best match a question, the cap of the encoded body with multibyte text, and
 * whether the module gets everything.
 */
class DocumentAssistantTextTest extends TestCase
{
    use BuildsCounterparties, BuildsDocuments, BuildsFileTexts, RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        App::setLocale('cs');
        $this->author = User::factory()->create(['name' => 'Autorka']);
    }

    /**
     * @param  'summary'|'question'  $task
     * @param  list<array{question: string, answer: string}>  $history
     * @param  array<string, mixed>  $envelope
     */
    private function compose(Document $document, string $task = DocumentAssistantText::QUESTION, int $limit = DocumentAssistantText::DEFAULT_LIMIT, string $question = '', array $history = [], array $envelope = [], int $maxBytes = DocumentAssistantText::MAX_BODY_BYTES): DocumentAssistantPayload
    {
        return app(DocumentAssistantText::class)->compose($this->author, $document->fresh() ?? $document, $task, $limit, $question, $history, $envelope, $maxBytes);
    }

    /**
     * Lines of Czech text, each ending with a full stop; about $chars characters.
     */
    private static function lines(string $topic, int $chars): string
    {
        $lines = [];
        $length = 0;
        for ($n = 1; $length < $chars; $n++) {
            $line = sprintf('Řádek %s %d: zhotovitel provede práce na objektu podle harmonogramu, žluťoučký kůň úpěl ďábelské ódy.', $topic, $n);
            $lines[] = $line;
            $length += mb_strlen($line) + 1;
        }

        return mb_substr(implode("\n", $lines), 0, $chars);
    }

    /**
     * A draft of the author with one finished text per given text, attachments in the given order.
     */
    private function documentWith(string ...$texts): Document
    {
        $document = $this->makeDocument($this->author);
        foreach (array_values($texts) as $index => $text) {
            $this->indexedFile($document, $text, 'priloha-'.($index + 1).'.pdf');
        }

        return $document;
    }

    /**
     * @return list<array{id: int, name: string, text: string}>
     */
    private static function files(DocumentAssistantPayload $payload): array
    {
        $files = $payload->body['files'];
        self::assertIsArray($files);

        return array_values($files);
    }

    private static function encodedSize(DocumentAssistantPayload $payload): int
    {
        return strlen((string) json_encode($payload->body, DocumentAssistantText::JSON_FLAGS));
    }

    /**
     * The parts of a selected text between the gaps are pieces of the original in their order, never overlapping.
     */
    private function assertPiecesOf(string $original, string $selected): void
    {
        $offset = 0;
        foreach (explode(DocumentAssistantText::GAP, $selected) as $part) {
            if ($part === '') {
                continue;
            }
            $at = strpos($original, $part, $offset);
            $this->assertNotFalse($at, 'A part is a piece of the original after the previous part.');
            $offset = $at + strlen($part);
        }
    }

    public function test_the_data_block_describes_the_document_in_the_language_of_the_user(): void
    {
        $this->ours();
        $type = $this->makeType();
        $type->forceFill(['name' => 'Faktura přijatá', 'code' => 'faktura_prijata', 'counterparties' => true])->save();
        $department = Department::factory()->create(['name' => 'Účtárna']);
        $store = Department::factory()->create(['name' => 'Sklad Brno']);
        $approver = User::factory()->create(['name' => 'Jana Nováková']);
        $document = Document::factory()->ownedBy($this->author)->create(['document_type_id' => $type->id, 'type_version' => $type->version, 'department_id' => $department->id,
            'name' => 'Faktura FV-2027-0315', 'summary' => 'Dodávka kancelářského papíru.', 'metadata' => [
                'invoice_number' => 'FV-2027-0315', 'quantity' => 1250.5, 'due_date' => '2027-04-14', 'amount_total' => ['value' => 48400.5, 'currency' => 'CZK'],
                'payment_method' => 'transfer', 'cost_department' => $store->id, 'approver' => $approver->id,
            ]]);
        $document->forceFill(['created_at' => '2027-03-31 10:00:00'])->save();
        $partner = $this->counterpartyOn($document, 'company 12345678');
        $this->indexedFile($document, 'Celkem k úhradě: 48 400 Kč', 'faktura.pdf');

        $this->assertStringEndsWith("\nObchodní partneři: 12345678\nShrnutí: Dodávka kancelářského papíru.", $this->compose($document)->data, 'An unnamed partner by its identifier.');
        Counterparty::query()->whereKey($partner)->update(['name' => 'Kancelářské potřeby Jasan s.r.o.']);

        $czech = implode("\n", ['Název: Faktura FV-2027-0315', 'Typ dokumentu: Faktura přijatá', 'Oddělení: Účtárna', 'Stav: Koncept', 'Vytvořeno: 31. 3. 2027',
            'Číslo faktury: FV-2027-0315', 'Množství: 1250,5', 'Datum splatnosti: 14. 4. 2027', 'Částka celkem: 48 400,50 CZK', 'Způsob úhrady: transfer',
            'Nákladové oddělení: Sklad Brno', 'Schvalovatel: Jana Nováková', 'Obchodní partneři: Kancelářské potřeby Jasan s.r.o.']);
        $question = $this->compose($document, question: 'Kolik je k úhradě?');
        $this->assertSame($czech."\nShrnutí: Dodávka kancelářského papíru.", $question->data);
        $this->assertSame(['department' => 'Účtárna', 'type_code' => 'faktura_prijata', 'data' => $question->data], $question->body['document']);
        $this->assertSame('cs', $question->body['locale']);
        $this->assertTrue($question->complete);
        $this->assertSame($czech, $this->compose($document, DocumentAssistantText::SUMMARY)->data, 'The saved summary only goes with a question.');

        App::setLocale('en');
        $english = $this->compose($document, question: 'How much is due?');
        $this->assertSame(implode("\n", ['Name: Faktura FV-2027-0315', 'Document type: Faktura přijatá', 'Department: Účtárna', 'Status: Draft', 'Created: 3/31/2027',
            'Číslo faktury: FV-2027-0315', 'Množství: 1250.5', 'Datum splatnosti: 4/14/2027', 'Částka celkem: 48,400.50 CZK', 'Způsob úhrady: transfer',
            'Nákladové oddělení: Sklad Brno', 'Schvalovatel: Jana Nováková', 'Business partners: Kancelářské potřeby Jasan s.r.o.', 'Summary: Dodávka kancelářského papíru.']), $english->data);
        $this->assertSame('en', $english->body['locale']);
    }

    public function test_values_are_cleaned_cut_to_300_characters_and_empty_ones_left_out(): void
    {
        $type = $this->makeType();
        $long = str_repeat('Ř', 280).' '.str_repeat('x', 40);
        $document = $this->makeDocument($this->author, $type, ['invoice_number' => "FV\u{2028}2027\x07\t0315\u{202E}\n  konec", 'quantity' => 7, 'due_date' => null, 'payment_method' => '',
            'cost_department' => 999999, 'approver' => 999998]);
        $this->indexedFile($document, 'Text', 'a.pdf');

        $payload = $this->compose($document, DocumentAssistantText::SUMMARY);
        $this->assertStringContainsString("\nČíslo faktury: FV 2027 0315 konec\nMnožství: 7\nNákladové oddělení: odstraněný záznam\nSchvalovatel: odstraněný záznam", $payload->data);
        $this->assertStringNotContainsString('Datum splatnosti', $payload->data);
        $this->assertStringNotContainsString('Způsob úhrady', $payload->data);
        $this->assertTrue($payload->complete);

        $document->forceFill(['metadata' => ['invoice_number' => $long]])->save();
        $payload = $this->compose($document, DocumentAssistantText::SUMMARY);
        $this->assertStringEndsWith("\nČíslo faktury: ".mb_substr($long, 0, DocumentAssistantText::VALUE_MAX_CHARS), $payload->data);
        $this->assertFalse($payload->complete, 'A value was cut.');
    }

    public function test_the_data_block_stays_within_32_kb_and_half_the_limit(): void
    {
        $fields = array_map(fn (int $n) => ['key' => 'pole_'.$n, 'name' => 'Pole '.$n, 'data_type' => 'text', 'required' => false, 'options' => null], range(1, 120));
        $type = $this->makeType($fields);
        $document = $this->makeDocument($this->author, $type, array_combine(array_column($fields, 'key'), array_fill(0, 120, str_repeat('文', 300))));
        $this->indexedFile($document, self::lines('a', 5000), 'a.pdf');

        $wide = $this->compose($document, DocumentAssistantText::SUMMARY, DocumentAssistantText::MAX_LIMIT);
        $bytes = strlen((string) json_encode($wide->data, DocumentAssistantText::JSON_FLAGS));
        $this->assertLessThanOrEqual(DocumentAssistantText::DATA_MAX_BYTES, $bytes);
        $this->assertGreaterThan(DocumentAssistantText::DATA_MAX_BYTES - 3, $bytes, 'The block is filled up to the last character that fits.');
        $this->assertStringStartsWith("Název: {$document->name}\n", $wide->data);
        $this->assertFalse($wide->complete);
        $this->assertSame(self::lines('a', 5000), self::files($wide)[0]['text'], 'The text still gets the rest of the limit.');

        $narrow = $this->compose($document, DocumentAssistantText::SUMMARY, DocumentAssistantText::MIN_LIMIT);
        $this->assertSame(DocumentAssistantText::MIN_LIMIT / 2, mb_strlen($narrow->data));
        $this->assertSame(DocumentAssistantText::MIN_LIMIT, $narrow->sentChars, 'The texts get the other half.');
        $this->assertSame(mb_substr($wide->data, 0, 1000), $narrow->data);
        $this->assertFalse($narrow->complete);
    }

    public function test_only_finished_texts_of_active_attachments_go_by_id(): void
    {
        $document = $this->makeDocument($this->author);
        $first = $this->indexedFile($document, 'Text první přílohy', 'prvni.pdf');
        $pending = $this->indexedFile($document, null, 'ceka.pdf', ExtractionStatus::Pending);
        $processing = $this->indexedFile($document, null, 'zpracovava.pdf', ExtractionStatus::Processing);
        $failed = $this->indexedFile($document, null, 'selhala.pdf', ExtractionStatus::Failed);
        $skipped = $this->indexedFile($document, null, 'preskocena.docx', ExtractionStatus::Skipped);
        $empty = $this->indexedFile($document, null, 'prazdna.pdf');
        $removed = $this->indexedFile($document, 'Text odebrané přílohy', 'odebrana.pdf');
        $removed->forceFill(['removed_at' => now()])->save();
        $last = $this->indexedFile($document, 'Text poslední přílohy', 'posledni.pdf');
        $this->indexedFile($this->makeDocument($this->author), 'Text cizího dokladu', 'cizi.pdf');
        $noFile = $this->makeDocument($this->author);

        foreach ([DocumentAssistantText::SUMMARY, DocumentAssistantText::QUESTION] as $task) {
            $payload = $this->compose($document, $task, question: $task === DocumentAssistantText::QUESTION ? 'Co je v přílohách?' : '');
            $this->assertSame([['id' => $first->id, 'name' => 'prvni.pdf', 'text' => 'Text první přílohy'], ['id' => $last->id, 'name' => 'posledni.pdf', 'text' => 'Text poslední přílohy']], self::files($payload), $task);
            $this->assertSame([$first->id, $last->id], $payload->fileIds());
            $this->assertTrue($payload->hasText());
            $this->assertSame('Text první přílohy', $payload->original($first->id));
            $this->assertSame('posledni.pdf', $payload->fileName($last->id));
            foreach ([$pending, $processing, $failed, $skipped, $empty, $removed] as $file) {
                $this->assertNull($payload->original($file->id));
                $this->assertNull($payload->fileName($file->id));
            }
            $this->assertFalse($payload->complete, "$task: the active attachments without a finished text were not read");
            $this->assertSame(mb_strlen($payload->data) + mb_strlen('Text první přílohy') + mb_strlen('Text poslední přílohy'), $payload->sentChars);
        }

        $without = $this->compose($noFile, DocumentAssistantText::QUESTION, question: 'Co je v dokladu?');
        $this->assertSame([], self::files($without));
        $this->assertFalse($without->hasText());
        $this->assertTrue($without->complete, 'Nothing was cut; there is just no text.');
        $this->assertSame(mb_strlen($without->data), $without->sentChars);
    }

    public function test_a_text_the_extraction_stored_only_in_part_makes_the_request_incomplete(): void
    {
        $document = $this->makeDocument($this->author);
        $this->indexedFile($document, 'Text první přílohy', 'prvni.pdf');
        $scan = $this->indexedFile($document, 'Strany 1 až 50 naskenované smlouvy.', 'sken-80-stran.pdf');
        $this->textOf($scan)->forceFill(['content_truncated' => true, 'method' => 'ocr', 'pages' => 50])->save();
        $whole = $this->makeDocument($this->author);
        $this->indexedFile($whole, 'Text první přílohy', 'prvni.pdf');
        $removed = $this->indexedFile($whole, 'Strany 1 až 50 odebrané přílohy.', 'odebrana.pdf');
        $this->textOf($removed)->forceFill(['content_truncated' => true])->save();
        $removed->forceFill(['removed_at' => now()])->save();

        foreach ([DocumentAssistantText::SUMMARY, DocumentAssistantText::QUESTION] as $task) {
            $question = $task === DocumentAssistantText::QUESTION ? 'Co je na straně 70?' : '';
            $payload = $this->compose($document, $task, DocumentAssistantText::MAX_LIMIT, $question);
            $this->assertSame(['Text první přílohy', 'Strany 1 až 50 naskenované smlouvy.'], array_column(self::files($payload), 'text'), "$task: the core cut nothing");
            $this->assertFalse($payload->complete, "$task: the stored text lacks the pages after the limit of the extraction");
            $this->assertFalse($payload->body['complete'], $task);

            $other = $this->compose($whole, $task, DocumentAssistantText::MAX_LIMIT, $question);
            $this->assertSame(['Text první přílohy'], array_column(self::files($other), 'text'), $task);
            $this->assertTrue($other->complete, "$task: a removed attachment is not sent, its text does not count");
        }
    }

    public function test_an_active_attachment_without_a_usable_text_makes_the_request_incomplete(): void
    {
        foreach ([ExtractionStatus::Pending, ExtractionStatus::Processing, ExtractionStatus::Failed, ExtractionStatus::Skipped, ExtractionStatus::Done] as $status) {
            $document = $this->makeDocument($this->author);
            $this->indexedFile($document, 'Průvodní dopis ke smlouvě o dílo.', 'dopis.pdf');
            $this->indexedFile($document, $status === ExtractionStatus::Done ? '' : null, 'smlouva.docx', $status);
            foreach ([DocumentAssistantText::SUMMARY, DocumentAssistantText::QUESTION] as $task) {
                $payload = $this->compose($document, $task, DocumentAssistantText::MAX_LIMIT, $task === DocumentAssistantText::QUESTION ? 'Jaká je výpovědní lhůta?' : '');
                $this->assertSame(['Průvodní dopis ke smlouvě o dílo.'], array_column(self::files($payload), 'text'), "{$status->value} $task");
                $this->assertFalse($payload->complete, "{$status->value} $task: the AI does not see the other attachment");
                $this->assertFalse($payload->body['complete'], "{$status->value} $task");
            }
        }

        $unread = $this->makeDocument($this->author);
        $this->indexedFile($unread, null, 'sken.pdf', ExtractionStatus::Skipped);
        $this->assertFalse($this->compose($unread, question: 'Co je v příloze?')->complete, 'A question goes with the data alone and says the attachments were not seen.');

        $removed = $this->makeDocument($this->author);
        $this->indexedFile($removed, 'Průvodní dopis ke smlouvě o dílo.', 'dopis.pdf');
        $this->indexedFile($removed, null, 'odebrana.docx', ExtractionStatus::Skipped)->forceFill(['removed_at' => now()])->save();
        $this->assertTrue($this->compose($removed, question: 'Jaká je výpovědní lhůta?')->complete, 'A removed attachment does not count.');
        $this->assertTrue($this->compose($this->makeDocument($this->author), question: 'Co je v dokladu?')->complete, 'A document without attachments has nothing more to read.');
    }

    public function test_at_most_the_files_the_module_accepts_go_and_the_others_make_the_request_incomplete(): void
    {
        $document = $this->documentWith(...array_map(fn (int $n) => "Text přílohy číslo $n.", range(1, 101)));
        $ids = array_values(array_map('intval', DocumentFile::query()->where('document_id', $document->id)->orderBy('id')->pluck('id')->all()));

        foreach ([DocumentAssistantText::SUMMARY, DocumentAssistantText::QUESTION] as $task) {
            $payload = $this->compose($document, $task, DocumentAssistantText::MAX_LIMIT, $task === DocumentAssistantText::QUESTION ? 'Co je v přílohách?' : '');
            $this->assertSame(array_slice($ids, 0, 100), array_column(self::files($payload), 'id'), "$task: the first attachments by id");
            $this->assertNull($payload->original($ids[100]), $task);
            $this->assertFalse($payload->complete, "$task: the last attachment was left out");
        }

        $this->assertTrue($this->compose($this->documentWith(...array_map(fn (int $n) => "Text přílohy číslo $n.", range(1, 100))), question: 'Co je v přílohách?')->complete);
        $module = (string) file_get_contents(base_path('modules/ai-suggest/src/Settings/DocumentAssistant.php'));
        $bound = preg_match('/public const MAX_FILES = (\d+);/', $module, $found) === 1 ? (int) $found[1] : null;
        $this->assertSame([100, 100], [DocumentAssistantText::MAX_FILES, $bound], 'The core sends at most as many files as the AI module accepts.');
    }

    public function test_a_question_finds_the_clause_numbers_short_numbers_and_dates_it_names(): void
    {
        $line = "Zhotovitel provede práce podle bodů smlouvy, každý článek upravuje splatnost a předání díla, žluťoučký kůň úpěl ďábelské ódy.\n";
        $questions = [
            'Vysvětli mi bod 6.2' => ['Vysvětli mi bod', '6.2 Objednatel smí odstoupit od smlouvy při prodlení zhotovitele.', 'Ustanovení 16.2, 1.6.2 a 6.25 popisují převzetí.'],
            'Co říká článek 12?' => ['Co říká článek?', 'Článek 12 Strany zachovají mlčenlivost o obchodních tajemstvích.', 'Ustanovení 112 a 1.12 platí do 120 dnů.'],
            'Co upravuje §5?' => ['Co upravuje?', '§ 5 Zhotovitel odpovídá za vady díla po dobu záruky.', 'Ustanovení § 55 a § 15 platí 5 dnů.'],
            'Kdy je splatnost 15. 3. 2026?' => ['Kdy je splatnost?', 'Poslední splátka je splatná 15. března 2026.', 'Předchozí splátka byla splatná 15. 3. 2025.'],
        ];
        $section = fn (int $part): string => implode('', array_map(fn (array $texts) => $texts[$part]."\n".str_repeat($line, 16), $questions));
        $text = str_repeat($line, 24).$section(2).$section(1);
        $document = $this->documentWith($text);
        $alike = $this->documentWith(str_repeat($line, 24).$section(2));

        foreach ($questions as $question => [$without, $target, $decoy]) {
            foreach (['question' => [$question, []], 'history' => ['A co z toho plyne?', [['question' => $question, 'answer' => 'Nevím.']]]] as $case => [$asked, $history]) {
                $payload = $this->compose($document, limit: 3000, question: $asked, history: $history);
                $sent = self::files($payload)[0]['text'];
                $this->assertStringContainsString($target, $sent, "$question ($case)");
                $this->assertPiecesOf($text, $sent);
                $this->assertLessThanOrEqual(3000, $payload->sentChars);
            }

            $plain = self::files($this->compose($alike, limit: 3000, question: $without))[0]['text'];
            $this->assertStringNotContainsString($decoy, $plain, $without);
            $this->assertSame($plain, self::files($this->compose($alike, limit: 3000, question: $question))[0]['text'], "$question: a number that only looks alike changes nothing");
        }
    }

    public function test_the_limit_is_the_stored_value_within_its_bounds(): void
    {
        foreach ([
            [12000, 12000], [2000, 2000], [1999, 2000], [1, 2000], [100000, 100000], [100001, 100000], [PHP_INT_MAX, 100000],
            [0, 12000], [-5, 12000], ['15000', 15000], [' 5000 ', 5000], ['-5000', 12000], ['5e3', 12000], ['12 000', 12000], ['hodně', 12000],
            [15000.0, 12000], [15000.5, 12000], [null, 12000], [true, 12000], [false, 12000], [[15000], 12000], ['', 12000],
        ] as [$stored, $limit]) {
            $this->assertSame($limit, DocumentAssistantText::limit($stored), var_export($stored, true));
        }
    }

    public function test_the_bounds_of_the_limit_are_the_bounds_of_the_ai_module_and_of_its_field_without_a_default(): void
    {
        $bounds = [DocumentAssistantText::MIN_LIMIT, DocumentAssistantText::MAX_LIMIT];

        $config = (string) file_get_contents(base_path('modules/ai-suggest/src/Config/Config.php'));
        $module = array_map(fn (string $name) => preg_match('/public const '.$name.' = (\d+);/', $config, $found) === 1 ? (int) $found[1] : null, ['INPUT_CHARS_MIN', 'INPUT_CHARS_MAX']);
        $this->assertSame($bounds, $module, 'The AI module keeps a value for the Inbox within the bounds of the core.');

        $manifest = json_decode((string) file_get_contents(base_path('modules/ai-suggest/manifest.json')), true);
        $this->assertIsArray($manifest);
        $field = array_column((array) ($manifest['settings'] ?? []), null, 'key')['max_input_chars'] ?? null;
        $this->assertIsArray($field, 'The AI module has the field for the characters of text.');
        $this->assertSame(['number', ...$bounds], [$field['type'] ?? null, $field['min'] ?? null, $field['max'] ?? null], 'Administration refuses a changed value outside the bounds of the core.');
        $this->assertArrayNotHasKey('default', $field, 'An empty field means the default of the connector, and the default of the core for AI in the document detail.');

        foreach (['help' => ['cs', 'AI u dokladu'], 'help_en' => ['en', 'AI in the document detail']] as $key => [$locale, $name]) {
            $this->assertStringContainsString($name.' '.number_format(DocumentAssistantText::DEFAULT_LIMIT, 0, '', Locales::format('thousands', $locale)), (string) ($field[$key] ?? ''), $key);
        }
    }

    public function test_a_summary_shares_the_limit_and_keeps_the_start_and_end_of_a_longer_text(): void
    {
        $short = self::lines('kratka', 800);
        $long = self::lines('dlouha', 20000);
        $longer = self::lines('delsi', 30000);
        $document = $this->documentWith($short, $long, $longer);

        $payload = $this->compose($document, DocumentAssistantText::SUMMARY);
        $files = self::files($payload);
        $this->assertCount(3, $files);
        $rest = DocumentAssistantText::DEFAULT_LIMIT - mb_strlen($payload->data);
        $this->assertSame($short, $files[0]['text'], 'A short text goes whole and passes its unused share on.');
        $share = intdiv($rest - 800, 2);
        foreach ([[$long, $files[1]['text'], $share], [$longer, $files[2]['text'], $rest - 800 - $share]] as [$original, $sent, $expected]) {
            $budget = $expected - DocumentAssistantText::GAP_CHARS;
            $head = (int) floor($budget * DocumentAssistantText::HEAD_SHARE);
            $this->assertSame(mb_substr($original, 0, $head).DocumentAssistantText::GAP.mb_substr($original, -($budget - $head)), $sent);
            $this->assertSame($expected, mb_strlen($sent));
        }
        $this->assertSame(DocumentAssistantText::DEFAULT_LIMIT, $payload->sentChars);
        $this->assertFalse($payload->complete);
        $this->assertSame($payload->bytes, self::encodedSize($payload));
        $this->assertSame($long, $payload->original((int) $files[1]['id']), 'The original stays whole for the citations.');

        $whole = $this->compose($this->documentWith($short, self::lines('druha', 3000)), DocumentAssistantText::SUMMARY);
        $this->assertSame([$short, self::lines('druha', 3000)], array_column(self::files($whole), 'text'));
        $this->assertTrue($whole->complete);
        $this->assertSame(mb_strlen($whole->data) + 3800, $whole->sentChars);
    }

    public function test_a_summary_of_many_attachments_gives_each_at_least_the_minimum_share(): void
    {
        $texts = array_map(fn (int $n) => self::lines('priloha'.$n, 3000), range(1, 10));
        $document = $this->documentWith(...$texts);
        $ids = array_values(array_map('intval', DocumentFile::query()->where('document_id', $document->id)->orderBy('id')->pluck('id')->all()));

        $payload = $this->compose($document, DocumentAssistantText::SUMMARY, DocumentAssistantText::MIN_LIMIT);
        $rest = DocumentAssistantText::MIN_LIMIT - mb_strlen($payload->data);
        $taken = intdiv($rest, DocumentAssistantText::MIN_SHARE);
        $files = self::files($payload);
        $this->assertSame(array_slice($ids, 0, $taken), array_column($files, 'id'), 'The first attachments that can get the minimum.');
        foreach ($files as $file) {
            $this->assertGreaterThanOrEqual(DocumentAssistantText::MIN_SHARE, mb_strlen($file['text']));
            $this->assertStringContainsString(DocumentAssistantText::GAP, $file['text']);
        }
        $this->assertLessThanOrEqual(DocumentAssistantText::MIN_LIMIT, $payload->sentChars);
        $this->assertFalse($payload->complete);

        $wide = $this->compose($document, DocumentAssistantText::SUMMARY, 30000);
        $this->assertSame($ids, array_column(self::files($wide), 'id'), 'With a larger limit every attachment gets its share.');
    }

    public function test_a_question_gets_every_text_when_all_fit(): void
    {
        $first = self::lines('prvni', 4000);
        $second = self::lines('druha', 5000);
        $payload = $this->compose($this->documentWith($first, $second), question: 'Kdo provede práce?', history: [['question' => 'Co je předmětem?', 'answer' => 'Práce na objektu.']]);

        $this->assertSame([$first, $second], array_column(self::files($payload), 'text'));
        $this->assertTrue($payload->complete);
        $this->assertSame('question', $payload->body['task']);
        $this->assertSame('Kdo provede práce?', $payload->body['question']);
        $this->assertSame([['question' => 'Co je předmětem?', 'answer' => 'Práce na objektu.']], $payload->body['history']);
    }

    public function test_a_long_question_gets_the_first_chunks_and_the_chunks_matching_the_question_and_the_history(): void
    {
        $penalty = 'Smluvní pokuta za prodlení činí 500 Kč za každý den.';
        $retention = 'Zádržné uvolní objednatel po odstranění vad.';
        $first = self::lines('a', 15000)."\n".$penalty."\n".self::lines('b', 10000);
        $second = self::lines('c', 7000)."\n".$retention."\n".self::lines('d', 8000);
        $document = $this->documentWith($first, $second);

        $payload = $this->compose($document, limit: 6000, question: 'Jaká je smluvní pokuta za prodlení?', history: [['question' => 'Kdy se uvolní zádržné?', 'answer' => 'Nevím.']]);
        [$one, $two] = array_column(self::files($payload), 'text');
        $this->assertStringContainsString($penalty, $one);
        $this->assertStringContainsString($retention, $two, 'The words of the previous question count too.');
        $this->assertStringStartsWith(mb_substr($first, 0, DocumentAssistantText::CHUNK_MIN_CHARS), $one, 'The first chunk of every attachment.');
        $this->assertStringStartsWith(mb_substr($second, 0, DocumentAssistantText::CHUNK_MIN_CHARS), $two);
        $this->assertPiecesOf($first, $one);
        $this->assertPiecesOf($second, $two);
        $this->assertLessThanOrEqual(6000, $payload->sentChars);
        $this->assertGreaterThan(6000 - DocumentAssistantText::CHUNK_CHARS - DocumentAssistantText::OVERLAP_CHARS, $payload->sentChars, 'The limit is used.');
        $this->assertSame($payload->sentChars, mb_strlen($payload->data) + mb_strlen($one) + mb_strlen($two));
        $this->assertFalse($payload->complete);
        $this->assertSame($first, $payload->original((int) self::files($payload)[0]['id']));

        $absent = $this->compose($document, limit: 6000, question: 'Kolik stojí doprava zboží?');
        [$one, $two] = array_column(self::files($absent), 'text');
        $this->assertStringNotContainsString($penalty, $one);
        $this->assertStringStartsWith(mb_substr($first, 0, DocumentAssistantText::CHUNK_MIN_CHARS), $one, 'Nothing matches: the starts of the attachments.');
        $this->assertStringStartsWith(mb_substr($second, 0, DocumentAssistantText::CHUNK_MIN_CHARS), $two);
        $this->assertGreaterThan(2 * DocumentAssistantText::CHUNK_MIN_CHARS, mb_strlen(explode(DocumentAssistantText::GAP, $one)[0]), 'The chunks after the first one follow it.');
        $this->assertPiecesOf($first, $one);
        $this->assertPiecesOf($second, $two);
        $this->assertLessThanOrEqual(6000, $absent->sentChars);
        $this->assertFalse($absent->complete);
    }

    public function test_the_first_chunks_share_the_limit_when_they_do_not_all_fit(): void
    {
        $texts = array_map(fn (int $n) => self::lines('priloha'.$n, 5000), range(1, 20));
        $document = $this->documentWith(...$texts);

        $payload = $this->compose($document, limit: DocumentAssistantText::MIN_LIMIT, question: 'Kdo provede práce?');
        $files = self::files($payload);
        $rest = DocumentAssistantText::MIN_LIMIT - mb_strlen($payload->data);
        $this->assertCount(intdiv($rest, DocumentAssistantText::MIN_SHARE), $files);
        foreach ($files as $index => $file) {
            $this->assertSame(mb_substr($texts[$index], 0, DocumentAssistantText::MIN_SHARE - DocumentAssistantText::GAP_CHARS), mb_substr($file['text'], 0, DocumentAssistantText::MIN_SHARE - DocumentAssistantText::GAP_CHARS));
            $this->assertStringEndsWith(DocumentAssistantText::GAP, $file['text']);
            $this->assertSame(1, substr_count($file['text'], DocumentAssistantText::GAP));
        }
        $this->assertLessThanOrEqual(DocumentAssistantText::MIN_LIMIT, $payload->sentChars);
        $this->assertFalse($payload->complete);
    }

    public function test_chunks_end_at_lines_or_sentences_and_overlap_a_little(): void
    {
        $chunks = new ReflectionMethod(DocumentAssistantText::class, 'chunks');
        $sentences = implode(' ', array_map(fn (int $n) => "Věta číslo $n popisuje povinnosti smluvních stran podrobně.", range(1, 60)));
        $word = str_repeat('ž', 2500);
        $cjk = str_repeat('契約の解除は書面で行う。', 300);
        foreach (['lines' => self::lines('x', 9000), 'sentences' => $sentences, 'one word' => $word, 'cjk' => $cjk, 'short' => 'Krátký text.'] as $case => $text) {
            /** @var list<array{0: int, 1: int, 2: int, 3: int}> $list */
            $list = $chunks->invoke(null, $text);
            $this->assertSame([0, 0], [$list[0][0], $list[0][2]], $case);
            $last = $list[count($list) - 1];
            $this->assertSame([mb_strlen($text), strlen($text)], [$last[1], $last[3]], $case);
            $previousEnd = 0;
            foreach ($list as $index => [$start, $end, $byteStart, $byteEnd]) {
                $piece = substr($text, $byteStart, $byteEnd - $byteStart);
                $this->assertTrue(mb_check_encoding($piece, 'UTF-8'), $case);
                $this->assertSame($end - $start, mb_strlen($piece), $case);
                $this->assertSame(mb_substr($text, $start, $end - $start), $piece, $case);
                $this->assertLessThanOrEqual($previousEnd, $start, "$case: chunks touch or overlap");
                $this->assertLessThanOrEqual(DocumentAssistantText::OVERLAP_CHARS, $previousEnd - $start, "$case: the overlap is short");
                $this->assertLessThanOrEqual(DocumentAssistantText::CHUNK_CHARS + 1, $end - $previousEnd, $case);
                if ($index < count($list) - 1) {
                    $this->assertGreaterThanOrEqual(DocumentAssistantText::CHUNK_MIN_CHARS, $end - $previousEnd, "$case: no tiny chunk before the end");
                    $ending = mb_substr($text, $end - 1, 1);
                    match ($case) {
                        'lines' => $this->assertSame("\n", $ending),
                        'sentences' => $this->assertSame('.', $ending),
                        'cjk' => $this->assertSame('。', $ending),
                        'one word' => $this->assertSame(DocumentAssistantText::CHUNK_CHARS, $end - $previousEnd),
                        default => $this->fail($case),
                    };
                }
                $previousEnd = $end;
            }
        }

        $broken = "Neplatný bajt \xff ".str_repeat('y', 2400);
        /** @var list<array{0: int, 1: int, 2: int, 3: int}> $list */
        $list = $chunks->invoke(null, $broken);
        $this->assertCount(3, $list, 'A text the pattern cannot read is cut by length.');
        $this->assertSame([0, strlen($broken)], [$list[0][2], $list[2][3]]);
    }

    public function test_the_body_stays_within_the_cap_of_the_route_with_multibyte_text(): void
    {
        $settings = ['model' => str_repeat('m', 500), 'exclude_departments' => str_repeat('Oddělení, ', 300)];
        $history = array_fill(0, 3, ['question' => str_repeat('ř', 500), 'answer' => str_repeat('ž', 1000)]);
        $envelope = ['limits' => ['seconds' => 60, 'bytes' => 65536, 'deadline' => 1795000000.123456], 'settings' => $settings];
        foreach ([
            'cjk' => str_repeat("契約の解除は書面で行う。\n", 10000),
            'emoji' => str_repeat("😀😀😀😀😀😀😀😀 smlouva 😀😀😀😀😀😀😀😀\n", 7000),
        ] as $case => $text) {
            $document = $this->documentWith($text);
            foreach ([DocumentAssistantText::SUMMARY, DocumentAssistantText::QUESTION] as $task) {
                $payload = $this->compose($document, $task, DocumentAssistantText::MAX_LIMIT, str_repeat('ř', 500), $task === DocumentAssistantText::QUESTION ? $history : [], $envelope);
                $this->assertSame($payload->bytes, self::encodedSize($payload), "$case $task");
                $this->assertLessThanOrEqual(DocumentAssistantText::MAX_BODY_BYTES, $payload->bytes, "$case $task");
                $this->assertGreaterThan(DocumentAssistantText::MAX_BODY_BYTES * 0.9, $payload->bytes, "$case $task: the cap is used");
                $this->assertLessThan(DocumentAssistantText::MAX_LIMIT, $payload->sentChars, "$case $task");
                $this->assertFalse($payload->complete, "$case $task");
                $this->assertSame($envelope['limits'], $payload->body['limits']);
                $this->assertSame($settings, $payload->body['settings']);
                $this->assertTrue(mb_check_encoding(self::files($payload)[0]['text'], 'UTF-8'));
                $this->assertPiecesOf($text, self::files($payload)[0]['text']);
            }
        }

        $small = $this->compose($this->documentWith(str_repeat("\"uvozovky\" a \\ lomítko\n", 1000)), DocumentAssistantText::SUMMARY, maxBytes: 8000);
        $this->assertLessThanOrEqual(8000, $small->bytes);
        $this->assertGreaterThan(7000, $small->bytes);
        $this->assertFalse($small->complete);

        $nothing = $this->compose($this->documentWith(self::lines('a', 3000)), DocumentAssistantText::SUMMARY, maxBytes: 100);
        $this->assertSame([], self::files($nothing), 'Without room for any text the attachments are left out.');
        $this->assertGreaterThan(100, $nothing->bytes);
        $this->assertFalse($nothing->complete);
    }

    public function test_the_envelope_adds_keys_without_changing_the_composed_ones(): void
    {
        $document = $this->documentWith('Krátký text přílohy.');
        $payload = $this->compose($document, question: 'Co je v příloze?', envelope: ['limits' => ['seconds' => 60], 'settings' => ['model' => 'a'], 'task' => 'jiny', 'files' => [], 'complete' => false, 'document' => null]);

        $this->assertSame(['task', 'locale', 'question', 'history', 'document', 'files', 'complete', 'limits', 'settings'], array_keys($payload->body));
        $this->assertSame('question', $payload->body['task']);
        $this->assertCount(1, self::files($payload));
        $this->assertTrue($payload->body['complete']);
        $this->assertIsArray($payload->body['document']);
    }

    public function test_composing_and_choosing_from_two_mebibytes_of_text_is_quick(): void
    {
        $text = mb_strcut(self::lines('velka', 1100000), 0, 2 * 1024 * 1024);
        $text = mb_substr($text, 0, 500000)."\nVýpovědní lhůta činí sedm měsíců.\n".mb_substr($text, 500000);
        $text = mb_strcut($text, 0, 2 * 1024 * 1024);
        $document = $this->documentWith($text);
        $this->compose($this->documentWith('Zahřátí.'), question: 'Zahřátí?');

        $started = microtime(true);
        $question = $this->compose($document, question: 'Jaká je výpovědní lhůta?');
        $summary = $this->compose($document, DocumentAssistantText::SUMMARY);
        $elapsed = microtime(true) - $started;

        $this->assertStringContainsString('Výpovědní lhůta činí sedm měsíců.', self::files($question)[0]['text']);
        $this->assertLessThanOrEqual(DocumentAssistantText::DEFAULT_LIMIT, $question->sentChars);
        $this->assertLessThanOrEqual(DocumentAssistantText::DEFAULT_LIMIT, $summary->sentChars);
        $this->assertFalse($question->complete);
        $this->assertLessThan(10.0, $elapsed, 'Composing a question and a summary from 2 MiB of text takes well under a second on the development machine.');
    }
}
