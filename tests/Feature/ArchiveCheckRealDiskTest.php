<?php

namespace Tests\Feature;

use App\Models\ArchiveCheckRun;
use App\Storage\DocumentStorage;
use App\Storage\FilesystemDocumentStorage;
use App\System\ArchiveCheck;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsArchive;
use Tests\Fakes\ScriptedDocumentStorage;
use Tests\TestCase;

/**
 * Milestone 29, part B (T4, part 0 item 7): the archive check on a real local disk in a temporary directory, where
 * permissions matter. A root that cannot be read or that vanished gives one finding storage_unavailable and no
 * file_missing; a subdirectory that cannot be listed gives one summary finding and the check goes on; a file that
 * exists but cannot be read is file_unreadable. Root ignores chmod, so these tests are skipped there.
 */
class ArchiveCheckRealDiskTest extends TestCase
{
    use BuildsArchive, RefreshDatabase;

    private string $root;

    private Filesystem $disk;

    protected function setUp(): void
    {
        parent::setUp();
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod blocks nothing for root.');
        }
        config(['contexico.inbox.enabled' => false, 'contexico.thumbnails.enabled' => false]);

        $this->root = storage_path('framework/testing/archive-'.getmypid().'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->root);
        $root = $this->root;
        $this->beforeApplicationDestroyed(function () use ($root) {
            foreach ([$root, $root.'-away'] as $path) {
                if (file_exists($path)) {
                    exec('chmod -R u+rwx '.escapeshellarg($path));
                    File::deleteDirectory($path);
                }
            }
        });
        $this->disk = Storage::build([...config('filesystems.disks.documents'), 'root' => $this->root]);
        $this->app->instance(DocumentStorage::class, new FilesystemDocumentStorage($this->disk));
    }

    /**
     * Two attachments in ab/ and one in cd/, stored on the real disk.
     *
     * @return array{int, int, int}
     */
    private function archive(): array
    {
        $ids = [];
        foreach (['ab' => 'first', 'cd' => 'second', 'ab2' => 'third'] as $prefix => $content) {
            $key = $this->archiveKey(substr($prefix, 0, 2));
            $this->disk->put($key, $content);
            $ids[] = $this->attachment($content, stored: false, key: $key);
        }

        return [$ids[0], $ids[1], $ids[2]];
    }

    public function test_a_root_that_cannot_be_read_or_vanished_gives_one_finding_and_no_missing_file(): void
    {
        $this->archive();

        chmod($this->root, 0000);
        $locked = $this->runCheck();
        chmod($this->root, 0755);
        $this->assertSame(['storage_unavailable' => ['error' => 3]], $this->kinds($locked));
        $this->assertSame(['storage_unavailable/error/-/-/-/-'], $this->findingsOf($locked));
        $this->assertSame(0, $locked->files_done);

        rename($this->root, $this->root.'-away');
        $vanished = $this->runCheck();
        rename($this->root.'-away', $this->root);
        $this->assertSame(['storage_unavailable' => ['error' => 3]], $this->kinds($vanished));
        $this->assertSame(['storage_unavailable/error/-/-/-/-'], $this->findingsOf($vanished));

        $this->assertSame([], $this->kinds($this->runCheck()), 'Back in place, the archive is whole.');
    }

    public function test_a_subdirectory_that_cannot_be_listed_gives_one_finding_and_the_check_goes_on(): void
    {
        [, $second] = $this->archive();
        $this->disk->put('ab/orphan', 'orphan');
        touch($this->root.'/ab/orphan', time() - 7200);
        DB::table('document_files')->where('id', $second)->update(['size' => 99]);

        chmod($this->root.'/ab', 0000);
        $run = $this->runCheck(0);
        chmod($this->root.'/ab', 0755);

        $this->assertSame(['file_size' => ['error' => 1], 'storage_unavailable' => ['error' => 2]], $this->kinds($run), 'The keys of ab are neither missing nor are its files orphans.');
        $this->assertEqualsCanonicalizing(["file_size/error/$second/-/99/6", 'storage_unavailable/error/-/-/-/-'], $this->findingsOf($run));
    }

    public function test_the_content_verification_adds_nothing_for_a_subdirectory_the_light_phase_could_not_list(): void
    {
        [$first, $second, $third] = $this->archive();

        chmod($this->root.'/ab', 0000);
        $run = $this->runCheck();
        chmod($this->root.'/ab', 0755);

        $this->assertSame(ArchiveCheckRun::DONE, $run->status);
        $this->assertSame(['storage_unavailable' => ['error' => 2]], $this->kinds($run), 'The files of ab are not reported again as unreadable, one by one.');
        $this->assertSame(['storage_unavailable/error/-/-/-/-'], $this->findingsOf($run));
        $this->assertSame([3, 3], [$run->files_done, $run->files_total]);
        $this->assertNotNull(DB::table('document_files')->where('id', $second)->value('verified_at'), 'The other subdirectories are verified.');
        $this->assertSame(0, DB::table('document_files')->whereIn('id', [$first, $third])->whereNotNull('verified_at')->count(), 'A file that could not be read is first again the next night.');
    }

    public function test_storage_lost_during_the_content_verification_gives_one_summary_finding(): void
    {
        [$first, $second, $third] = $this->archive();
        $storage = new ScriptedDocumentStorage(new FilesystemDocumentStorage($this->disk));
        $this->app->instance(DocumentStorage::class, $storage);
        $storage->before = function (string $method, string $key) {
            if ($method === 'readStream' && str_starts_with($key, 'ab/') && fileperms($this->root.'/ab') & 0700) {
                chmod($this->root.'/ab', 0000);
            }
        };

        $directory = $this->runCheck();
        chmod($this->root.'/ab', 0755);

        $this->assertSame(['storage_unavailable' => ['error' => 2]], $this->kinds($directory), 'A subdirectory lost during the verification: one finding with its keys.');
        $this->assertSame(['storage_unavailable/error/-/-/-/-'], $this->findingsOf($directory));
        $this->assertNotNull(DB::table('document_files')->where('id', $second)->value('verified_at'), 'The verification goes on in the other subdirectories.');
        $this->assertSame(0, DB::table('document_files')->whereIn('id', [$first, $third])->whereNotNull('verified_at')->count());

        $storage->before = function (string $method) {
            if ($method === 'readStream' && is_dir($this->root)) {
                rename($this->root, $this->root.'-away');
            }
        };
        $this->travel(1)->minutes();
        $root = $this->runCheck();
        rename($this->root.'-away', $this->root);

        $this->assertSame(ArchiveCheckRun::DONE, $root->status);
        $this->assertSame(['storage_unavailable' => ['error' => 3]], $this->kinds($root), 'The storage lost during the verification: one finding, no file reported one by one.');
        $this->assertSame(['storage_unavailable/error/-/-/-/-'], $this->findingsOf($root));
        $this->assertContains(ArchiveCheck::SKIPPED_CONTENT, (array) ($root->counts['skipped'] ?? []));
        $this->assertSame(1, $root->files_done, 'Without the root the verification ends.');
    }

    public function test_a_file_that_exists_but_cannot_be_read_is_unreadable(): void
    {
        [$first] = $this->archive();
        $key = (string) DB::table('document_files')->where('id', $first)->value('storage_key');

        chmod($this->root.'/'.$key, 0000);
        $run = $this->runCheck();
        chmod($this->root.'/'.$key, 0644);

        $this->assertSame(ArchiveCheckRun::DONE, $run->status);
        $this->assertSame(['file_unreadable' => ['error' => 1]], $this->kinds($run), 'Its size is known, so the light phase is silent; reading it fails.');
        $this->assertSame(["file_unreadable/error/$first/-/5/-"], $this->findingsOf($run));
        $this->assertNull(DB::table('document_files')->where('id', $first)->value('verified_at'));
        $this->assertSame(2, DB::table('document_files')->whereNotNull('verified_at')->count());
    }
}
