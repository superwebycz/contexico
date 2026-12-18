<?php

namespace Tests\Feature;

use App\Documents\FileTypes;
use App\Storage\DocumentStorage;
use App\Storage\FilesystemDocumentStorage;
use App\Storage\StorageUnavailableException;
use App\Storage\StoredFileMissing;
use App\Storage\ThumbnailStorage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use RuntimeException;
use Tests\Fakes\CrashingDocumentStorage;
use Tests\Fakes\FailingDocumentStorage;
use Tests\Fakes\RecordingDocumentStorage;
use Tests\TestCase;

class DocumentStorageTest extends TestCase
{
    private function source(string $content = 'data'): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'dms');
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * A stubbed disk with only the directory ab in its root and no file: the root and ab exist and can be listed,
     * unless $case breaks one of these checks.
     */
    private function stubDisk(string $case = ''): Filesystem&Stub
    {
        $disk = $this->createStub(Filesystem::class);
        $denied = fn (string $location) => UnableToListContents::atLocation($location, false, new RuntimeException('Permission denied'));

        if ($case === 'exists fails') {
            $disk->method('exists')->willThrowException(new RuntimeException('down'));
        } else {
            $disk->method('exists')->willReturnCallback(fn (string $path) => $path === '' ? $case !== 'root missing' : $path === 'ab');
        }
        if ($case === 'root unreadable') {
            $disk->method('directories')->willThrowException($denied(''));
        } else {
            $disk->method('directories')->willReturn(['ab']);
        }
        if ($case === 'parent unreadable') {
            $disk->method('files')->willThrowException($denied('ab'));
        } else {
            $disk->method('files')->willReturn([]);
        }

        return $disk;
    }

    /**
     * A local disk in a temporary directory, for the permission cases of milestone 29 (T2, part 0 item 7); root
     * ignores chmod, so the test is skipped there. The directory is unlocked and removed after the test.
     *
     * @return array{Filesystem, string}
     */
    private function realDisk(): array
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod blocks nothing for root.');
        }

        $root = storage_path('framework/testing/storage-'.getmypid().'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($root);
        $this->beforeApplicationDestroyed(function () use ($root) {
            foreach ([$root, $root.'-away'] as $path) {
                self::unlock($path);
                File::deleteDirectory($path);
            }
        });

        return [Storage::build([...config('filesystems.disks.documents'), 'root' => $root]), $root];
    }

    private static function unlock(string $path): void
    {
        if (! file_exists($path)) {
            return;
        }

        chmod($path, is_dir($path) ? 0755 : 0644);

        foreach (is_dir($path) ? array_diff(scandir($path) ?: [], ['.', '..']) : [] as $entry) {
            self::unlock($path.'/'.$entry);
        }
    }

    /**
     * @param  callable(): mixed  $call
     */
    private function assertUnavailable(callable $call, string $case): void
    {
        try {
            $call();
            $this->fail("$case: expected StorageUnavailableException");
        } catch (StorageUnavailableException $e) {
            $this->assertNotInstanceOf(StoredFileMissing::class, $e, $case);
        }
    }

    /**
     * @param  callable(): mixed  $call
     */
    private function assertMissing(callable $call, string $case): void
    {
        try {
            $call();
            $this->fail("$case: expected StoredFileMissing");
        } catch (StoredFileMissing) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_container_resolves_the_configured_disk(): void
    {
        Storage::fake('documents');

        $storage = app(DocumentStorage::class);
        $storage->put('ab/key', $this->source('hello'));

        $this->assertInstanceOf(FilesystemDocumentStorage::class, $storage);
        $this->assertSame('hello', Storage::disk('documents')->get('ab/key'));
        $this->assertSame('hello', stream_get_contents($storage->readStream('ab/key')));
        $storage->delete('ab/key');
        Storage::disk('documents')->assertMissing('ab/key');
    }

    public function test_documents_disk_root_can_be_configured_and_defaults_outside_public(): void
    {
        $this->assertSame(storage_path('app/documents'), config('filesystems.disks.documents.root'));
        $this->assertTrue(config('filesystems.disks.documents.throw'));
    }

    public function test_tests_never_write_documents_to_the_disk_of_the_dev_instance(): void
    {
        $root = Storage::disk('documents')->path('');
        $this->assertTrue(str_starts_with($root, storage_path('framework/testing/disks')), 'tests/TestCase fakes the documents disk for every test.');

        $key = 'zz/'.Str::uuid()->toString();
        app(DocumentStorage::class)->put($key, $this->source('probe'));

        Storage::disk('documents')->assertExists($key);
        $this->assertFileDoesNotExist(storage_path('app/documents/'.$key));
    }

    public function test_write_failure_is_reported_as_unavailable_storage(): void
    {
        $disk = $this->createMock(Filesystem::class);
        $disk->expects($this->once())->method('writeStream')->willThrowException(UnableToWriteFile::atLocation('k'));

        $this->expectException(StorageUnavailableException::class);
        (new FilesystemDocumentStorage($disk))->put('k', $this->source());
    }

    public function test_write_returning_false_is_reported_as_unavailable_storage(): void
    {
        $disk = $this->createMock(Filesystem::class);
        $disk->expects($this->once())->method('writeStream')->willReturn(false);

        $this->expectException(StorageUnavailableException::class);
        (new FilesystemDocumentStorage($disk))->put('k', $this->source());
    }

    public function test_unreadable_source_file_is_reported_and_nothing_is_written(): void
    {
        $disk = $this->createMock(Filesystem::class);
        $disk->expects($this->never())->method('writeStream');

        $this->expectException(StorageUnavailableException::class);
        (new FilesystemDocumentStorage($disk))->put('k', '/nonexistent/'.uniqid().'.pdf');
    }

    public function test_a_missing_object_is_reported_as_a_missing_file(): void
    {
        $failing = $this->stubDisk();
        $failing->method('readStream')->willThrowException(UnableToReadFile::fromLocation('ab/k'));
        $missing = $this->stubDisk();
        $missing->method('readStream')->willReturn(null);
        $noParent = $this->stubDisk();
        $noParent->method('readStream')->willReturn(null);

        foreach ([['ab/k', $failing], ['ab/k', $missing], ['k', $noParent]] as [$key, $disk]) {
            try {
                (new FilesystemDocumentStorage($disk))->readStream($key);
                $this->fail('Expected StoredFileMissing');
            } catch (StoredFileMissing $e) {
                $this->assertSame(410, $e->getCode());
                $this->assertSame('The stored file is missing.', $e->getMessage());
            }
        }
    }

    public function test_a_read_failure_of_an_existing_file_is_reported_as_unavailable_storage(): void
    {
        $disk = $this->createStub(Filesystem::class);
        $disk->method('readStream')->willThrowException(UnableToReadFile::fromLocation('ab/k'));
        $disk->method('exists')->willReturn(true);

        try {
            (new FilesystemDocumentStorage($disk))->readStream('ab/k');
            $this->fail('Expected StorageUnavailableException');
        } catch (StorageUnavailableException $e) {
            $this->assertNotInstanceOf(StoredFileMissing::class, $e);
            $this->assertSame(503, $e->getCode());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unreachableFiles(): array
    {
        return [
            'the root is missing' => ['root missing'],
            'the root cannot be listed' => ['root unreadable'],
            'the parent directory cannot be listed' => ['parent unreadable'],
            'the existence check fails' => ['exists fails'],
        ];
    }

    #[DataProvider('unreachableFiles')]
    public function test_a_file_that_cannot_be_reached_is_never_reported_as_missing(string $case): void
    {
        $disk = $this->stubDisk($case);
        $disk->method('readStream')->willThrowException(UnableToReadFile::fromLocation('ab/k'));
        $disk->method('size')->willThrowException(UnableToRetrieveMetadata::fileSize('ab/k'));
        $disk->method('lastModified')->willThrowException(UnableToRetrieveMetadata::lastModified('ab/k'));
        $storage = new FilesystemDocumentStorage($disk);

        $this->assertUnavailable(fn () => $storage->readStream('ab/k'), "$case, read");
        $this->assertUnavailable(fn () => $storage->size('ab/k'), "$case, size");
        $this->assertUnavailable(fn () => $storage->lastModified('ab/k'), "$case, time");
    }

    public function test_new_methods_read_and_list_the_fake_disk_without_the_quarantine(): void
    {
        $storage = app(DocumentStorage::class);
        $disk = Storage::disk('documents');
        $disk->put('ab/one', 'hello');
        $disk->put('ab/deep/two', 'xy');
        $disk->put('cd/three', 'z');
        $disk->put('root-file', 'r');
        $disk->put(DocumentStorage::QUARANTINE.'/2026-11-25/ab/old', 'q');

        $this->assertTrue($storage->exists('ab/one'));
        $this->assertFalse($storage->exists('ab/none'));
        $this->assertSame(5, $storage->size('ab/one'));
        $this->assertNull($storage->size('ab/none'));
        $this->assertNull($storage->size('ef/none'), 'A missing directory means a missing file.');
        $this->assertSame($disk->lastModified('ab/one'), $storage->lastModified('ab/one'));
        $this->assertNull($storage->lastModified('ab/none'));
        $this->assertSame(['ab/deep/two', 'ab/one'], [...$storage->keys('ab')]);
        $this->assertSame(['ab/one'], [...$storage->keys('ab', false)]);
        $this->assertSame(['root-file'], [...$storage->keys('', false)]);
        $this->assertSame(['ab/deep/two', 'ab/one', 'cd/three', 'root-file'], [...$storage->keys('')], 'The quarantine is never listed.');
        $this->assertSame([], [...$storage->keys(DocumentStorage::QUARANTINE)]);
        $this->assertSame([], [...$storage->keys('ef')], 'A missing directory lists nothing.');
        $directories = [...$storage->directories()];
        sort($directories);
        $this->assertSame(['ab', 'cd'], $directories);
    }

    public function test_move_renames_inside_the_disk_and_never_overwrites(): void
    {
        $storage = app(DocumentStorage::class);
        $disk = Storage::disk('documents');
        $disk->put('ab/one', 'hello');
        $disk->put('ab/two', 'other');

        $storage->move('ab/one', DocumentStorage::QUARANTINE.'/2026-11-25/ab/one');

        $disk->assertMissing('ab/one');
        $this->assertSame('hello', $disk->get(DocumentStorage::QUARANTINE.'/2026-11-25/ab/one'));
        try {
            $storage->move('ab/two', DocumentStorage::QUARANTINE.'/2026-11-25/ab/one');
            $this->fail('A move never overwrites.');
        } catch (InvalidArgumentException) {
            $this->assertSame('hello', Storage::disk('documents')->get(DocumentStorage::QUARANTINE.'/2026-11-25/ab/one'));
            $this->assertSame('other', $disk->get('ab/two'));
        }
        $this->assertMissing(fn () => $storage->move('ab/none', 'ab/elsewhere'), 'a missing source');
    }

    public function test_failures_of_the_new_methods_are_reported_as_unavailable_storage(): void
    {
        $disk = $this->createStub(Filesystem::class);
        $disk->method('exists')->willThrowException(new RuntimeException('down'));
        $disk->method('files')->willThrowException(new RuntimeException('down'));
        $disk->method('directories')->willThrowException(new RuntimeException('down'));
        $storage = new FilesystemDocumentStorage($disk);

        $this->assertUnavailable(fn () => $storage->exists('ab/k'), 'exists');
        $this->assertUnavailable(fn () => $storage->keys('ab'), 'keys');
        $this->assertUnavailable(fn () => $storage->directories(), 'directories');
        $this->assertUnavailable(fn () => $storage->move('ab/k', 'cd/k'), 'move');

        $moving = $this->stubDisk();
        $moving->method('move')->willReturn(false);
        $this->assertMissing(fn () => (new FilesystemDocumentStorage($moving))->move('ab/k', 'cd/k'), 'a move that returns false for a missing source');
        $vanishing = $this->createStub(Filesystem::class);
        $sourceChecks = 0;
        $vanishing->method('exists')->willReturnCallback(function (string $path) use (&$sourceChecks) {
            return match ($path) {
                '', 'ab' => true,
                'ab/k' => ++$sourceChecks === 1,
                default => false,
            };
        });
        $vanishing->method('directories')->willReturn(['ab']);
        $vanishing->method('files')->willReturn([]);
        $vanishing->method('move')->willReturn(false);
        $this->assertMissing(fn () => (new FilesystemDocumentStorage($vanishing))->move('ab/k', 'cd/k'), 'a source that vanished during the move');
        $broken = $this->createStub(Filesystem::class);
        $broken->method('exists')->willReturnCallback(fn (string $path) => $path === 'ab/k');
        $broken->method('move')->willThrowException(new RuntimeException('read-only file system'));
        $this->assertUnavailable(fn () => (new FilesystemDocumentStorage($broken))->move('ab/k', 'cd/k'), 'a failed move of an existing file');
    }

    public function test_on_a_real_disk_only_a_missing_file_or_directory_is_missing(): void
    {
        [$disk, $root] = $this->realDisk();
        $storage = new FilesystemDocumentStorage($disk);
        foreach (['ab/ok', 'ab/locked', 'ef/inner'] as $key) {
            $disk->put($key, 'hello');
        }

        $this->assertMissing(fn () => $storage->readStream('ab/none'), 'a missing file');
        $this->assertNull($storage->size('ab/none'));
        $this->assertNull($storage->lastModified('ab/none'));
        $this->assertMissing(fn () => $storage->readStream('cd/none'), 'a missing directory');
        $this->assertNull($storage->size('cd/none'));
        $this->assertSame([], [...$storage->keys('cd')]);

        chmod($root.'/ab/locked', 0000);
        $this->assertTrue($storage->exists('ab/locked'));
        $this->assertSame(5, $storage->size('ab/locked'), 'The size of an unreadable file is known; reading it fails.');
        $this->assertIsInt($storage->lastModified('ab/locked'));
        $this->assertUnavailable(fn () => $storage->readStream('ab/locked'), 'a file with mode 000');

        chmod($root.'/ef', 0000);
        $this->assertFalse($storage->exists('ef/inner'), 'On a local disk exists() hides a file in an unreadable directory.');
        $this->assertUnavailable(fn () => $storage->readStream('ef/inner'), 'a directory with mode 000, read');
        $this->assertUnavailable(fn () => $storage->size('ef/inner'), 'a directory with mode 000, size');
        $this->assertUnavailable(fn () => $storage->lastModified('ef/inner'), 'a directory with mode 000, time');
        $this->assertUnavailable(fn () => $storage->keys('ef'), 'a directory with mode 000, listing');
        chmod($root.'/ef', 0755);

        chmod($root, 0000);
        $this->assertUnavailable(fn () => $storage->readStream('ab/ok'), 'a root with mode 000, read');
        $this->assertUnavailable(fn () => $storage->size('ab/ok'), 'a root with mode 000, size');
        $this->assertUnavailable(fn () => $storage->directories(), 'a root with mode 000, listing');
        chmod($root, 0755);

        rename($root, $root.'-away');
        $this->assertUnavailable(fn () => $storage->readStream('ab/ok'), 'a root that vanished, read');
        $this->assertUnavailable(fn () => $storage->size('ab/ok'), 'a root that vanished, size');
        $this->assertSame([], [...$storage->keys('ab')], 'A vanished root lists nothing; the archive check tells it apart by the root.');
        $this->assertSame([], [...$storage->directories()]);
        rename($root.'-away', $root);

        $this->assertSame('hello', stream_get_contents($storage->readStream('ab/ok')));
    }

    public function test_on_a_real_disk_a_move_creates_the_target_directory(): void
    {
        [$disk, $root] = $this->realDisk();
        $storage = new FilesystemDocumentStorage($disk);
        $disk->put('ab/old', 'orphan');

        $storage->move('ab/old', DocumentStorage::QUARANTINE.'/2026-11-25/ab/old');

        $this->assertFileDoesNotExist($root.'/ab/old');
        $this->assertSame('orphan', file_get_contents($root.'/'.DocumentStorage::QUARANTINE.'/2026-11-25/ab/old'));
        $this->assertSame(['ab'], [...$storage->directories()]);
    }

    public function test_on_a_real_disk_a_move_tells_an_outage_from_a_missing_source_and_never_recreates_the_root(): void
    {
        [$disk, $root] = $this->realDisk();
        $storage = new FilesystemDocumentStorage($disk);
        foreach (['ab/ok', 'ef/inner'] as $key) {
            $disk->put($key, 'hello');
        }
        $target = fn (string $key) => DocumentStorage::QUARANTINE.'/2026-11-25/'.$key;

        $this->assertMissing(fn () => $storage->move('ab/none', $target('ab/none')), 'a missing source');
        $this->assertMissing(fn () => $storage->move('cd/none', $target('cd/none')), 'a source in a missing directory');

        chmod($root.'/ef', 0000);
        $this->assertUnavailable(fn () => $storage->move('ef/inner', $target('ef/inner')), 'a source in a directory with mode 000');
        chmod($root.'/ef', 0755);

        chmod($root, 0000);
        $this->assertUnavailable(fn () => $storage->move('ab/ok', $target('ab/ok')), 'a root with mode 000');
        chmod($root, 0755);

        rename($root, $root.'-away');
        $this->assertUnavailable(fn () => $storage->move('ab/ok', $target('ab/ok')), 'a root that vanished');
        $this->assertDirectoryDoesNotExist($root, 'A move never recreates a vanished root.');
        rename($root.'-away', $root);

        $this->assertSame('hello', $disk->get('ab/ok'));
        $this->assertSame('hello', $disk->get('ef/inner'));
        $this->assertDirectoryDoesNotExist($root.'/'.DocumentStorage::QUARANTINE, 'A move of a source that cannot be reached creates no directory.');
    }

    public function test_thumbnail_storage_reads_sizes_and_lists_like_the_document_storage(): void
    {
        $thumbnails = app(ThumbnailStorage::class);
        Storage::disk((string) config('contexico.thumbnails.disk'))->put('documents/7.png', 'image');
        Storage::disk((string) config('contexico.thumbnails.disk'))->put('inbox/3.png', 'img');

        $this->assertSame(5, $thumbnails->size('documents/7.png'));
        $this->assertNull($thumbnails->size('documents/8.png'));
        $this->assertSame(['documents/7.png'], [...$thumbnails->keys('documents')]);
        $this->assertSame(['documents/7.png', 'inbox/3.png'], [...$thumbnails->keys('')]);
        $this->assertSame([], [...$thumbnails->keys('', false)]);
        $directories = [...$thumbnails->directories()];
        sort($directories);
        $this->assertSame(['documents', 'inbox'], $directories);

        [$disk, $root] = $this->realDisk();
        $real = new ThumbnailStorage($disk);
        $disk->put('documents/1.png', 'image');
        chmod($root.'/documents', 0000);
        $this->assertUnavailable(fn () => $real->size('documents/1.png'), 'thumbnails, a directory with mode 000');
        $this->assertUnavailable(fn () => $real->keys('documents'), 'thumbnails, listing a directory with mode 000');
        chmod($root, 0000);
        $this->assertUnavailable(fn () => $real->directories(), 'thumbnails, a root with mode 000');
    }

    public function test_the_doubles_of_the_storage_fail_record_and_pass_on(): void
    {
        $failing = new FailingDocumentStorage;
        foreach (['put' => fn () => $failing->put('k', 'p'), 'readStream' => fn () => $failing->readStream('k'), 'delete' => fn () => $failing->delete('k'), 'exists' => fn () => $failing->exists('k'), 'size' => fn () => $failing->size('k'), 'lastModified' => fn () => $failing->lastModified('k'), 'keys' => fn () => $failing->keys(''), 'directories' => fn () => $failing->directories(), 'move' => fn () => $failing->move('a', 'b')] as $method => $call) {
            $this->assertUnavailable($call, "FailingDocumentStorage::$method");
        }

        $alone = new RecordingDocumentStorage;
        $alone->put('ab/k', $this->source());
        $alone->delete('ab/k');
        $alone->move('ab/k', 'cd/k');
        $this->assertFalse($alone->exists('ab/k'));
        $this->assertNull($alone->size('ab/k'));
        $this->assertNull($alone->lastModified('ab/k'));
        $this->assertSame([], [...$alone->keys('ab')]);
        $this->assertSame([], [...$alone->directories()]);
        $this->assertUnavailable(fn () => $alone->readStream('ab/k'), 'RecordingDocumentStorage alone');
        $this->assertSame([['ab/k'], ['ab/k'], [['ab/k', 'cd/k']]], [$alone->written, $alone->deleted, $alone->moved]);

        $recording = new RecordingDocumentStorage(app(DocumentStorage::class));
        $recording->put('ab/k', $this->source('hello'));
        $this->assertTrue($recording->exists('ab/k'));
        $this->assertSame(5, $recording->size('ab/k'));
        $this->assertIsInt($recording->lastModified('ab/k'));
        $this->assertSame(['ab/k'], [...$recording->keys('ab')]);
        $this->assertSame(['ab'], [...$recording->directories()]);
        $this->assertSame('hello', stream_get_contents($recording->readStream('ab/k')));
        $recording->move('ab/k', 'cd/k');
        $recording->delete('cd/k');
        Storage::disk('documents')->assertMissing(['ab/k', 'cd/k']);
        $this->assertSame(['put', 'exists', 'size', 'lastModified', 'keys', 'directories', 'readStream', 'move', 'delete'], $recording->calls);

        $this->expectException(RuntimeException::class);
        (new CrashingDocumentStorage)->put('ab/k', $this->source());
    }

    public function test_delete_failure_is_reported_as_unavailable_storage(): void
    {
        $disk = $this->createMock(Filesystem::class);
        $disk->method('delete')->willThrowException(new RuntimeException('down'));

        $this->expectException(StorageUnavailableException::class);
        (new FilesystemDocumentStorage($disk))->delete('k');
    }

    public function test_exception_renders_generic_json_without_internal_details(): void
    {
        $response = (new StorageUnavailableException(new RuntimeException('/secret/path down')))->render();

        $this->assertSame(503, $response?->getStatusCode());
        $this->assertSame(['message' => 'File storage is unavailable.'], $response->getData(true));
    }

    public function test_a_missing_file_renders_410_with_its_code_and_the_external_api_renders_both_itself(): void
    {
        $response = (new StoredFileMissing(new RuntimeException('/secret/path gone')))->render();
        $this->assertSame(410, $response?->getStatusCode());
        $this->assertSame(['message' => 'The stored file is missing.', 'code' => 'file_missing'], $response->getData(true));

        $web = Request::create('/api/documents/1/files/2');
        $this->assertSame(410, (new StoredFileMissing)->render($web)?->getStatusCode());
        $this->assertSame(503, (new StorageUnavailableException)->render($web)?->getStatusCode());

        $external = Request::create('/api/ext/v1/documents/1/files/2/download');
        $this->assertNull((new StoredFileMissing)->render($external));
        $this->assertNull((new StorageUnavailableException)->render($external));
    }

    public function test_file_types_map_extensions_and_detect_content(): void
    {
        $this->assertSame('jpg', FileTypes::extensionOf('photo.JPEG'));
        $this->assertSame('pdf', FileTypes::extensionOf('a.b.PDF'));
        $this->assertSame('', FileTypes::extensionOf('README'));
        $this->assertSame('application/pdf', FileTypes::detectMimeType(base_path('tests/Fixtures/files/sample.pdf')));
        $this->assertTrue(FileTypes::contentMatchesExtension('image/png', 'png'));
        $this->assertFalse(FileTypes::contentMatchesExtension('image/png', 'exe'));
        $this->assertSame(['pdf', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'png', 'jpg', 'txt'], FileTypes::allowed());
    }
}
