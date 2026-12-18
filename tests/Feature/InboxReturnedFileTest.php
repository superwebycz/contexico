<?php

namespace Tests\Feature;

use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\Models\InboxItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsInbox;
use Tests\TestCase;

/**
 * Assumption 14 of milestone 27: a file the import rejected because its type was not allowed, moved by the
 * administrator from the rejected archive back into the watched folder after the type became allowed.
 */
class InboxReturnedFileTest extends TestCase
{
    use BuildsInbox, RefreshDatabase;

    private string $rejectedFile;

    private InboxItem $rejected;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Carbon::setTestNow('2026-11-21 10:15:00');
        config(['contexico.documents.allowed_types' => ['pdf', 'xlsx', 'png', 'jpg', 'txt']]);
        $this->dropFixture('sample.docx', 'smlouva.docx');
        $this->scan();
        $this->rejected = $this->onlyItem();
        $this->rejectedFile = $this->inbox.'/_odmitnuto/'.$this->rejected->archive_path;
        $this->assertSame(InboxItemStatus::Failed, $this->rejected->status);
        $this->assertSame(InboxError::UnsupportedType, $this->rejected->error_code);
        $this->assertSame(InboxItem::ARCHIVE_REJECTED, $this->rejected->archive_kind);
        $this->assertFileExists($this->rejectedFile);

        Carbon::setTestNow('2026-11-21 11:30:00');
        config(['contexico.documents.allowed_types' => ['pdf', 'docx', 'xlsx', 'png', 'jpg', 'txt']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_file_moved_back_under_its_original_name_reuses_the_rejected_item(): void
    {
        $mtime = (int) filemtime($this->rejectedFile);
        rename($this->rejectedFile, $this->inbox.'/smlouva.docx');
        clearstatcache();
        $this->assertSame($mtime, (int) filemtime($this->inbox.'/smlouva.docx'), 'Moving keeps the modification time.');

        $summary = $this->scan();

        $item = $this->onlyItem();
        $this->assertSame(1, $summary['imported']);
        $this->assertSame($this->rejected->id, $item->id, 'Same name, size and modification time: the rejected row is taken over again.');
        $this->assertSame(InboxItemStatus::New, $item->status);
        $this->assertNull($item->error_code);
        $this->assertSame('smlouva.docx', $item->original_name);
        $this->assertSame(InboxItem::ARCHIVE_PROCESSED, $item->archive_kind);
        $this->assertSame(['_zpracovano/'.$item->archive_path], $this->tree());
    }

    public function test_file_moved_back_under_its_archive_name_becomes_a_new_item_and_the_rejected_one_stays(): void
    {
        $archiveName = basename($this->rejectedFile);
        rename($this->rejectedFile, $this->inbox.'/'.$archiveName);

        $summary = $this->scan();

        $this->assertSame(1, $summary['imported']);
        $this->assertSame(2, InboxItem::query()->count());
        $item = InboxItem::query()->whereKeyNot($this->rejected->id)->sole();
        $this->assertSame(InboxItemStatus::New, $item->status);
        $this->assertSame($archiveName, $item->original_name, 'The item keeps the archive prefix of date, time and random part.');
        $this->assertMatchesRegularExpression('#^20261121T\d{6}_[a-z0-9]{8}_smlouva\.docx$#', $item->original_name);
        $rejected = $this->rejected->refresh();
        $this->assertSame(InboxItemStatus::Failed, $rejected->status);
        $this->assertSame(InboxError::UnsupportedType, $rejected->error_code);
        $this->assertFileDoesNotExist($this->inbox.'/_odmitnuto/'.$rejected->archive_path);
        $this->assertSame(['_zpracovano/'.$item->archive_path], $this->tree());
    }

    public function test_file_copied_back_under_its_original_name_with_a_new_time_becomes_a_new_item(): void
    {
        copy($this->rejectedFile, $this->inbox.'/smlouva.docx');
        touch($this->inbox.'/smlouva.docx', Carbon::now()->getTimestamp() - 60);

        $summary = $this->scan();

        $this->assertSame(1, $summary['imported']);
        $this->assertSame(2, InboxItem::query()->count());
        $item = InboxItem::query()->whereKeyNot($this->rejected->id)->sole();
        $this->assertSame(InboxItemStatus::New, $item->status);
        $this->assertSame('smlouva.docx', $item->original_name);
        $this->assertSame(InboxItemStatus::Failed, $this->rejected->refresh()->status);
        $this->assertFileExists($this->rejectedFile, 'The copy leaves the rejected file in its archive.');
    }
}
