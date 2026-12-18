<?php

namespace Tests\Feature;

use App\Documents\DocumentUpdater;
use App\Enums\ExtractionStatus;
use App\Extraction\FileTextProcessor;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\DocumentType;
use App\Models\User;
use App\Search\DocumentDates;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsFileTexts;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;
use Throwable;

/**
 * Milestone 28, part B (T13, P0-1): the dates of a document for search stay complete when two processes save at the
 * same time, two attachment workers saving the texts of one document or the web saving the document while a worker
 * saves a text. Two forked processes with their own connections run the real services on committed data (no wrapping
 * transaction); marker files force the timings of the reproduction from part 0. Before the fix the same timings lost
 * a date or ended in a deadlock. The rebuilds of two different documents at once, both holding their locks of
 * document_dates before either inserts, never deadlock either (two workers of a bulk upload, two renames on the web).
 */
#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
class DocumentDatesConcurrencyTest extends TestCase
{
    use BuildsDocuments, BuildsFileTexts, CommitsFulltextData;

    private const DATE_A = '2026-01-15';

    private const DATE_B = '2026-02-20';

    private const DATE_NAME = '2026-03-03';

    private const DATE_RENAMED = '2026-04-04';

    private const RACE_RUNS = 5;

    private const WAIT_SECONDS = 3.0;

    private User $user;

    private DocumentType $type;

    private string $sync;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        config(['contexico.extraction.enabled' => true]);
        $this->user = User::factory()->create();
        $this->type = $this->makeType();
        $this->sync = sys_get_temp_dir().'/contexico-document-dates-'.getmypid().'-'.bin2hex(random_bytes(4));
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->sync));
    }

    public function test_a_delayed_commit_of_the_first_text_keeps_the_dates_of_both_attachments(): void
    {
        foreach ([false, true] as $nameDate) {
            [$document, $a, $b] = $this->documentWithTwoPendingTexts($nameDate);

            $results = $this->concurrently('hold', ['A' => $this->processes($a), 'B' => $this->processes($b)]);

            $this->assertComplete($document, $a, $b, $this->expected($nameDate), $results, 'delayed commit, date in the name: '.($nameDate ? 'yes' : 'no'));
        }
    }

    public function test_a_barrier_after_reading_the_texts_keeps_the_dates_of_both_attachments(): void
    {
        foreach ([false, true] as $nameDate) {
            [$document, $a, $b] = $this->documentWithTwoPendingTexts($nameDate);

            $results = $this->concurrently('readbarrier', ['A' => $this->processes($a), 'B' => $this->processes($b)]);

            $this->assertComplete($document, $a, $b, $this->expected($nameDate), $results, 'barrier after reading, date in the name: '.($nameDate ? 'yes' : 'no'));
        }
    }

    public function test_two_workers_starting_at_once_keep_the_dates_of_both_attachments_every_time(): void
    {
        foreach ([false, true] as $nameDate) {
            for ($run = 0; $run < self::RACE_RUNS; $run++) {
                [$document, $a, $b] = $this->documentWithTwoPendingTexts($nameDate);

                $results = $this->concurrently('race', ['A' => $this->processes($a), 'B' => $this->processes($b)]);

                $this->assertComplete($document, $a, $b, $this->expected($nameDate), $results, "same start, run $run, date in the name: ".($nameDate ? 'yes' : 'no'));
            }
        }
    }

    public function test_the_web_renaming_the_document_while_a_worker_saves_a_text_keeps_every_date(): void
    {
        for ($run = 0; $run < self::RACE_RUNS; $run++) {
            $document = $this->document(false);
            $a = $this->storedFile($document, 'Faktura vystavena '.self::DATE_A.'.', 'text/plain', 'a.txt');
            $this->textFor($a);
            $b = $this->storedFile($document, 'Dodaci list', 'text/plain', 'b.txt');
            $this->textFor($b, ['status' => ExtractionStatus::Done, 'content' => 'Dodaci list ze dne '.self::DATE_B.'.', 'method' => 'text_layer', 'pages' => 1, 'attempts' => 1]);

            $results = $this->concurrently('race', ['worker' => $this->processes($a), 'web' => $this->renames($document)], ['web' => $run * 3]);

            $this->assertComplete($document, $a, $b, [self::DATE_A, self::DATE_B, self::DATE_RENAMED], $results, 'web +'.($run * 3)." ms, run $run");
            $this->assertSame('Doklad RUNDATES prejmenovany '.self::DATE_RENAMED, $document->refresh()->name);
        }
    }

    public function test_two_workers_saving_the_texts_of_two_documents_without_dates_never_deadlock(): void
    {
        foreach ([false, true] as $bounded) {
            $first = $this->document(false);
            $a = $this->storedFile($first, 'Faktura vystavena '.self::DATE_A.'.', 'text/plain', 'a.txt');
            $this->textFor($a);
            $second = $this->document(false);
            $b = $this->storedFile($second, 'Dodaci list ze dne '.self::DATE_B.'.', 'text/plain', 'b.txt');
            $this->textFor($b);
            if ($bounded) {
                $this->document(true);
            }

            $results = $this->concurrently('insertbarrier', ['A' => $this->processes($a), 'B' => $this->processes($b)]);

            $case = 'two documents, next dates row: '.($bounded ? 'yes' : 'no');
            $this->assertSame(['A' => null, 'B' => null], $results, "$case: no process failed (no deadlock).");
            $this->assertSame([self::DATE_A], $this->dates($first), "$case: dates of the first document.");
            $this->assertSame([self::DATE_B], $this->dates($second), "$case: dates of the second document.");
            foreach ([$a, $b] as $file) {
                $this->assertSame(ExtractionStatus::Done->value, DB::table('document_file_texts')->where('document_file_id', $file->id)->value('status'), "$case: text of file $file->id");
            }
        }
    }

    public function test_the_web_renaming_two_documents_with_dates_at_once_never_deadlocks(): void
    {
        foreach (['one old date' => [self::DATE_NAME], 'three old dates' => [self::DATE_NAME, '2026-03-04', '2026-03-05']] as $case => $old) {
            $first = $this->named('Doklad RUNDATES '.implode(' ', $old));
            $second = $this->named('Doklad RUNDATES '.implode(' ', $old));
            $this->assertSame($old, $this->dates($first), "$case: the dates of the old name are stored.");

            $results = $this->concurrently('insertbarrier', [
                'webA' => $this->renames($first, 'Doklad RUNDATES prejmenovany '.self::DATE_RENAMED),
                'webB' => $this->renames($second, 'Doklad RUNDATES prejmenovany '.self::DATE_A),
            ]);

            $this->assertSame(['webA' => null, 'webB' => null], $results, "$case: no process failed (no deadlock).");
            $this->assertSame([self::DATE_RENAMED], $this->dates($first), "$case: the old dates of the first document are replaced by a later one.");
            $this->assertSame([self::DATE_A], $this->dates($second), "$case: the old dates of the second document are replaced by an earlier one.");
        }
    }

    public function test_a_save_in_a_transaction_rebuilds_the_dates_after_the_commit_from_the_stored_row(): void
    {
        $document = $this->document(false);
        $stale = Document::query()->findOrFail($document->id);

        DB::transaction(function () use ($document, $stale) {
            DB::table('documents')->where('id', $document->id)->update(['name' => 'Doklad RUNDATES '.self::DATE_NAME]);
            $this->app->make(DocumentDates::class)->refresh($stale);
            $this->assertSame([], $this->dates($document), 'Nothing is rebuilt inside the saving transaction.');
        });

        $this->assertSame([self::DATE_NAME], $this->dates($document), 'After the commit, from the stored row, not from the stale model.');

        try {
            DB::transaction(function () use ($document) {
                DB::table('documents')->where('id', $document->id)->update(['name' => 'Doklad RUNDATES '.self::DATE_RENAMED]);
                $this->app->make(DocumentDates::class)->refresh($document);
                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame([self::DATE_NAME], $this->dates($document), 'A rolled back save rebuilds nothing.');

        $ghost = (new Document)->forceFill(['id' => $document->id + 1000, 'name' => 'Doklad '.self::DATE_A]);
        $this->app->make(DocumentDates::class)->refresh($ghost);
        $this->assertSame(0, DB::table('document_dates')->where('document_id', $ghost->id)->count(), 'A missing document is left alone.');
    }

    private function document(bool $nameDate): Document
    {
        return $this->named($nameDate ? 'Doklad RUNDATES '.self::DATE_NAME : 'Doklad RUNDATES bez data');
    }

    /**
     * A committed document with the given name; its dates are stored at once (no wrapping transaction).
     */
    private function named(string $name): Document
    {
        return Document::factory()->ownedBy($this->user)->create([
            'document_type_id' => $this->type->id,
            'type_version' => $this->type->version,
            'metadata' => ['invoice_number' => 'FV-1'],
            'name' => $name,
        ]);
    }

    /**
     * @return array{0: Document, 1: DocumentFile, 2: DocumentFile}
     */
    private function documentWithTwoPendingTexts(bool $nameDate): array
    {
        $document = $this->document($nameDate);
        $a = $this->storedFile($document, 'Faktura vystavena '.self::DATE_A.'.', 'text/plain', 'a.txt');
        $this->textFor($a);
        $b = $this->storedFile($document, 'Dodaci list ze dne '.self::DATE_B.'.', 'text/plain', 'b.txt');
        $this->textFor($b);

        return [$document, $a, $b];
    }

    /**
     * @return list<string>
     */
    private function expected(bool $nameDate): array
    {
        return $nameDate ? [self::DATE_A, self::DATE_B, self::DATE_NAME] : [self::DATE_A, self::DATE_B];
    }

    private function processes(DocumentFile $file): Closure
    {
        return fn () => $this->app->make(FileTextProcessor::class)->process($file->id);
    }

    private function renames(Document $document, string $name = 'Doklad RUNDATES prejmenovany '.self::DATE_RENAMED): Closure
    {
        return function () use ($document, $name) {
            $fresh = Document::query()->findOrFail($document->id);
            $request = Request::create('/api/documents/'.$fresh->id, 'PUT', server: ['REMOTE_ADDR' => '127.0.0.1']);
            $request->setUserResolver(fn () => $this->user);
            $this->app->make(DocumentUpdater::class)->update($request, $fresh, $name, $fresh->department_id, null);
        };
    }

    /**
     * Runs every action in a forked process with its own connection and returns the error of each (null = none).
     * Timings: "race" starts all at one moment (plus the given delays in ms); "readbarrier" lets each process, after
     * reading the texts of the document, wait for the other one to read them too; "hold" lets the first process, about
     * to commit the rebuilt dates, wait until the second one has read the texts, the second one starting only then;
     * "insertbarrier" starts both at one moment and lets each process, about to insert the dates of its document, wait
     * until the other one is about to insert too, so that both hold their locks of document_dates before either inserts.
     * A process blocked by the lock of the document never reaches the marker, so the waits end at their limit.
     *
     * @param  array<string, Closure>  $actions  exactly two
     * @param  array<string, int>  $delays
     * @return array<string, string|null>
     */
    private function concurrently(string $timing, array $actions, array $delays = []): array
    {
        $roles = array_keys($actions);
        $run = $this->sync.'/'.uniqid($timing.'-', true);
        File::ensureDirectoryExists($run);
        DB::purge();
        $start = microtime(true) + 0.4;
        $pids = [];

        foreach ($actions as $role => $action) {
            $other = $roles[0] === $role ? $roles[1] : $roles[0];
            $pid = pcntl_fork();
            if ($pid === -1) {
                $this->fail('pcntl_fork failed');
            }
            if ($pid === 0) {
                $error = null;
                try {
                    $this->timings($timing, $role, $other, $roles[0] === $role, $run);
                    if ($timing === 'hold' && $roles[0] !== $role) {
                        self::waitFor($run.'/'.$other.'.ready', 5.0);
                    } elseif (($at = $start + ($delays[$role] ?? 0) / 1000) > microtime(true)) {
                        time_sleep_until($at);
                    }
                    $action();
                } catch (Throwable $e) {
                    $error = $e::class.': '.substr($e->getMessage(), 0, 300);
                }
                file_put_contents($run.'/result-'.$role.'.json', (string) json_encode(['error' => $error]));
                posix_kill(posix_getpid(), SIGKILL);
            }
            $pids[$role] = $pid;
        }

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $results = [];
        foreach ($roles as $role) {
            $file = $run.'/result-'.$role.'.json';
            $results[$role] = is_file($file) ? json_decode((string) file_get_contents($file), true)['error'] : 'no result from the process';
        }

        return $results;
    }

    /**
     * The hooks of one forked process that force the timing.
     */
    private function timings(string $timing, string $role, string $other, bool $first, string $run): void
    {
        $rebuilt = false;
        DB::beforeExecuting(function (string $query) use ($timing, $role, $other, $run) {
            if ($timing === 'insertbarrier' && str_starts_with($query, 'insert into `document_dates`')) {
                touch($run.'/'.$role.'.insert');
                self::waitFor($run.'/'.$other.'.insert', self::WAIT_SECONDS);
            }
        });
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($timing, $role, $other, $run, &$rebuilt) {
            if (str_contains($query->sql, 'from `document_file_texts` as `t`')) {
                touch($run.'/'.$role.'.read');
                if ($timing === 'readbarrier') {
                    self::waitFor($run.'/'.$other.'.read', self::WAIT_SECONDS);
                }
            }
            if (str_contains($query->sql, '`document_dates`')) {
                $rebuilt = true;
            }
        });
        Event::listen(TransactionCommitting::class, function () use ($timing, $first, $role, $other, $run, &$rebuilt) {
            if ($timing === 'hold' && $first && $rebuilt) {
                $rebuilt = false;
                touch($run.'/'.$role.'.ready');
                if (self::waitFor($run.'/'.$other.'.read', self::WAIT_SECONDS)) {
                    usleep(1_000_000);
                }
            }
        });
    }

    private static function waitFor(string $marker, float $seconds): bool
    {
        $until = microtime(true) + $seconds;
        while (! is_file($marker)) {
            if (microtime(true) > $until) {
                return false;
            }
            usleep(5000);
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function dates(Document $document): array
    {
        return array_values(DB::table('document_dates')->where('document_id', $document->id)->orderBy('date')->pluck('date')->map(fn ($date) => substr((string) $date, 0, 10))->all());
    }

    /**
     * @param  list<string>  $expected
     * @param  array<string, string|null>  $results
     */
    private function assertComplete(Document $document, DocumentFile $a, DocumentFile $b, array $expected, array $results, string $case): void
    {
        sort($expected);
        $this->assertSame(array_fill_keys(array_keys($results), null), $results, "$case: no process failed (no deadlock).");
        $this->assertSame($expected, $this->dates($document), "$case: the dates of both attachments and of the name.");
        foreach ([$a, $b] as $file) {
            $this->assertSame(ExtractionStatus::Done->value, DB::table('document_file_texts')->where('document_file_id', $file->id)->value('status'), "$case: text of file $file->id");
        }
    }
}
