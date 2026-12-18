<?php

namespace Tests\Feature;

use AiSuggest\Text\Folding;
use App\Documents\DocumentAssistantScope;
use App\Enums\DocumentStatus;
use App\Enums\ExtractionStatus;
use App\Enums\ModuleStatus;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocumentAssistantModule;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\TestCase;

/**
 * Milestone 25, part A1: the capability of the document assistant, meta.document_assistant of /api/me and the
 * "assistant" of the detail of a document — present only while a module offers the capability with the switch on, never
 * in rows of the list; who may summarize (the administrator or the author in every state) and ask (whoever sees the
 * document); the exclusion the core decides from the stored settings of the module like the module does; and why the
 * assistant cannot work without a finished text.
 */
class DocumentAssistantScopeTest extends TestCase
{
    use BuildsDocumentAssistantModule, BuildsDocuments, BuildsFileTexts, RefreshDatabase;

    /**
     * The keys of the detail of a document before milestone 25.
     */
    private const DETAIL_KEYS = ['id', 'name', 'status', 'document_type', 'type_version', 'department', 'author', 'metadata', 'summary', 'files', 'created_at', 'updated_at'];

    private User $author;

    private User $admin;

    private User $reader;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__, 2).'/modules/ai-suggest/src/Text/Folding.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        config(['contexico.modules.enabled' => true]);
        $this->author = User::factory()->create(['name' => 'Autorka']);
        $this->admin = User::factory()->admin()->create(['name' => 'Správce']);
        $readers = Role::query()->create(['name' => 'Čtenáři všeho', 'name_key' => Role::key('Čtenáři všeho'), 'all_types' => true, 'sees_all_documents' => true]);
        $this->reader = User::factory()->create(['name' => 'Čtenář', 'role_id' => $readers->id]);
    }

    /**
     * A draft of the author with one attachment whose text is finished.
     */
    private function documentWithText(?Department $department = null, ?DocumentType $type = null): Document
    {
        $document = $this->makeDocument($this->author, $type);
        if ($department !== null) {
            $document->forceFill(['department_id' => $department->id])->save();
        }
        $this->indexedFile($document, 'Celkem k úhradě: 48 400 Kč', 'faktura.pdf');

        return $document;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function assistantOf(User $user, Document $document): ?array
    {
        Sanctum::actingAs($user);
        $data = $this->getJson('/api/documents/'.$document->id)->assertOk()->json('data');
        $this->assertIsArray($data);
        $assistant = $data['assistant'] ?? null;
        $this->assertTrue($assistant === null || is_array($assistant));

        return $assistant;
    }

    public function test_the_detail_keeps_its_shape_without_a_module_offering_the_assistant(): void
    {
        $document = $this->documentWithText();
        $offersOther = fn () => $this->documentAssistantModule(attributes: ['slug' => 'jiny-modul', 'name' => 'Jiný modul', 'manifest' => ['settings' => [], 'setting_groups' => [], 'capabilities' => [['key' => 'filter_assistant']]]]);

        foreach ([
            'modules off' => fn () => config(['contexico.modules.enabled' => false]),
            'no module' => fn () => null,
            'switch off' => fn () => $this->documentAssistantModule(on: false),
            'module inactive' => fn () => $this->documentAssistantModule(attributes: ['status' => ModuleStatus::NeedsReview]),
            'module without an address' => fn () => $this->documentAssistantModule(attributes: ['webhook_url' => null]),
            'another capability' => $offersOther,
        ] as $case => $arrange) {
            DB::table('modules')->delete();
            config(['contexico.modules.enabled' => true]);
            $arrange();
            Sanctum::actingAs($this->author);
            $data = $this->getJson('/api/documents/'.$document->id)->assertOk()->json('data');
            $this->assertIsArray($data);
            $this->assertSame(self::DETAIL_KEYS, array_keys($data), $case);
        }
    }

    public function test_no_module_is_asked_while_modules_are_off(): void
    {
        $document = $this->documentWithText();
        $this->documentAssistantModule();
        config(['contexico.modules.enabled' => false]);
        Sanctum::actingAs($this->author);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->getJson('/api/documents/'.$document->id)->assertOk()->assertJsonMissingPath('data.assistant');

        $this->assertSame([], array_values(array_filter($queries, fn (string $sql) => preg_match('/\bfrom [`"]?modules[`"]?/i', $sql) === 1)));
    }

    public function test_the_author_and_the_administrator_may_summarize_and_whoever_sees_the_document_may_ask(): void
    {
        $document = $this->documentWithText();
        $this->documentAssistantModule();

        $this->assertSame(['summary' => true, 'questions' => true, 'reason' => null], $this->assistantOf($this->author, $document));
        $this->assertSame(['summary' => true, 'questions' => true, 'reason' => null], $this->assistantOf($this->admin, $document));
        $this->assertSame(['summary' => false, 'questions' => true, 'reason' => null], $this->assistantOf($this->reader, $document));

        Sanctum::actingAs(User::factory()->create(['role_id' => Role::query()->create(['name' => 'Bez typů', 'name_key' => Role::key('Bez typů'), 'all_types' => false, 'sees_all_documents' => false])->id]));
        $this->getJson('/api/documents/'.$document->id)->assertNotFound();
    }

    public function test_the_policy_allows_a_summary_to_the_administrator_and_the_author_in_every_state(): void
    {
        $document = $this->documentWithText();
        $this->documentAssistantModule();

        foreach (DocumentStatus::cases() as $status) {
            $document->forceFill(['status' => $status->value])->save();
            $this->assertTrue($this->author->can('summary', $document), $status->value);
            $this->assertTrue($this->admin->can('summary', $document), $status->value);
            $this->assertFalse($this->reader->can('summary', $document), $status->value);
            $this->assertSame(['summary' => true, 'questions' => true, 'reason' => null], $this->assistantOf($this->author, $document), $status->value);
            $this->assertSame(['summary' => false, 'questions' => true, 'reason' => null], $this->assistantOf($this->reader, $document), $status->value);
        }
    }

    public function test_the_reason_tells_why_there_is_no_text(): void
    {
        $this->documentAssistantModule();
        $make = function (array $files): Document {
            $document = $this->makeDocument($this->author);
            foreach ($files as $index => [$status, $content, $removed]) {
                $file = $this->indexedFile($document, $content, 'priloha-'.$index.'.pdf', $status);
                if ($removed) {
                    $file->forceFill(['removed_at' => now()])->save();
                }
            }

            return $document;
        };
        $done = [ExtractionStatus::Done, 'Text přílohy', false];

        foreach ([
            'no attachment' => [[], 'no_text'],
            'skipped' => [[[ExtractionStatus::Skipped, null, false]], 'no_text'],
            'failed' => [[[ExtractionStatus::Failed, null, false]], 'no_text'],
            'finished without text' => [[[ExtractionStatus::Done, null, false]], 'no_text'],
            'only a removed attachment has text' => [[[ExtractionStatus::Done, 'Text odebrané přílohy', true]], 'no_text'],
            'pending' => [[[ExtractionStatus::Pending, null, false]], 'text_pending'],
            'processing' => [[[ExtractionStatus::Processing, null, false]], 'text_pending'],
            'pending besides a failed one' => [[[ExtractionStatus::Failed, null, false], [ExtractionStatus::Pending, null, false]], 'text_pending'],
            'pending of a removed attachment' => [[[ExtractionStatus::Pending, null, true], [ExtractionStatus::Skipped, null, false]], 'no_text'],
            'finished' => [[$done], null],
            'finished besides a pending one' => [[[ExtractionStatus::Pending, null, false], $done], null],
        ] as $case => [$files, $reason]) {
            $document = $make($files);
            $this->assertSame(['summary' => true, 'questions' => true, 'reason' => $reason], $this->assistantOf($this->author, $document), $case);
            $this->assertSame(['summary' => false, 'questions' => true, 'reason' => $reason], $this->assistantOf($this->reader, $document), $case);
            $this->assertSame($reason, DocumentAssistantScope::textReason($document->fresh() ?? $document), $case);
        }
    }

    public function test_the_core_excludes_departments_by_name_and_types_by_code_like_the_module(): void
    {
        $this->documentAssistantModule(settings: ['exclude_departments' => "  PRÁVNÍ \t  oddělení , Jiné,,", 'exclude_types' => ' INTERNI_SMERNICE ,  cenik ']);
        $legal = Department::factory()->create(['name' => 'Právní oddělení']);
        $nearLegal = Department::factory()->create(['name' => 'Právní oddělení Brno']);
        $directive = $this->makeType();
        $directive->forceFill(['code' => 'interni_smernice'])->save();
        $nearDirective = $this->makeType();
        $nearDirective->forceFill(['code' => 'interni_smernice_archiv'])->save();
        $excluded = ['summary' => false, 'questions' => false, 'reason' => 'excluded'];

        foreach ([
            'department' => [$this->documentWithText($legal), $excluded],
            'type' => [$this->documentWithText(type: $directive), $excluded],
            'near miss of the department' => [$this->documentWithText($nearLegal), ['summary' => true, 'questions' => true, 'reason' => null]],
            'near miss of the type' => [$this->documentWithText(type: $nearDirective), ['summary' => true, 'questions' => true, 'reason' => null]],
        ] as $case => [$document, $expected]) {
            $this->assertSame($expected, $this->assistantOf($this->admin, $document), $case);
            $this->assertSame($expected === $excluded ? $excluded : ['summary' => false, 'questions' => true, 'reason' => null], $this->assistantOf($this->reader, $document), $case);
        }

        $withoutText = $this->makeDocument($this->author);
        $withoutText->forceFill(['department_id' => $legal->id])->save();
        $this->assertSame($excluded, $this->assistantOf($this->author, $withoutText), 'The exclusion comes before the text.');
    }

    public function test_whole_entries_match_after_folding_exactly_as_in_the_module(): void
    {
        $settings = ["  PRÁVNÍ \t oddělení , Jiné", ' INTERNI_SMERNICE ,  cenik ', "Účtárna,\nSKLAD  Brno", 'Ředitelství', ',,', '', 'Právní'];
        $values = ['Právní oddělení', 'právní   oddělení', 'Pravni oddeleni', 'Právní oddělení Brno', 'Právní', 'oddělení', 'interni_smernice', 'INTERNI_SMERNICE', 'interni_smernice_archiv', 'cenik', 'Ceník',
            'účtárna', 'Sklad Brno', "sklad\tbrno", 'ŘEDITELSTVÍ', 'reditelstvi', 'Jiné', 'jine', '', '   ', 'Sklad'];

        foreach ($settings as $setting) {
            $entries = array_filter(array_map('trim', explode(',', $setting)), fn (string $entry) => $entry !== '');
            foreach ($values as $value) {
                $wanted = Folding::normalize($value);
                $module = $wanted !== '' && in_array($wanted, array_map(Folding::normalize(...), $entries), true);
                $this->assertSame($module, DocumentAssistantScope::listed($value, $setting), "'$value' in '$setting'");
            }
        }

        $this->assertTrue(DocumentAssistantScope::listed('Právní oddělení', 'pravni oddeleni'));
        $this->assertFalse(DocumentAssistantScope::listed('Právní oddělení', 'pravni'));
        $this->assertFalse(DocumentAssistantScope::listed('', ''));
        foreach ([null, 12, true, ['Právní oddělení']] as $notText) {
            $this->assertFalse(DocumentAssistantScope::listed('Právní oddělení', $notText));
        }
    }

    public function test_the_first_module_offering_the_assistant_by_name_decides(): void
    {
        $legal = Department::factory()->create(['name' => 'Právní oddělení']);
        $document = $this->documentWithText($legal);
        $this->documentAssistantModule(settings: ['exclude_departments' => 'Právní oddělení'], attributes: ['slug' => 'b-modul', 'name' => 'B modul']);
        $this->documentAssistantModule(attributes: ['slug' => 'a-modul', 'name' => 'A modul']);
        $this->documentAssistantModule(on: false, settings: ['exclude_departments' => 'Právní oddělení'], attributes: ['slug' => '0-modul', 'name' => '0 modul']);

        $scope = app(DocumentAssistantScope::class);
        $first = $scope->module();
        $this->assertNotNull($first);
        $this->assertSame('a-modul', $first->slug);
        $this->assertSame(['summary' => true, 'questions' => true, 'reason' => null], $this->assistantOf($this->author, $document));

        DB::table('modules')->where('slug', 'a-modul')->update(['name' => 'C modul']);
        $renamed = $scope->module();
        $this->assertNotNull($renamed);
        $this->assertSame('b-modul', $renamed->slug);
        $this->assertSame(['summary' => false, 'questions' => false, 'reason' => 'excluded'], $this->assistantOf($this->author, $document));
    }

    public function test_the_limit_is_the_stored_setting_within_its_bounds(): void
    {
        $scope = app(DocumentAssistantScope::class);
        foreach ([
            'default of the field' => [[], 12000],
            'stored' => [['max_input_chars' => 30000], 30000],
            'zero' => [['max_input_chars' => 0], 12000],
            'negative' => [['max_input_chars' => -5], 12000],
            'below the minimum' => [['max_input_chars' => 1000], 2000],
            'above the maximum' => [['max_input_chars' => 500000], 100000],
            'digits' => [['max_input_chars' => '15000'], 15000],
            'text' => [['max_input_chars' => 'hodně'], 12000],
            'fraction' => [['max_input_chars' => 15000.5], 12000],
        ] as $case => [$settings, $limit]) {
            DB::table('modules')->delete();
            $module = $this->documentAssistantModule(settings: $settings);
            $this->assertSame($limit, $scope->limit($module), $case);
        }
    }

    public function test_rows_of_the_list_never_carry_the_assistant_and_ask_no_module(): void
    {
        $document = $this->documentWithText();
        $this->documentAssistantModule();
        Sanctum::actingAs($this->author);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $rows = $this->getJson('/api/documents?with=related,counterparty')->assertOk()->json('data');
        $this->assertIsArray($rows);
        $this->assertSame([$document->id], array_column($rows, 'id'));
        $this->assertArrayNotHasKey('assistant', $rows[0]);
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql) => preg_match('/\bfrom [`"]?(modules|document_file_texts)[`"]?/i', $sql) === 1)), 'No question to the modules and no text for a row.');
    }

    public function test_a_created_or_updated_document_answers_like_its_detail(): void
    {
        $this->documentAssistantModule();
        $type = $this->makeType();
        Sanctum::actingAs($this->author);

        $created = $this->postJson('/api/documents', $this->documentPayload($type))->assertCreated();
        $created->assertJsonPath('data.assistant', ['summary' => true, 'questions' => true, 'reason' => 'no_text']);
        $id = (int) $created->json('data.id');

        $this->putJson('/api/documents/'.$id, array_diff_key($this->documentPayload($type, overrides: ['name' => 'Faktura FV-2']), ['document_type_id' => true]))->assertOk()
            ->assertJsonPath('data.name', 'Faktura FV-2')->assertJsonPath('data.assistant', ['summary' => true, 'questions' => true, 'reason' => 'no_text']);
    }

    public function test_me_reports_the_assistant_in_the_same_pass_over_the_modules(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $modules = function () use (&$queries): int {
            return count(array_filter($queries, fn (string $sql) => preg_match('/\bfrom [`"]?modules[`"]?/i', $sql) === 1));
        };

        $this->documentAssistantModule();
        foreach ([$this->author, $this->admin, $this->reader] as $user) {
            $queries = [];
            Sanctum::actingAs($user);
            $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.document_assistant', true)->assertJsonPath('meta.filter_assistant', false);
            $this->assertSame(1, $modules(), 'One pass over the active modules.');
        }

        DB::table('modules')->delete();
        $this->documentAssistantModule(on: false);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('meta.document_assistant', false);
    }
}
