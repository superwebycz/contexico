<?php

namespace Tests\Concerns;

use App\Enums\InboxItemStatus;
use App\Inbox\InboxFilesystem;
use App\Inbox\InboxScanner;
use App\Models\InboxItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FaultyInboxFilesystem;

/**
 * Watched folder in a temporary directory with the archives in their default place inside it.
 */
trait BuildsInbox
{
    protected string $inbox;

    protected FaultyInboxFilesystem $fs;

    protected function setUpBuildsInbox(): void
    {
        Storage::fake('documents');
        $this->inbox = storage_path('framework/testing/inbox-'.getmypid().'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->inbox);
        config([
            'contexico.inbox.enabled' => true,
            'contexico.inbox.path' => $this->inbox,
            'contexico.inbox.processed_path' => '',
            'contexico.inbox.rejected_path' => '',
            'contexico.inbox.archive_depth' => 'month',
            'contexico.inbox.settle_seconds' => 0,
            'contexico.inbox.stability_check_ms' => 0,
            'contexico.inbox.batch_size' => 100,
        ]);
        $this->fs = new FaultyInboxFilesystem;
        $this->app->instance(InboxFilesystem::class, $this->fs);
        $this->beforeApplicationDestroyed(function () {
            @chmod($this->inbox, 0775);
            File::deleteDirectory($this->inbox);
        });
    }

    /**
     * @param  int  $age  seconds since the last modification, relative to the (possibly frozen) test clock
     */
    protected function drop(string $name, string $content, int $age = 120): string
    {
        $path = $this->inbox.'/'.$name;
        file_put_contents($path, $content);
        touch($path, Carbon::now()->getTimestamp() - $age);

        return $path;
    }

    protected function dropFixture(string $fixture, ?string $name = null, int $age = 120): string
    {
        return $this->drop($name ?? $fixture, (string) file_get_contents(base_path('tests/Fixtures/files/'.$fixture)), $age);
    }

    /**
     * @return array{result: string, imported: int, rejected: int, skipped: int, failed: int, pending: int, recovered: int}
     */
    protected function scan(?int $limit = null): array
    {
        return $this->app->make(InboxScanner::class)->run($limit);
    }

    /**
     * @return list<string> paths relative to the watched folder, sorted
     */
    protected function tree(): array
    {
        $files = array_map(fn (\SplFileInfo $file) => substr($file->getPathname(), strlen($this->inbox) + 1), File::allFiles($this->inbox, true));
        sort($files);

        return $files;
    }

    /**
     * @return list<string> names in the root of the watched folder
     */
    protected function rootFiles(): array
    {
        return array_values(array_filter($this->tree(), fn (string $path) => ! str_contains($path, '/')));
    }

    protected function processed(InboxItem $item): string
    {
        return $this->inbox.'/_zpracovano/'.$item->archive_path;
    }

    protected function onlyItem(): InboxItem
    {
        return InboxItem::query()->sole();
    }

    protected function newItem(string $name = 'faktura.pdf', string $fixture = 'sample.pdf'): InboxItem
    {
        $this->dropFixture($fixture, $name);
        $this->scan();

        $item = InboxItem::query()->where('original_name', $name)->latest('id')->firstOrFail();
        $this->assertSame(InboxItemStatus::New, $item->status);

        return $item;
    }
}
