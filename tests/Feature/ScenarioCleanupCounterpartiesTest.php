<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Models\Counterparty;
use App\Models\CounterpartyIdentifier;
use App\Models\Document;
use App\Models\RememberedName;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Concerns\BuildsCounterparties;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 22, part C: scripts/scenario-cleanup.php removes, after the documents and remembered names of the run, the
 * counterparties created during the run that no document left has, no remembered name left points to and no person
 * named — without a name, with a name a document only proposed (part A3b) or with the run code of a scenario file that
 * passed — merged ones before those they went into. A counterparty with a document or a remembered name that stays,
 * with a person's name, of a failed file or older than the run stays, and so does one that a counterparty which stays
 * was merged into. The counterparties count towards SCENARIO_CLEANUP_MAX and are in the output. The script runs as it
 * does after the user tests, here only on the test database (committed data) and with the inbox, modules and storage
 * paths of the dev instance switched off.
 */
class ScenarioCleanupCounterpartiesTest extends TestCase
{
    use BuildsCounterparties, CommitsFulltextData;

    public function test_the_cleanup_removes_the_counterparties_of_the_run_that_nothing_keeps(): void
    {
        $since = Carbon::now()->subMinute();
        $token = (string) random_int(10_000_000_000, 99_999_999_999);
        $admin = User::factory()->admin()->create();
        $request = $this->requestBy($admin);
        $links = app(DocumentLinks::class);
        $this->ours();
        $type = $this->partyType('Faktura');
        $run = $this->partyDocument($type, $admin, "Faktura {$token}30");
        $runToo = $this->partyDocument($type, $admin, "Faktura {$token}301");
        $ofFailed = $this->partyDocument($type, $admin, "Faktura {$token}31");
        $human = $this->partyDocument($type, $admin, 'Faktura dodavatele');
        $this->counterparties()->sync([
            $run->id => self::party('company 10000001', 'company 10000002', 'company 10000016'),
            $runToo->id => self::party('company 10000004'),
            $ofFailed->id => self::party('company 10000005'),
            $human->id => self::party('company 10000016'),
        ], [], [$run->id => [['kind' => 'company', 'value' => '10000002', 'name' => 'Dodavatel Návrh s.r.o.']]]);
        $this->assertTrue(Counterparty::query()->findOrFail($this->holder('company 10000002'))->nameProposed(), 'Only a proposal of the document.');

        $made = function (string $company, ?string $name = null) use ($request, $admin): Counterparty {
            $party = Counterparty::query()->findOrFail($this->counterparties()->forName(self::party($company)));

            return $name === null ? $party : $this->counterparties()->name($request, $admin, $party, $name);
        };
        $runNamed = $made('company 10000006', "Odběratel {$token}30 a.s.");
        $failedNamed = $made('company 10000007', "Odběratel {$token}31 a.s.");
        $personNamed = $made('company 10000008', 'Odběratel Trvalý a.s.');
        $older = $made('company 10000009');
        $this->assertNotNull($links->createName($request, $admin, "Dodavatel {$token}30 s.r.o.", '10000010', null));
        $this->assertNotNull($links->createName($request, $admin, 'Dodavatel Zapamatovaný s.r.o.', '10000017', null));
        $mergedSource = $made('company 10000012');
        $mergedTarget = Counterparty::query()->findOrFail($this->holder('company 10000004'));
        $links->mergeCounterparties($request, $admin, $mergedSource, $mergedTarget);
        $heldTarget = $made('company 10000013');
        $keptSource = $made('company 10000014');
        $links->mergeCounterparties($request, $admin, $keptSource, $heldTarget);
        $intoKept = $made('company 10000015');
        $links->mergeCounterparties($request, $admin, $intoKept, $personNamed);
        Counterparty::query()->whereIn('id', [$older->id, $keptSource->id])->update(['created_at' => $since->copy()->subDay()]);

        $kept = [$this->holder('company 10000016'), $this->holder('company 10000005'), $failedNamed->id, $personNamed->id, $older->id, $this->holder('company 10000017'), $heldTarget->id, $keptSource->id];
        $gone = [$this->holder('company 10000001'), $this->holder('company 10000002'), $runNamed->id, $this->holder('company 10000010'), $mergedSource->id, $mergedTarget->id, $intoKept->id];
        $this->assertSame(15, count(array_unique([...$kept, ...$gone])));
        $this->assertSame(15, Counterparty::query()->count());

        $directory = sys_get_temp_dir().'/contexico-cleanup-'.bin2hex(random_bytes(6));
        mkdir($directory);
        try {
            file_put_contents("$directory/runs.txt", $token."\n");
            file_put_contents("$directory/report.json", (string) json_encode(['suites' => [['file' => '31-names.spec.ts', 'specs' => [['file' => '31-names.spec.ts', 'tests' => [['results' => [['status' => 'failed']]]]]]]]]));

            $refused = $this->cleanup($since, $directory, 9);
            $this->assertSame(1, $refused->getExitCode(), $refused->getOutput());
            $this->assertStringContainsString('remembered names 1, counterparties 7', $refused->getOutput());
            $this->assertStringContainsString('nothing removed: refusing to remove 10 records (more than 9)', $refused->getOutput(), 'The counterparties count towards the limit.');
            $this->assertSame([15, 4, 2], [Counterparty::query()->count(), Document::query()->count(), RememberedName::query()->count()], 'A refused cleanup removes nothing.');

            $removed = $this->cleanup($since, $directory, 10);
            $output = $removed->getOutput();
            $this->assertSame(0, $removed->getExitCode(), $output.$removed->getErrorOutput());
        } finally {
            File::deleteDirectory($directory);
        }

        $this->assertStringContainsString('keeping data of failed scenario file 31-*.spec.ts', $output);
        $this->assertStringContainsString('Scenario data removed: documents 2, document types 0, departments 0, incoming items 0, rules 0, roles 0, document groups 0, remembered names 1, counterparties 7,', $output);
        $this->assertEqualsCanonicalizing($kept, Counterparty::query()->pluck('id')->all(), 'Without a document, a remembered name or a person\'s name, the counterparties of the run go: unnamed, proposed, with the run code of a passed file, of a name of the run, merged with their targets.');
        $this->assertSame($heldTarget->id, Counterparty::query()->findOrFail($keptSource->id)->merged_into_id, 'A counterparty that stays keeps the one it went into.');
        $this->assertSame(['Odběratel Trvalý a.s.', null], [Counterparty::query()->findOrFail($personNamed->id)->name, Counterparty::query()->findOrFail($personNamed->id)->merged_into_id]);
        $this->assertSame(['10000005', '10000007', '10000008', '10000009', '10000013', '10000014', '10000015', '10000016', '10000017'], CounterpartyIdentifier::query()->orderBy('value')->pluck('value')->all(), 'The identifiers go with their counterparties.');
        $this->assertEqualsCanonicalizing([$ofFailed->id, $human->id], Document::query()->pluck('id')->all());
        $this->assertSame([[$human->id], [$ofFailed->id]], [$this->documentsOf((int) $this->holder('company 10000016')), $this->documentsOf((int) $this->holder('company 10000005'))], 'The documents that stay keep their counterparties.');
        $this->assertSame([['Dodavatel Zapamatovaný s.r.o.', $this->holder('company 10000017')]], RememberedName::query()->get()->map(fn (RememberedName $name) => [$name->name, $name->counterparty_id])->all());
    }

    private function cleanup(Carbon $since, string $directory, int $maximum): Process
    {
        $process = new Process(['php', base_path('scripts/scenario-cleanup.php'), $since->toIso8601String(), "$directory/runs.txt", "$directory/report.json"], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mariadb', 'DB_DATABASE' => 'contexico_test', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'array',
            'INBOX_PATH' => '', 'MODULES_PATH' => '', 'DOCUMENTS_STORAGE_ROOT' => "$directory/documents", 'THUMBNAILS_STORAGE_ROOT' => "$directory/thumbnails", 'SCENARIO_CLEANUP_MAX' => (string) $maximum,
        ]);
        $process->run();

        return $process;
    }
}
