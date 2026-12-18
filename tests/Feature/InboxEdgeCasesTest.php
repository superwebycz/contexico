<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\Inbox\InboxConfig;
use App\Inbox\InboxImporter;
use App\Inbox\InboxScanner;
use App\Jobs\RetryInboxItem;
use App\Models\AuditEvent;
use App\Models\InboxItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\BuildsInbox;
use Tests\TestCase;

class InboxEdgeCasesTest extends TestCase
{
    use BuildsInbox, RefreshDatabase;

    public function test_same_rejected_file_dropped_again_reuses_its_failed_row(): void
    {
        $path = $this->dropFixture('program.exe', 'program.pdf');
        $mtime = (int) filemtime($path);
        $this->scan();
        $item = $this->onlyItem();
        $first = $item->archive_path;
        $this->dropFixture('program.exe', 'program.pdf');
        touch($this->inbox.'/program.pdf', $mtime);

        $this->scan();

        $this->assertSame(1, InboxItem::query()->count(), 'No duplicate row for the same name, size and mtime.');
        $item->refresh();
        $this->assertSame(InboxError::UnsupportedType, $item->error_code);
        $this->assertNotSame($first, $item->archive_path);
        $this->assertCount(2, glob($this->inbox.'/_odmitnuto/*/*/*_program.pdf') ?: []);
    }

    public function test_archived_file_that_cannot_be_read_ends_as_unreadable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores permissions');
        }
        $this->drop('a.txt', 'obsah');
        $this->fs->before = function (string $operation, string $path) {
            if ($operation === 'rename') {
                $this->fs->before = null;
            }
        };
        $this->scan();
        $item = $this->onlyItem();
        chmod($this->processed($item), 0000);
        $item->forceFill(['status' => InboxItemStatus::Importing])->save();

        $this->travel(11)->minutes();
        $this->scan();
        chmod($this->processed($item), 0644);

        $this->assertSame(InboxError::Unreadable, $item->refresh()->error_code);
    }

    public function test_failure_inside_the_final_transaction_is_unexpected_and_the_stored_copy_is_discarded(): void
    {
        $this->app->instance(AuditLog::class, new class extends AuditLog
        {
            public function recordInbox(?Request $request, AuditEventType $event, InboxItem $item, array $context = []): AuditEvent
            {
                if ($event === AuditEventType::InboxItemImported) {
                    throw new RuntimeException('database gone');
                }

                return parent::recordInbox($request, $event, $item, $context);
            }
        });
        $this->drop('a.txt', 'obsah');

        $this->scan();

        $item = $this->onlyItem();
        $this->assertSame(InboxError::Unexpected, $item->error_code);
        $this->assertNull($item->storage_key);
        $this->assertSame([], Storage::disk('documents')->allFiles());
        $this->assertFileExists($this->processed($item));
    }

    public function test_rejected_file_stays_in_the_processed_archive_when_it_cannot_be_moved_on(): void
    {
        $this->dropFixture('program.exe', 'program.pdf');
        $this->fs->before = function (string $operation, string $path) {
            if ($operation === 'rename' && str_contains($path, '/_zpracovano/')) {
                $this->fs->renameFails = true;
                $this->fs->copyFails = true;
            }
        };

        $this->scan();

        $item = $this->onlyItem();
        $this->assertSame(InboxError::UnsupportedType, $item->error_code);
        $this->assertSame(InboxItem::ARCHIVE_PROCESSED, $item->archive_kind);
        $this->assertFileExists($this->processed($item));
    }

    public function test_verified_copy_that_cannot_get_its_final_name_is_removed_and_the_source_stays(): void
    {
        $this->fs->renameFails = true;
        $this->fs->partRenameFails = true;
        $this->drop('a.txt', 'obsah');

        $this->scan();

        $this->assertSame(InboxItemStatus::Importing, $this->onlyItem()->status);
        $this->assertSame(['a.txt'], $this->tree());
    }

    public function test_stability_check_waits_between_the_two_checks(): void
    {
        config(['contexico.inbox.stability_check_ms' => 5]);
        $this->drop('a.txt', 'obsah');

        $this->assertSame(1, $this->scan()['imported']);
    }

    public function test_retry_job_leaves_the_item_for_the_next_scan_when_the_lock_is_busy(): void
    {
        $this->drop('a.txt', 'obsah');
        $this->scan();
        $item = $this->onlyItem();
        $item->forceFill(['status' => InboxItemStatus::Importing])->save();
        $lock = InboxScanner::lock();
        $lock->get();

        config(['contexico.inbox.retry_lock_wait_seconds' => 0]);
        (new RetryInboxItem($item->id))->handle($this->app->make(InboxImporter::class));

        $this->assertSame(InboxItemStatus::Importing, $item->refresh()->status);
        $lock->release();
    }

    public function test_command_reports_a_running_scan_and_a_configuration_error(): void
    {
        $lock = InboxScanner::lock();
        $lock->get();
        Artisan::call('contexico:inbox-scan');
        $this->assertStringContainsString('already running', Artisan::output());
        $lock->release();

        config(['contexico.inbox.path' => 'relativni']);
        Artisan::call('contexico:inbox-scan');
        $this->assertStringContainsString('configuration is invalid', Artisan::output());
    }

    public function test_archives_on_another_filesystem_produce_a_warning(): void
    {
        config(['contexico.inbox.processed_path' => '/dev/shm/contexico-'.getmypid()]);
        @mkdir('/dev/shm/contexico-'.getmypid());
        $this->beforeApplicationDestroyed(fn () => @rmdir('/dev/shm/contexico-'.getmypid()));

        $config = $this->app->make(InboxConfig::class);

        if ($this->fs->device('/dev/shm') === $this->fs->device($this->inbox)) {
            $this->markTestSkipped('/dev/shm is on the same filesystem');
        }
        $this->assertContains(['target' => 'processed', 'code' => 'other_filesystem'], $config->warnings());
    }

    public function test_scopes_hide_every_item_from_a_guest(): void
    {
        $this->drop('a.txt', 'obsah');
        $this->scan();

        $this->assertSame(0, InboxItem::query()->visibleTo(null)->count());
        $this->assertSame(0, InboxItem::query()->visibleTo(User::factory()->create())->count());
    }
}
