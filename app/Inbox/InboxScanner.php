<?php

namespace App\Inbox;

use App\Enums\InboxItemStatus;
use App\Models\InboxItem;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One scan of the watched folder: only regular files directly in its root, never links or subdirectories,
 * at most one scan at a time (cache lock). Crash recovery of stale items runs first.
 */
class InboxScanner
{
    public const LOCK = 'contexico:inbox-scan';

    public const LAST_RUN = 'contexico:inbox-last-run';

    public const SCAN_STATE = 'contexico:inbox-scan-state';

    private const IGNORED_NAMES = ['thumbs.db', 'desktop.ini', '.ds_store'];

    private const IGNORED_SUFFIXES = ['.tmp', '.part', '.crdownload'];

    public function __construct(
        private readonly InboxConfig $config,
        private readonly InboxFilesystem $files,
        private readonly InboxImporter $importer,
    ) {}

    public static function lock(): Lock
    {
        return Cache::lock(self::LOCK, (int) config('contexico.inbox.lock_seconds'));
    }

    /**
     * @return array{result: string, imported: int, rejected: int, skipped: int, failed: int, pending: int, recovered: int}
     */
    public function run(?int $limit = null): array
    {
        $summary = ['result' => 'ok', 'imported' => 0, 'rejected' => 0, 'skipped' => 0, 'failed' => 0, 'pending' => 0, 'recovered' => 0];
        $lock = self::lock();

        if (! $lock->get()) {
            return ['result' => 'locked'] + $summary;
        }

        self::mark('started_at');

        try {
            if (! $this->config->enabled()) {
                return ['result' => 'disabled'] + $summary;
            }

            $this->config->prepareArchives();

            if ($this->config->problems() !== []) {
                return $this->remember(['result' => 'config_error'] + $summary);
            }

            $summary = $this->recover($summary);

            foreach ($this->candidates($limit ?? (int) config('contexico.inbox.batch_size')) as $entry) {
                $summary = self::tally($summary, $this->safely(fn () => $this->importer->takeOver($entry['name'], $entry['size'], $entry['mtime'])));
            }
        } finally {
            $lock->release();
        }

        return $this->remember($summary);
    }

    /**
     * @param  array{result: string, imported: int, rejected: int, skipped: int, failed: int, pending: int, recovered: int}  $summary
     * @return array{result: string, imported: int, rejected: int, skipped: int, failed: int, pending: int, recovered: int}
     */
    private function recover(array $summary): array
    {
        $stale = InboxItem::query()
            ->where('status', InboxItemStatus::Importing->value)
            ->where('source_kind', InboxItem::SOURCE_FOLDER)
            ->where('updated_at', '<', Carbon::now()->subMinutes((int) config('contexico.inbox.stale_minutes')))
            ->orderBy('id')
            ->get();

        foreach ($stale as $item) {
            $summary = self::tally($summary, $this->safely(fn () => $this->importer->resume($item)));
            $summary['recovered']++;
        }

        return $summary;
    }

    /**
     * Regular files in the root of the folder, settled (mtime older than INBOX_SETTLE_SECONDS) and not
     * changing between two checks of this run, oldest first.
     *
     * @return list<array{name: string, size: int, mtime: int}>
     */
    private function candidates(int $limit): array
    {
        $root = $this->config->inboxPath();
        $realRoot = $this->files->realPath($root);
        $settled = Carbon::now()->getTimestamp() - (int) config('contexico.inbox.settle_seconds');
        $first = [];

        foreach ($this->files->entries($root) as $entry) {
            if ($entry['type'] !== 'file' || self::ignored($entry['name']) || $entry['mtime'] > $settled) {
                continue;
            }

            if ($realRoot === null || dirname((string) $this->files->realPath($root.'/'.$entry['name'])) !== $realRoot) {
                continue;
            }

            $first[] = ['name' => $entry['name'], 'size' => $entry['size'], 'mtime' => $entry['mtime']];
        }

        usort($first, fn (array $a, array $b) => [$a['mtime'], $a['name']] <=> [$b['mtime'], $b['name']]);
        $first = array_slice($first, 0, max(0, $limit));

        if ($first !== [] && (int) config('contexico.inbox.stability_check_ms') > 0) {
            usleep((int) config('contexico.inbox.stability_check_ms') * 1000);
        }

        return array_values(array_filter($first, function (array $entry) use ($root) {
            $now = $this->files->stat($root.'/'.$entry['name']);

            return $now !== null && $now['type'] === 'file' && $now['size'] === $entry['size'] && $now['mtime'] === $entry['mtime'];
        }));
    }

    /**
     * @param  array{result: string, imported: int, rejected: int, skipped: int, failed: int, pending: int, recovered: int}  $summary
     * @return array{result: string, imported: int, rejected: int, skipped: int, failed: int, pending: int, recovered: int}
     */
    private static function tally(array $summary, string $outcome): array
    {
        match ($outcome) {
            InboxImporter::IMPORTED => $summary['imported']++,
            InboxImporter::REJECTED => $summary['rejected']++,
            InboxImporter::SKIPPED => $summary['skipped']++,
            InboxImporter::PENDING => $summary['pending']++,
            default => $summary['failed']++,
        };

        return $summary;
    }

    public static function ignored(string $name): bool
    {
        $lower = mb_strtolower($name);

        if (str_starts_with($name, '.') || str_starts_with($name, '~$') || in_array($lower, self::IGNORED_NAMES, true)) {
            return true;
        }

        foreach (self::IGNORED_SUFFIXES as $suffix) {
            if (str_ends_with($lower, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  callable(): string  $step
     */
    private function safely(callable $step): string
    {
        try {
            return $step();
        } catch (Throwable $e) {
            Log::warning('Inbox take-over crashed', ['exception' => $e::class]);

            return InboxImporter::FAILED;
        }
    }

    /**
     * @param  array{result: string, imported: int, rejected: int, skipped: int, failed: int, pending: int, recovered: int}  $summary
     * @return array{result: string, imported: int, rejected: int, skipped: int, failed: int, pending: int, recovered: int}
     */
    private function remember(array $summary): array
    {
        Cache::forever(self::LAST_RUN, ['finished_at' => Carbon::now()->toIso8601String(), ...$summary]);
        self::mark('finished_at');

        return $summary;
    }

    /**
     * Records when a scan was requested from the administration, started and finished (any scan).
     */
    public static function mark(string $moment): void
    {
        Cache::forever(self::SCAN_STATE, [...self::state(), $moment => Carbon::now()->format('Y-m-d\TH:i:s.vP')]);
    }

    /**
     * @return array{requested_at?: string, started_at?: string, finished_at?: string}
     */
    public static function state(): array
    {
        $state = Cache::get(self::SCAN_STATE);

        return is_array($state) ? array_intersect_key($state, array_flip(['requested_at', 'started_at', 'finished_at'])) : [];
    }

    /**
     * A manual scan was requested and no scan has started since.
     */
    public static function requestPending(): bool
    {
        $state = self::state();

        return isset($state['requested_at']) && ($state['started_at'] ?? '') < $state['requested_at']
            && Carbon::parse($state['requested_at'])->gt(Carbon::now()->subSeconds((int) config('contexico.inbox.lock_seconds')));
    }
}
