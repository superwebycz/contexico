<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Concerns\BuildsDocumentBatches;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 31, part E (T18): scripts/scenario-cleanup.php removes the bulk changes that go with the documents of the
 * run: those with an item of a document of the run, whoever started them, and those the scenario users of a passed
 * file started during the run, also a change of nothing. Their items go first, then an undo before the change it
 * undoes, then the documents, so no foreign key stops it; the items are only reported, the changes count towards
 * SCENARIO_CLEANUP_MAX. A change of a person over the documents of a person stays, and so does a change whose
 * document stays (a document of a failed file), also when a scenario user of a passed file started it. A change older
 * than the run, or one that stays with a document of the run, stops the whole cleanup. The changes and undos here are
 * made over the API as the screen makes them; the script runs as it does after the user tests, only on the test
 * database (committed data).
 */
class ScenarioCleanupBatchesTest extends TestCase
{
    use BuildsDocumentBatches, CommitsFulltextData;

    private string $directory;

    private string $token;

    private Carbon $since;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/contexico-cleanup-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->token = (string) random_int(10_000_000_000, 99_999_999_999);
        $this->since = Carbon::now()->subMinute();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    /**
     * Runs the cleanup after a run in which the scenario file 42 passed and the file 43 failed.
     */
    private function cleanup(int $maximum = 500): Process
    {
        file_put_contents("{$this->directory}/runs.txt", $this->token."\n");
        file_put_contents("{$this->directory}/report.json", (string) json_encode(['suites' => [
            ['file' => '42-document-batches.spec.ts', 'specs' => [['file' => '42-document-batches.spec.ts', 'tests' => [['results' => [['status' => 'passed']]]]]]],
            ['file' => '43-other.spec.ts', 'specs' => [['file' => '43-other.spec.ts', 'tests' => [['results' => [['status' => 'failed']]]]]]],
        ]]));
        $process = new Process(['php', base_path('scripts/scenario-cleanup.php'), $this->since->toIso8601String(), "{$this->directory}/runs.txt", "{$this->directory}/report.json"], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mariadb', 'DB_DATABASE' => 'contexico_test', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'array',
            'INBOX_PATH' => '', 'MODULES_PATH' => '', 'DOCUMENTS_STORAGE_ROOT' => "{$this->directory}/documents", 'THUMBNAILS_STORAGE_ROOT' => "{$this->directory}/thumbnails",
            'SCENARIO_CLEANUP_MAX' => (string) $maximum,
        ]);
        $process->run();

        return $process;
    }

    private function draft(User $owner, string $name, DocumentType $type, Department $department): Document
    {
        return Document::factory()->ownedBy($owner)->create(['document_type_id' => $type->id, 'type_version' => $type->version, 'department_id' => $department->id, 'name' => $name]);
    }

    /**
     * The change of the department of the documents, started over the API by the user and finished in the request.
     *
     * @param  list<Document>  $documents
     */
    private function moved(User $user, array $documents, Department $to): DocumentBatch
    {
        $selection = ['mode' => DocumentBatch::SELECTION_IDS, 'ids' => array_map(fn (Document $document) => $document->id, $documents)];
        $this->startBatch($user, $selection, DocumentBatch::DEPARTMENT, ['department_id' => $to->id])->assertOk()->assertJsonPath('data.status', DocumentBatch::DONE);

        return DocumentBatch::query()->latest('id')->firstOrFail();
    }

    /**
     * @return array<int, int>
     */
    private static function ids(string $table): array
    {
        return DB::table($table)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_the_cleanup_removes_the_bulk_changes_of_the_run_with_their_items_the_undo_first_and_keeps_the_others(): void
    {
        $run = User::factory()->create(['name' => "Účetní hromadných změn {$this->token}421", 'email' => "scenario.{$this->token}422.ucetni@example.test"]);
        $admin = User::factory()->admin()->create(['name' => 'Správce Karel']);
        $person = User::factory()->create(['name' => 'Jana Účetní']);
        $first = Department::factory()->create(['name' => "Středisko A {$this->token}423"]);
        $second = Department::factory()->create(['name' => "Středisko B {$this->token}424"]);
        $finance = Department::factory()->create(['name' => 'Účtárna']);
        $sales = Department::factory()->create(['name' => 'Obchod']);
        $runType = DocumentType::factory()->create(['name' => "Typ hromadných změn {$this->token}425"]);
        $invoice = DocumentType::factory()->create(['name' => 'Faktura']);
        $drafts = [
            $this->draft($run, "Doklad {$this->token}426", $runType, $first),
            $this->draft($run, "Doklad {$this->token}427", $runType, $first),
            $this->draft($run, "Doklad {$this->token}428", $runType, $first),
        ];
        $byAdmin = $this->draft($run, "Doklad {$this->token}429", $runType, $first);
        $personal = [$this->draft($person, 'Faktura dodavatele 1', $invoice, $finance), $this->draft($person, 'Faktura dodavatele 2', $invoice, $finance)];
        $ofFailed = $this->draft($run, "Doklad {$this->token}431", $invoice, $finance);

        $change = $this->moved($run, $drafts, $second);
        $this->startUndo($run, $change)->assertOk()->assertJsonPath('data.status', DocumentBatch::DONE);
        $undo = DocumentBatch::query()->latest('id')->firstOrFail();
        $this->startBatch($run, ['mode' => DocumentBatch::SELECTION_IDS, 'ids' => [$ofFailed->id + 1000]], DocumentBatch::DEPARTMENT, ['department_id' => $second->id])->assertOk()->assertJsonPath('data.total', 0);
        $nothing = DocumentBatch::query()->latest('id')->firstOrFail();
        $adminChange = $this->moved($admin, [$byAdmin], $second);
        $personChange = $this->moved($person, $personal, $sales);
        $failedChange = $this->moved($run, [$ofFailed], $sales);
        $this->assertSame([$change->id, $change->id], [$undo->undo_of, $undo->active_undo_of], 'The undo holds the change it undoes.');
        $this->assertSame([$first->id, $first->id, $first->id], array_map(fn (Document $document) => (int) $document->fresh()?->department_id, $drafts), 'The undo gave the documents their department back.');
        $this->assertSame(10, DB::table('document_batch_items')->count());

        $refused = $this->cleanup(10);
        $this->assertSame(1, $refused->getExitCode(), $refused->getOutput().$refused->getErrorOutput());
        $this->assertStringContainsString('Scenario data to remove: documents 4, document types 1, departments 2, incoming items 0, rules 0, roles 0, document groups 0, remembered names 0, counterparties 0, document filters 0, mailboxes 0, bulk changes 4', $refused->getOutput());
        $this->assertStringContainsString('nothing removed: refusing to remove 11 records (more than 10)', $refused->getOutput(), 'The changes count towards the limit, their items do not.');
        $this->assertSame(6, DocumentBatch::query()->count(), 'A refused cleanup removes nothing.');
        $this->assertSame(10, DB::table('document_batch_items')->count());

        $cleanup = $this->cleanup(11);
        $output = $cleanup->getOutput();
        $this->assertSame(0, $cleanup->getExitCode(), $output.$cleanup->getErrorOutput());
        $this->assertStringContainsString('keeping data of failed scenario file 43-*.spec.ts', $output);
        $this->assertStringContainsString('mailboxes 0, mail records 0, modules 0, bulk changes 4, bulk change items 7, deactivated scenario users 1,', $output);

        $this->assertSame([$personChange->id, $failedChange->id], self::ids('document_batches'), 'The change of the run, its undo, the change of nothing and the change of the administrator over a document of the run go; the change of a person and the one whose document stays (failed file) stay.');
        $this->assertFalse(DocumentBatch::query()->whereKey([$change->id, $undo->id, $nothing->id, $adminChange->id])->exists());
        $this->assertSame([$personChange->id, $personChange->id, $failedChange->id], DB::table('document_batch_items')->orderBy('id')->pluck('document_batch_id')->map(fn ($id) => (int) $id)->all(), 'The items of the changes that stay stay.');
        $this->assertSame([$personal[0]->id, $personal[1]->id, $ofFailed->id], self::ids('documents'));
        $this->assertSame([$finance->id, $sales->id], self::ids('departments'));
        $this->assertSame([$invoice->id], self::ids('document_types'));
        $this->assertFalse((bool) DB::table('users')->where('id', $run->id)->value('active'), 'The scenario user is only deactivated.');
        $this->assertTrue((bool) DB::table('users')->where('id', $person->id)->value('active'));
    }

    public function test_a_bulk_change_of_the_run_older_than_the_run_stops_the_cleanup(): void
    {
        $run = User::factory()->create(['name' => "Účetní {$this->token}421", 'email' => "scenario.{$this->token}422.ucetni@example.test"]);
        $type = DocumentType::factory()->create(['name' => "Typ {$this->token}423"]);
        $first = Department::factory()->create(['name' => "Středisko A {$this->token}424"]);
        $second = Department::factory()->create(['name' => "Středisko B {$this->token}425"]);
        $document = $this->draft($run, "Doklad {$this->token}426", $type, $first);
        $change = $this->moved($run, [$document], $second);
        DB::table('document_batches')->where('id', $change->id)->update(['created_at' => $this->since->copy()->subDay()]);

        $cleanup = $this->cleanup();
        $output = $cleanup->getOutput();

        $this->assertSame(1, $cleanup->getExitCode(), $output.$cleanup->getErrorOutput());
        $this->assertStringContainsString('mailboxes 0, bulk changes 1', $output);
        $this->assertStringContainsString('Scenario cleanup stopped, nothing removed: refusing to remove document_batches created before the run started', $output);
        $this->assertSame([$change->id], self::ids('document_batches'), 'A refused cleanup removes nothing.');
        $this->assertSame(1, DB::table('document_batch_items')->count());
        $this->assertSame([$document->id], self::ids('documents'));
    }

    public function test_a_bulk_change_that_stays_with_a_document_of_the_run_stops_the_cleanup(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Správce Karel']);
        $type = DocumentType::factory()->create(['name' => "Typ {$this->token}421"]);
        $finance = Department::factory()->create(['name' => 'Účtárna']);
        $sales = Department::factory()->create(['name' => 'Obchod']);
        $ofRun = $this->draft($admin, "Doklad {$this->token}422", $type, $finance);
        $personal = $this->draft($admin, 'Smlouva o dílo', DocumentType::factory()->create(['name' => 'Smlouva']), $finance);
        $mixed = $this->moved($admin, [$ofRun, $personal], $sales);

        $cleanup = $this->cleanup();
        $output = $cleanup->getOutput();

        $this->assertSame(1, $cleanup->getExitCode(), $output.$cleanup->getErrorOutput());
        $this->assertStringContainsString('documents 1, document types 1, departments 0,', $output);
        $this->assertStringContainsString('mailboxes 0, bulk changes 0', $output, 'A change with a document of a person stays.');
        $this->assertStringContainsString('Scenario cleanup stopped, nothing removed: refusing to remove documents of a bulk change that stays', $output);
        $this->assertSame([$mixed->id], self::ids('document_batches'));
        $this->assertSame(2, DB::table('document_batch_items')->count());
        $this->assertSame([$ofRun->id, $personal->id], self::ids('documents'), 'A refused cleanup removes nothing.');
    }

    /**
     * An undo that stays (started by a person, with no item of a document of the run) keeps the change it undoes, so
     * the cleanup refuses cleanly instead of failing on the key of the undo. The undo is started over the API and then
     * loses its items in the database: the API cannot make an undo without items today (it takes the changed items).
     */
    public function test_a_change_of_the_run_whose_undo_stays_stays_with_it_and_stops_the_cleanup(): void
    {
        $run = User::factory()->create(['name' => "Účetní {$this->token}421", 'email' => "scenario.{$this->token}422.ucetni@example.test"]);
        $admin = User::factory()->admin()->create(['name' => 'Správce Karel']);
        $type = DocumentType::factory()->create(['name' => "Typ {$this->token}423"]);
        $first = Department::factory()->create(['name' => "Středisko A {$this->token}424"]);
        $second = Department::factory()->create(['name' => "Středisko B {$this->token}425"]);
        $drafts = [$this->draft($run, "Doklad {$this->token}426", $type, $first), $this->draft($run, "Doklad {$this->token}427", $type, $first)];
        $change = $this->moved($run, $drafts, $second);
        $this->startUndo($admin, $change)->assertOk();
        $undo = DocumentBatch::query()->latest('id')->firstOrFail();
        $this->assertSame([$change->id, $admin->id], [$undo->undo_of, $undo->user_id]);
        DB::table('document_batch_items')->where('document_batch_id', $undo->id)->delete();

        $cleanup = $this->cleanup();
        $output = $cleanup->getOutput();

        $this->assertSame(1, $cleanup->getExitCode(), $output.$cleanup->getErrorOutput());
        $this->assertStringContainsString('documents 2, document types 1, departments 2,', $output);
        $this->assertStringContainsString('mailboxes 0, bulk changes 0', $output, 'The change stays with the undo that stays.');
        $this->assertStringContainsString('Scenario cleanup stopped, nothing removed: refusing to remove documents of a bulk change that stays', $output);
        $this->assertStringNotContainsString('SQLSTATE', $output);
        $this->assertSame([$change->id, $undo->id], self::ids('document_batches'), 'A refused cleanup removes nothing.');
        $this->assertSame(2, DB::table('document_batch_items')->where('document_batch_id', $change->id)->count());
        $this->assertSame([$drafts[0]->id, $drafts[1]->id], self::ids('documents'));
    }
}
