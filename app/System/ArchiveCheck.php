<?php

namespace App\System;

use App\Documents\Thumbnails;
use App\Enums\InboxItemStatus;
use App\Extraction\StuckTexts;
use App\Inbox\InboxConfig;
use App\Inbox\InboxFilesystem;
use App\Jobs\ArchiveCheckBatch;
use App\Models\ArchiveCheckFinding;
use App\Models\ArchiveCheckRun;
use App\Models\InboxItem;
use App\Storage\DocumentStorage;
use App\Storage\StorageUnavailableException;
use App\Storage\StoredFileMissing;
use App\Storage\ThumbnailStorage;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The archive check (milestone 29, T4, T6): whether every stored file of an attachment or incoming item exists with
 * its size and content, whether the storage holds files nobody refers to, whether thumbnails and texts are there and
 * whether the originals of the incoming items are in their archive. It only reads: it writes nothing to the storage,
 * deletes nothing and never moves a file (the quarantine is ArchiveQuarantine, called only by the command).
 *
 * A check goes in small units of work with a cursor in its run, so it can stop after any unit and go on later: the
 * light phase (the root of the storage, the 256 subdirectories xx/ one by one, the rest of the root, thumbnails,
 * originals of incoming items, texts), then the content verification of one file per unit, the longest unverified
 * first (verified_at). Findings, counts, verified_at and the cursor of one unit are written in one transaction, and a
 * unit whose cursor moved meanwhile writes nothing, so a repeated unit never doubles anything.
 *
 * Findings carry only ids and numbers, never a key or a path (P-19). At most FINDINGS_CAP are stored per run: when it
 * is full, an error replaces the oldest stored warning or information; the counts are always complete.
 */
final class ArchiveCheck
{
    public const FILE_MISSING = 'file_missing';

    public const FILE_SIZE = 'file_size';

    public const FILE_HASH = 'file_hash';

    public const FILE_UNREADABLE = 'file_unreadable';

    public const STORAGE_UNAVAILABLE = 'storage_unavailable';

    public const ORPHAN_FILES = 'orphan_files';

    public const THUMBNAIL_LOST = 'thumbnail_lost';

    public const THUMBNAIL_NONE = 'thumbnail_none';

    public const THUMBNAIL_ORPHANS = 'thumbnail_orphans';

    public const INBOX_ORIGINAL = 'inbox_original';

    public const INBOX_ARCHIVE_UNAVAILABLE = 'inbox_archive_unavailable';

    public const TEXT_STUCK = 'text_stuck';

    public const TEXT_UNPROCESSED = 'text_unprocessed';

    /**
     * Every kind in the order of the summary.
     */
    public const KINDS = [
        self::STORAGE_UNAVAILABLE, self::FILE_MISSING, self::FILE_SIZE, self::FILE_HASH, self::FILE_UNREADABLE, self::ORPHAN_FILES, self::THUMBNAIL_LOST,
        self::THUMBNAIL_NONE, self::THUMBNAIL_ORPHANS, self::INBOX_ORIGINAL, self::INBOX_ARCHIVE_UNAVAILABLE, self::TEXT_STUCK, self::TEXT_UNPROCESSED,
    ];

    /**
     * Parts of the check that did not run, as the summary tells them.
     */
    public const SKIPPED_THUMBNAILS_OFF = 'thumbnails_off';

    public const SKIPPED_THUMBNAILS_UNAVAILABLE = 'thumbnails_unavailable';

    public const SKIPPED_INBOX_OFF = 'inbox_off';

    public const SKIPPED_CONTENT = 'content';

    public const FINDINGS_CAP = 1000;

    /**
     * A file without a reference is an orphan only when older than this (refinement 11): a file is written before its
     * row, so until the commit it looks like an orphan.
     */
    public const ORPHAN_AGE_SECONDS = 3600;

    /**
     * The runs kept with their findings (refinement 10); older ones go at the end of every check.
     */
    public const KEEP_RUNS = 30;

    /**
     * A check that did not move for this long while the attachment queue is empty is dead (T8).
     */
    public const DEAD_AFTER_SECONDS = 3600;

    public const GB = 1024 ** 3;

    /**
     * The automatic nightly amount of content verification (decision 2, T6): the whole archive in about 30 days, at
     * least 2 GB a night.
     */
    public const AUTOMATIC_MIN_GB = 2;

    public const AUTOMATIC_DAYS = 30;

    /**
     * Incoming items whose original one unit of the light phase looks up.
     */
    public const ORIGINALS_PER_UNIT = 500;

    public const START_LOCK = 'archive-check:start';

    private const STEP_ROOT = 'root';

    private const STEP_FILES = 'files';

    private const STEP_REST = 'rest';

    private const STEP_THUMBNAILS = 'thumbnails';

    private const STEP_ORIGINALS = 'originals';

    private const STEP_TEXTS = 'texts';

    private const STEP_HASH = 'hash';

    private const STEP_END = 'end';

    /**
     * The tables of the content verification; on a tie of verified_at the earlier one goes first.
     */
    private const HASH_TABLES = ['document_files', 'inbox_items'];

    public function __construct(
        private readonly DocumentStorage $storage,
        private readonly ThumbnailStorage $thumbnails,
        private readonly ArchiveKeys $keys,
        private readonly InboxConfig $inbox,
        private readonly InboxFilesystem $files,
        private readonly StuckTexts $texts,
        private readonly QueueHealth $queues,
    ) {}

    /**
     * Starts a check, unless one runs: null then. Finding the running check and inserting the new one are one step
     * under a lock, so of two requests at once one starts the check and the other gets null; a dead check (T8) is
     * marked failed first.
     *
     * @param  ArchiveCheckRun::LIGHT|ArchiveCheckRun::FULL  $kind
     * @param  int|null  $hashLimitBytes  null = verify the content of every file, 0 = none
     *
     * @phpstan-impure
     */
    public function start(string $kind, string $source, ?int $hashLimitBytes, ?int $requestedBy = null): ?ArchiveCheckRun
    {
        $lock = Cache::lock(self::START_LOCK, 30);
        if (! $lock->get()) {
            return null;
        }

        try {
            foreach (ArchiveCheckRun::query()->whereIn('status', [ArchiveCheckRun::QUEUED, ArchiveCheckRun::RUNNING])->get() as $active) {
                if (! $this->dead($active)) {
                    return null;
                }
                $this->fail($active, 'interrupted');
            }

            $run = new ArchiveCheckRun;
            $run->forceFill([
                'kind' => $kind, 'source' => $source, 'requested_by' => $requestedBy, 'status' => $source === 'terminal' ? ArchiveCheckRun::RUNNING : ArchiveCheckRun::QUEUED,
                'phase' => ArchiveCheckRun::PHASE_LIGHT, 'cursor' => ['step' => self::STEP_ROOT], 'hash_limit_bytes' => $hashLimitBytes, 'counts' => self::emptyCounts(),
                'started_at' => Carbon::now(),
            ])->save();

            return $run;
        } finally {
            $lock->release();
        }
    }

    /**
     * Starts a check in the background (the nightly schedule or an administrator, T7, T8), unless one runs: null then.
     * The run waits as queued for its first batch in the attachment queue; every batch queues its one successor. The
     * lock of the batches is released right before the first one: no batch of an active check can hold it then, only
     * one of a dead check or of a queue cleared by hand, which would drop the first batch.
     *
     * @param  ArchiveCheckRun::LIGHT|ArchiveCheckRun::FULL  $kind
     * @param  int|null  $hashLimitBytes  null = verify the content of every file, 0 = none
     */
    public function startInBackground(string $kind, string $source, ?int $hashLimitBytes, ?int $requestedBy = null): ?ArchiveCheckRun
    {
        $run = $this->start($kind, $source, $hashLimitBytes, $requestedBy);
        if ($run !== null) {
            ArchiveCheckBatch::releaseLock();
            ArchiveCheckBatch::dispatch($run->id);
        }

        return $run;
    }

    /**
     * The running check, if any.
     */
    public function active(): ?ArchiveCheckRun
    {
        return ArchiveCheckRun::query()->whereIn('status', [ArchiveCheckRun::QUEUED, ArchiveCheckRun::RUNNING])->orderByDesc('id')->first();
    }

    /**
     * Does units of work until the check is over or $seconds passed (null: until the end). True when it is over
     * (done, failed, or no longer active). $orphan gets the key, size and age of every orphan file (terminal only).
     *
     * @param  (Closure(string, int, int): void)|null  $orphan
     */
    public function advance(ArchiveCheckRun $run, ?float $seconds = null, ?Closure $orphan = null): bool
    {
        $deadline = $seconds === null ? null : microtime(true) + $seconds;

        while (true) {
            $current = ArchiveCheckRun::query()->find($run->id);
            if ($current === null || ! $current->isActive()) {
                return true;
            }
            $this->unit($current, $orphan);

            if ($deadline !== null && microtime(true) >= $deadline) {
                return ! (ArchiveCheckRun::query()->find($run->id)?->isActive() ?? false);
            }
        }
    }

    /**
     * Marks an active check failed with a short code (never a message, which may contain a path).
     */
    public function fail(ArchiveCheckRun $run, string $error): void
    {
        ArchiveCheckRun::query()->whereKey($run->id)->whereIn('status', [ArchiveCheckRun::QUEUED, ArchiveCheckRun::RUNNING])
            ->update(['status' => ArchiveCheckRun::FAILED, 'error' => substr($error, 0, 32), 'finished_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        $this->keepLatest();
    }

    /**
     * The automatic nightly amount of the content verification in bytes (decision 2, T6, the one place of the formula):
     * the size of the stored files divided by 30, rounded up to whole GB, at least 2 GB.
     */
    public function automaticHashBytes(): int
    {
        $owned = (int) DB::table('document_files')->sum('size') + (int) self::ownedItems(DB::table('inbox_items'))->sum('size_bytes');

        return max(self::AUTOMATIC_MIN_GB, (int) ceil($owned / self::AUTOMATIC_DAYS / self::GB)) * self::GB;
    }

    /**
     * Counts by severity of a run: every kind summed.
     *
     * @param  array<string, mixed>|null  $counts
     * @return array{error: int, warning: int, info: int}
     */
    public static function totals(?array $counts): array
    {
        $totals = ['error' => 0, 'warning' => 0, 'info' => 0];
        foreach ((array) ($counts['kinds'] ?? []) as $severities) {
            foreach ((array) $severities as $severity => $count) {
                if (isset($totals[$severity])) {
                    $totals[$severity] += (int) $count;
                }
            }
        }

        return $totals;
    }

    /**
     * @return array{kinds: array<string, array<string, int>>, orphan_bytes: int, skipped: list<string>}
     */
    private static function emptyCounts(): array
    {
        return ['kinds' => [], 'orphan_bytes' => 0, 'skipped' => []];
    }

    /**
     * A running check is dead when it has not moved for the dead period and nothing waits or runs in the
     * attachment queue that could still be holding its next batch (T8).
     */
    private function dead(ArchiveCheckRun $run): bool
    {
        $queue = $this->queues->snapshot()['extraction'];

        return ($run->updated_at === null || $run->updated_at->lt(Carbon::now()->subSeconds(self::DEAD_AFTER_SECONDS))) && $queue['waiting'] + $queue['running'] === 0;
    }

    /**
     * One unit of work from the cursor of the run, then its result in one transaction.
     *
     * @param  (Closure(string, int, int): void)|null  $orphan
     */
    private function unit(ArchiveCheckRun $run, ?Closure $orphan): void
    {
        $cursor = $run->cursor ?? ['step' => self::STEP_ROOT];
        $unit = ['cursor' => $cursor, 'findings' => [], 'counts' => [], 'orphan_bytes' => 0, 'skipped' => [], 'verified' => null, 'files' => 0, 'bytes' => 0, 'totals' => null, 'phase' => null, 'finish' => false];

        match ($cursor['step'] ?? self::STEP_ROOT) {
            self::STEP_ROOT => $this->root($unit),
            self::STEP_FILES => $this->subdirectory($unit, $orphan),
            self::STEP_REST => $this->rest($unit, $orphan),
            self::STEP_THUMBNAILS => $this->thumbnailImages($unit),
            self::STEP_ORIGINALS => $this->originals($unit),
            self::STEP_TEXTS => $this->texts($run, $unit),
            self::STEP_HASH => $this->hash($run, $unit),
            default => $unit['finish'] = true,
        };

        $this->commit($run, $cursor, $unit);
    }

    /**
     * Before the files: the root of the storage must exist and be listable, and must not be empty while the database
     * has keys (a disconnected disk, or one the local adapter recreated empty). Otherwise one summary finding and no
     * check of the keys, instead of a file_missing for every attachment.
     *
     * @param  array<string, mixed>  $unit
     */
    private function root(array &$unit): void
    {
        $available = $this->rootAvailable($this->keys->rows() > 0);

        if (! $available) {
            self::finding($unit, self::STORAGE_UNAVAILABLE, ArchiveCheckFinding::ERROR, count: max(1, $this->keys->distinct()));
            $unit['skipped'][] = self::SKIPPED_CONTENT;
        }
        $unit['cursor'] = ['step' => $available ? self::STEP_FILES : self::STEP_THUMBNAILS, 'prefix' => 0, 'rows' => 0, 'root' => $available];
    }

    /**
     * Whether the root of the storage exists, can be listed and is not empty while the database has keys.
     */
    private function rootAvailable(bool $keys): bool
    {
        try {
            if (! $this->storage->exists('')) {
                return ! $keys;
            }

            return [...$this->storage->directories()] !== [] || [...$this->storage->keys('', false)] !== [] || ! $keys;
        } catch (StorageUnavailableException) {
            return false;
        }
    }

    /**
     * One subdirectory xx/: its keys from the database first, then its listing, so a file written between the two
     * looks like a young orphan, never like a missing file. A key not listed is checked once more with exists().
     * A subdirectory that cannot be listed gives one summary finding; its keys are neither missing nor orphans.
     *
     * @param  array<string, mixed>  $unit
     * @param  (Closure(string, int, int): void)|null  $orphan
     */
    private function subdirectory(array &$unit, ?Closure $orphan): void
    {
        $index = (int) $unit['cursor']['prefix'];
        $prefix = sprintf('%02x', $index);
        $keys = $this->keys->prefix($prefix);
        $unit['cursor'] = [...$unit['cursor'], 'prefix' => $index + 1, 'rows' => (int) $unit['cursor']['rows'] + $keys['rows'], 'step' => $index >= 255 ? self::STEP_REST : self::STEP_FILES];

        try {
            $listed = array_fill_keys([...$this->storage->keys($prefix)], true);
            $this->owners($unit, $keys['owned'], $listed);
            foreach (array_keys($listed) as $key) {
                if (! isset($keys['owned'][$key])) {
                    $this->orphan($unit, (string) $key, $orphan);
                }
            }
        } catch (StorageUnavailableException) {
            [$unit['findings'], $unit['counts'], $unit['orphan_bytes']] = [[], [], 0];
            self::finding($unit, self::STORAGE_UNAVAILABLE, ArchiveCheckFinding::ERROR, count: max(1, count($keys['owned'])));
            self::reported($unit, $prefix);
        }
    }

    /**
     * After the 256 subdirectories: the keys outside the form xx/… (looked for only when the subdirectories did not
     * account for every row) one by one, then the files directly in the root and in other directories, which are
     * orphans unless such a key refers to them. The quarantine is never listed; a foreign directory that cannot be
     * listed (lost+found of a mount point) is left out.
     *
     * @param  array<string, mixed>  $unit
     * @param  (Closure(string, int, int): void)|null  $orphan
     */
    private function rest(array &$unit, ?Closure $orphan): void
    {
        $owned = (int) $unit['cursor']['rows'] < $this->keys->rows() ? $this->keys->outOfShape()['owned'] : [];
        $unit['cursor'] = [...$unit['cursor'], 'step' => self::STEP_THUMBNAILS];

        try {
            $this->owners($unit, $owned, []);
            $listed = [...$this->storage->keys('', false)];
            foreach ($this->storage->directories() as $directory) {
                if (preg_match(ArchiveKeys::DIRECTORY, $directory) !== 1) {
                    $listed = [...$listed, ...rescue(fn () => [...$this->storage->keys($directory)], [], report: false)];
                }
            }
            foreach ($listed as $key) {
                if (! isset($owned[$key])) {
                    $this->orphan($unit, $key, $orphan);
                }
            }
        } catch (StorageUnavailableException) {
            [$unit['findings'], $unit['counts'], $unit['orphan_bytes']] = [[], [], 0];
            self::finding($unit, self::STORAGE_UNAVAILABLE, ArchiveCheckFinding::ERROR, count: max(1, count($owned)));
            self::reported($unit, '');
        }
    }

    /**
     * Notes in the cursor a directory (the root: '') for which a finding storage_unavailable was stored, so the
     * content verification does not report its files again.
     *
     * @param  array<string, mixed>  $unit
     */
    private static function reported(array &$unit, string $directory): void
    {
        $unit['cursor']['unavailable'] = [...array_values((array) ($unit['cursor']['unavailable'] ?? [])), $directory];
    }

    /**
     * Existence and size of the files of the given keys; a key not listed is looked up once more.
     *
     * @param  array<string, mixed>  $unit
     * @param  array<string, array{file: int|null, item: int|null, size: int|null}>  $owned
     * @param  array<array-key, true>  $listed
     */
    private function owners(array &$unit, array $owned, array $listed): void
    {
        foreach ($owned as $key => $owner) {
            $key = (string) $key;
            $size = isset($listed[$key]) ? $this->storage->size($key) : null;
            if ($size === null && $this->storage->exists($key)) {
                $size = $this->storage->size($key);
            }

            if ($size === null) {
                self::finding($unit, self::FILE_MISSING, ArchiveCheckFinding::ERROR, $owner['file'], $owner['item'], $owner['size']);
            } elseif ($owner['size'] !== null && $size !== $owner['size']) {
                self::finding($unit, self::FILE_SIZE, ArchiveCheckFinding::ERROR, $owner['file'], $owner['item'], $owner['size'], $size);
            }
        }
    }

    /**
     * A file without a reference: counted (with its size) when older than ORPHAN_AGE_SECONDS.
     *
     * @param  array<string, mixed>  $unit
     * @param  (Closure(string, int, int): void)|null  $orphan
     */
    private function orphan(array &$unit, string $key, ?Closure $orphan): void
    {
        $modified = $this->storage->lastModified($key);
        $age = $modified === null ? null : Carbon::now()->getTimestamp() - $modified;
        if ($age === null || $age < self::ORPHAN_AGE_SECONDS) {
            return;
        }

        $size = $this->storage->size($key) ?? 0;
        self::count($unit, self::ORPHAN_FILES, ArchiveCheckFinding::WARNING);
        $unit['orphan_bytes'] += $size;
        if ($orphan !== null) {
            $orphan($key, $size, $age);
        }
    }

    /**
     * Thumbnails, only while they are on: a lost image (the column is set, the image is gone) of an active attachment
     * or of an incoming item not filed yet is a warning (the command and the repair render it again); a supported
     * attachment or such item without a thumbnail and an image nobody refers to are only counted. The thumbnail of a
     * filed item is a reference, never a loss. The database is read before the listing.
     *
     * @param  array<string, mixed>  $unit
     */
    private function thumbnailImages(array &$unit): void
    {
        $unit['cursor'] = [...$unit['cursor'], 'step' => self::STEP_ORIGINALS, 'item' => 0];
        if (! Thumbnails::enabled()) {
            $unit['skipped'][] = self::SKIPPED_THUMBNAILS_OFF;

            return;
        }

        $referenced = array_fill_keys([
            ...DB::table('document_files')->whereNotNull('thumbnail')->pluck('thumbnail')->all(),
            ...DB::table('inbox_items')->whereNotNull('thumbnail')->pluck('thumbnail')->all(),
        ], true);
        $files = DB::table('document_files')->whereNull('removed_at')->whereNotNull('thumbnail')->orderBy('id')->pluck('thumbnail', 'id')->all();
        $items = DB::table('inbox_items')->where('status', '!=', InboxItemStatus::Converted->value)->whereNotNull('thumbnail')->orderBy('id')->pluck('thumbnail', 'id')->all();
        $none = DB::table('document_files')->whereNull('removed_at')->whereNull('thumbnail')->whereIn('mime_type', Thumbnails::MIME_TYPES)->count()
            + DB::table('inbox_items')->where('status', '!=', InboxItemStatus::Converted->value)->whereNotNull('storage_key')->whereNull('thumbnail')->whereIn('mime_type', Thumbnails::MIME_TYPES)->count();

        try {
            $images = array_fill_keys([...$this->thumbnails->keys('')], true);
        } catch (StorageUnavailableException) {
            $unit['skipped'][] = self::SKIPPED_THUMBNAILS_UNAVAILABLE;

            return;
        }

        foreach (['file' => $files, 'item' => $items] as $owner => $paths) {
            foreach ($paths as $id => $path) {
                if (! isset($images[$path]) && ! $this->thumbnails->exists((string) $path)) {
                    self::finding($unit, self::THUMBNAIL_LOST, ArchiveCheckFinding::WARNING, $owner === 'file' ? (int) $id : null, $owner === 'item' ? (int) $id : null);
                }
            }
        }
        self::count($unit, self::THUMBNAIL_NONE, ArchiveCheckFinding::INFO, $none);
        self::count($unit, self::THUMBNAIL_ORPHANS, ArchiveCheckFinding::INFO, count(array_diff_key($images, $referenced)));
    }

    /**
     * Originals of incoming items in the archive of processed files (decision 6): only items whose original really
     * moved there (new, filed or discarded with a stored file and an import time), existence and size only. A missing
     * or different original is a warning, of a filed item only information (its copy is in the attachment). An archive
     * that is missing or cannot be read gives one summary warning for the items left. ORIGINALS_PER_UNIT items a unit.
     *
     * @param  array<string, mixed>  $unit
     */
    private function originals(array &$unit): void
    {
        if (! $this->inbox->enabled()) {
            $unit['skipped'][] = self::SKIPPED_INBOX_OFF;
            $unit['cursor'] = [...$unit['cursor'], 'step' => self::STEP_TEXTS];

            return;
        }

        $after = (int) ($unit['cursor']['item'] ?? 0);
        $archive = $this->inbox->processedPath();
        $eligible = DB::table('inbox_items')->whereIn('status', [InboxItemStatus::New->value, InboxItemStatus::Converted->value, InboxItemStatus::Discarded->value])
            ->whereNotNull('storage_key')->whereNotNull('imported_at')->where('archive_kind', InboxItem::ARCHIVE_PROCESSED)->whereNotNull('archive_path')->where('id', '>', $after);

        if (($this->files->stat($archive)['type'] ?? null) !== 'dir' || ! $this->files->isReadable($archive)) {
            self::count($unit, self::INBOX_ARCHIVE_UNAVAILABLE, ArchiveCheckFinding::WARNING, $eligible->count());
            $unit['cursor'] = [...$unit['cursor'], 'step' => self::STEP_TEXTS];

            return;
        }

        $items = $eligible->orderBy('id')->limit(self::ORIGINALS_PER_UNIT)->get(['id', 'status', 'archive_path', 'size_bytes']);
        foreach ($items as $item) {
            $stat = $this->files->stat($archive.'/'.$item->archive_path);
            $expected = $item->size_bytes === null ? null : (int) $item->size_bytes;
            $actual = ($stat['type'] ?? null) === 'file' ? (int) $stat['size'] : null;
            if ($actual === null || ($expected !== null && $actual !== $expected)) {
                $severity = $item->status === InboxItemStatus::Converted->value ? ArchiveCheckFinding::INFO : ArchiveCheckFinding::WARNING;
                self::finding($unit, self::INBOX_ORIGINAL, $severity, null, (int) $item->id, $expected, $actual);
            }
        }

        $last = $items->last();
        $unit['cursor'] = [...$unit['cursor'], 'item' => $last === null ? $after : (int) $last->id, 'step' => $items->count() < self::ORIGINALS_PER_UNIT ? self::STEP_TEXTS : self::STEP_ORIGINALS];
    }

    /**
     * The counts of stuck and unprocessed texts (StuckTexts), then the start of the content verification: its totals,
     * or the end of the check when it verifies no content or the storage is unavailable.
     *
     * @param  array<string, mixed>  $unit
     */
    private function texts(ArchiveCheckRun $run, array &$unit): void
    {
        $texts = $this->texts->counts();
        self::count($unit, self::TEXT_STUCK, ArchiveCheckFinding::WARNING, $texts['attachments']['stuck'] + $texts['inbox_items']['stuck']);
        self::count($unit, self::TEXT_UNPROCESSED, ArchiveCheckFinding::WARNING, $texts['attachments']['unprocessed'] + $texts['inbox_items']['unprocessed']);

        if ($run->hash_limit_bytes === 0 || ! (bool) ($unit['cursor']['root'] ?? true)) {
            $unit['finish'] = true;

            return;
        }

        $since = self::since();
        $files = self::toVerify(DB::table('document_files'), $since);
        $items = self::toVerify(self::ownedItems(DB::table('inbox_items')), $since);
        $bytes = (int) (clone $files)->sum('size') + (int) (clone $items)->sum('size_bytes');
        $unit['totals'] = ['files' => $files->count() + $items->count(), 'bytes' => $run->hash_limit_bytes === null ? $bytes : min($bytes, $run->hash_limit_bytes)];
        $unit['phase'] = ArchiveCheckRun::PHASE_HASH;
        $unit['cursor'] = [...$unit['cursor'], 'step' => self::STEP_HASH, 'since' => $since, 'after' => null];
    }

    /**
     * The moment from which a stamp of verified_at belongs to this check: now, but always after the latest stamp of an
     * earlier check. Stamps have whole seconds, so a check that starts within the second of the last stamp of the
     * previous one would otherwise take that file as verified by itself and skip it, even with --full.
     */
    private static function since(): string
    {
        $latest = max((string) DB::table('document_files')->max('verified_at'), (string) DB::table('inbox_items')->max('verified_at'));
        $since = Carbon::now()->startOfSecond();
        if ($latest !== '' && Carbon::parse($latest)->gte($since)) {
            $since = Carbon::parse($latest)->addSecond();
        }

        return $since->format('Y-m-d H:i:s');
    }

    /**
     * The content of one file (SHA-256, read as a stream): attachments and incoming items with their own key together,
     * in the order of verified_at (never verified first), on a tie attachments first, then by id, so the nightly amount
     * reaches the items too. Only rows not verified since the start of this check are chosen, after the cursor: a file
     * whose error set verified_at back to NULL is never chosen twice. A match stamps verified_at; a different content or
     * an unreadable file is an error and clears it (verified first the next night). A file missing or of another size
     * when read is left to the light phase, without a finding; a file whose directory cannot be read is an outage
     * (unavailable()).
     *
     * @param  array<string, mixed>  $unit
     */
    private function hash(ArchiveCheckRun $run, array &$unit): void
    {
        $since = (string) $unit['cursor']['since'];
        $position = $unit['cursor']['after'] ?? null;
        $after = is_array($position) ? [
            'verified_at' => is_string($position['verified_at'] ?? null) ? $position['verified_at'] : null,
            'table' => (int) array_search($position['table'] ?? null, self::HASH_TABLES, true),
            'id' => (int) ($position['id'] ?? 0),
        ] : null;

        if ($run->hash_limit_bytes !== null && $run->bytes_done >= $run->hash_limit_bytes) {
            $unit['finish'] = true;

            return;
        }

        $next = self::next($after, $since);
        if ($next === null) {
            $unit['finish'] = true;

            return;
        }

        [$rank, $row] = $next;
        $table = self::HASH_TABLES[$rank];
        $expected = (int) $row->size;
        [$result, $read] = $this->digest((string) $row->storage_key, (string) $row->sha256);
        $owner = $table === 'document_files' ? [(int) $row->id, null] : [null, (int) $row->id];
        $matched = $result === 'match' && $read === $expected;
        if ($result === 'unreadable') {
            self::finding($unit, self::FILE_UNREADABLE, ArchiveCheckFinding::ERROR, $owner[0], $owner[1], $expected);
        } elseif ($result === 'different' && $read === $expected) {
            self::finding($unit, self::FILE_HASH, ArchiveCheckFinding::ERROR, $owner[0], $owner[1], $expected, $read);
        } elseif ($result === 'unavailable') {
            $this->unavailable($unit, (string) $row->storage_key);
        }

        $unit['verified'] = [$table, (int) $row->id, $matched ? Carbon::now()->max(Carbon::parse($since)) : null];
        $unit['files'] = 1;
        $unit['bytes'] = $read;
        $unit['cursor'] = [...$unit['cursor'], 'after' => ['verified_at' => $row->verified_at === null ? null : (string) $row->verified_at, 'table' => $table, 'id' => (int) $row->id]];
    }

    /**
     * A file the content verification cannot read and that the storage does not see either: its subdirectory or the
     * root cannot be read, an outage rather than a fault of the file. Nothing more when a finding storage_unavailable
     * of the light phase or of an earlier file already covers that directory; otherwise one summary finding with the
     * number of its keys. Without the root the content verification ends, since no file can be read.
     *
     * @param  array<string, mixed>  $unit
     */
    private function unavailable(array &$unit, string $key): void
    {
        $root = $this->rootAvailable(true);
        $directory = $root ? dirname($key) : '';

        if (! in_array($directory, (array) ($unit['cursor']['unavailable'] ?? []), true)) {
            $keys = match (true) {
                $directory === '' => $this->keys->distinct(),
                preg_match(ArchiveKeys::DIRECTORY, $directory) === 1 => count($this->keys->prefix($directory)['owned']),
                default => 1,
            };
            self::finding($unit, self::STORAGE_UNAVAILABLE, ArchiveCheckFinding::ERROR, count: max(1, $keys));
            self::reported($unit, $directory);
        }

        if (! $root) {
            $unit['skipped'][] = self::SKIPPED_CONTENT;
            $unit['finish'] = true;
        }
    }

    /**
     * The next file after the cursor in the order of the rotation over both tables: never verified first, then the
     * oldest verification, on a tie the table (attachments first) and the id. Each table gives its own next row after
     * the cursor and the earlier of the two goes first.
     *
     * @param  array{verified_at: string|null, table: int, id: int}|null  $after
     * @return array{int, \stdClass}|null the rank of the table in HASH_TABLES and the row
     */
    private static function next(?array $after, string $since): ?array
    {
        $file = self::nextIn(0, $after, $since);
        $item = self::nextIn(1, $after, $since);

        if ($item !== null && ($file === null || ($file->verified_at !== null && ($item->verified_at === null || (string) $item->verified_at < (string) $file->verified_at)))) {
            return [1, $item];
        }

        return $file === null ? null : [0, $file];
    }

    /**
     * The next row of one table after the position (verified_at, table, id) of the cursor.
     *
     * @param  array{verified_at: string|null, table: int, id: int}|null  $after
     */
    private static function nextIn(int $rank, ?array $after, string $since): ?\stdClass
    {
        $table = self::HASH_TABLES[$rank];
        $query = self::toVerify($table === 'document_files' ? DB::table('document_files') : self::ownedItems(DB::table('inbox_items')), $since)
            ->select(['id', 'storage_key', 'sha256', 'verified_at', ($table === 'document_files' ? 'size' : 'size_bytes').' as size']);

        if ($after !== null) {
            $order = $rank <=> $after['table'];
            $at = $after['verified_at'];
            if ($at === null && $order === 0) {
                $query->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('verified_at')->where('id', '>', $after['id']))->orWhereNotNull('verified_at'));
            } elseif ($at === null && $order < 0) {
                $query->whereNotNull('verified_at');
            } elseif ($at !== null && $order === 0) {
                $query->where(fn (Builder $q) => $q->where('verified_at', '>', $at)->orWhere(fn (Builder $q) => $q->where('verified_at', $at)->where('id', '>', $after['id'])));
            } elseif ($at !== null) {
                $query->where('verified_at', $order > 0 ? '>=' : '>', $at);
            }
        }

        return $query->orderBy('verified_at')->orderBy('id')->first();
    }

    /**
     * Rows whose content was never verified or was verified before this check started.
     */
    private static function toVerify(Builder $query, string $since): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('verified_at')->orWhere('verified_at', '<', $since));
    }

    /**
     * Incoming items with their own stored file: a key shared with an attachment is verified by the attachment.
     */
    private static function ownedItems(Builder $query): Builder
    {
        return $query->whereNotNull('inbox_items.storage_key')->whereNotNull('inbox_items.sha256')
            ->whereNotExists(fn (Builder $q) => $q->from('document_files')->whereColumn('document_files.storage_key', 'inbox_items.storage_key'));
    }

    /**
     * @return array{'match'|'different'|'missing'|'unreadable'|'unavailable', int} the result and the bytes read
     */
    private function digest(string $key, string $sha256): array
    {
        try {
            $stream = $this->storage->readStream($key);
        } catch (StoredFileMissing) {
            return ['missing', 0];
        } catch (StorageUnavailableException) {
            return [$this->visible($key) ? 'unreadable' : 'unavailable', 0];
        }

        try {
            $context = hash_init('sha256');
            $read = hash_update_stream($context, $stream);
            $hash = hash_final($context);
        } catch (Throwable) {
            return ['unreadable', 0];
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return [hash_equals(strtolower($sha256), $hash) ? 'match' : 'different', $read];
    }

    /**
     * Whether the storage sees a file it could not read: then the file itself cannot be read (T3), otherwise its
     * directory or the root cannot.
     */
    private function visible(string $key): bool
    {
        try {
            return $this->storage->exists($key);
        } catch (StorageUnavailableException) {
            return false;
        }
    }

    /**
     * Writes the result of a unit with the move of the cursor in one transaction, only when the cursor is still the one
     * the unit started from and the check is active; the end of the check keeps the last KEEP_RUNS runs.
     *
     * @param  array<string, mixed>  $cursor
     * @param  array<string, mixed>  $unit
     */
    private function commit(ArchiveCheckRun $run, array $cursor, array $unit): void
    {
        $finished = DB::transaction(function () use ($run, $cursor, $unit): bool {
            $locked = ArchiveCheckRun::query()->lockForUpdate()->find($run->id);
            if ($locked === null || ! $locked->isActive() || ($locked->cursor ?? ['step' => self::STEP_ROOT]) != $cursor) {
                return false;
            }

            if (is_array($unit['verified'])) {
                [$table, $id, $at] = $unit['verified'];
                DB::table($table)->where('id', $id)->update(['verified_at' => $at]);
            }

            $counts = [...self::emptyCounts(), ...($locked->counts ?? [])];
            foreach ($unit['counts'] as $kind => $severities) {
                foreach ($severities as $severity => $count) {
                    $counts['kinds'][$kind][$severity] = (int) ($counts['kinds'][$kind][$severity] ?? 0) + $count;
                }
            }
            $counts['orphan_bytes'] = (int) $counts['orphan_bytes'] + (int) $unit['orphan_bytes'];
            $counts['skipped'] = array_values(array_unique([...(array) $counts['skipped'], ...$unit['skipped']]));

            $locked->forceFill([
                'status' => ArchiveCheckRun::RUNNING,
                'cursor' => $unit['finish'] ? [...$unit['cursor'], 'step' => self::STEP_END] : $unit['cursor'],
                'counts' => $counts,
                'findings_stored' => $this->store($locked, $unit['findings']),
                'files_done' => $locked->files_done + (int) $unit['files'],
                'bytes_done' => $locked->bytes_done + (int) $unit['bytes'],
            ]);
            if (is_array($unit['totals'])) {
                $locked->forceFill(['files_total' => $unit['totals']['files'], 'bytes_total' => $unit['totals']['bytes']]);
            }
            if ($unit['phase'] !== null) {
                $locked->forceFill(['phase' => $unit['phase']]);
            }
            if ($unit['finish']) {
                $locked->forceFill(['status' => ArchiveCheckRun::DONE, 'phase' => ArchiveCheckRun::PHASE_DONE, 'finished_at' => Carbon::now()]);
            }
            $locked->save();

            return (bool) $unit['finish'];
        });

        if ($finished) {
            $this->keepLatest();
        }
    }

    /**
     * Stores the findings of a unit within the cap: errors first; when the cap is full an error replaces the oldest
     * stored warning or information, and a warning or information is only counted. Returns the new number stored.
     *
     * @param  list<array{kind: string, severity: string, file: int|null, item: int|null, expected: int|null, actual: int|null}>  $findings
     */
    private function store(ArchiveCheckRun $run, array $findings): int
    {
        $stored = $run->findings_stored;
        if ($findings === []) {
            return $stored;
        }

        $errors = array_values(array_filter($findings, fn (array $finding) => $finding['severity'] === ArchiveCheckFinding::ERROR));
        $others = array_values(array_filter($findings, fn (array $finding) => $finding['severity'] !== ArchiveCheckFinding::ERROR));
        $insert = array_slice($errors, 0, max(0, self::FINDINGS_CAP - $stored));
        $stored += count($insert);

        $rest = array_slice($errors, count($insert));
        if ($rest !== []) {
            $replaced = DB::table('archive_check_findings')->where('run_id', $run->id)->where('severity', '!=', ArchiveCheckFinding::ERROR)->orderBy('id')->limit(count($rest))->pluck('id')->all();
            DB::table('archive_check_findings')->whereIn('id', $replaced)->delete();
            $insert = [...$insert, ...array_slice($rest, 0, count($replaced))];
        }

        $others = array_slice($others, 0, max(0, self::FINDINGS_CAP - $stored));
        $stored += count($others);

        $now = Carbon::now();
        $rows = array_map(fn (array $finding) => [
            'run_id' => $run->id, 'kind' => $finding['kind'], 'severity' => $finding['severity'], 'document_file_id' => $finding['file'], 'inbox_item_id' => $finding['item'],
            'expected_size' => $finding['expected'], 'actual_size' => $finding['actual'], 'created_at' => $now,
        ], [...$insert, ...$others]);
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('archive_check_findings')->insert($chunk);
        }

        return $stored;
    }

    /**
     * Keeps the last KEEP_RUNS runs; older ones go with their findings (cascade).
     */
    private function keepLatest(): void
    {
        $keep = ArchiveCheckRun::query()->orderByDesc('id')->limit(self::KEEP_RUNS)->pluck('id')->all();
        ArchiveCheckRun::query()->whereNotIn('id', $keep)->whereNotIn('status', [ArchiveCheckRun::QUEUED, ArchiveCheckRun::RUNNING])->delete();
    }

    /**
     * A finding that is stored (within the cap) and counted; $count counts it more than once (a summary finding of
     * unavailable storage counts the keys it hides, at least one).
     *
     * @param  array<string, mixed>  $unit
     */
    private static function finding(array &$unit, string $kind, string $severity, ?int $file = null, ?int $item = null, ?int $expected = null, ?int $actual = null, int $count = 1): void
    {
        $unit['findings'][] = ['kind' => $kind, 'severity' => $severity, 'file' => $file, 'item' => $item, 'expected' => $expected, 'actual' => $actual];
        self::count($unit, $kind, $severity, $count);
    }

    /**
     * A finding that is only counted.
     *
     * @param  array<string, mixed>  $unit
     */
    private static function count(array &$unit, string $kind, string $severity, int $count = 1): void
    {
        if ($count > 0) {
            $unit['counts'][$kind][$severity] = ($unit['counts'][$kind][$severity] ?? 0) + $count;
        }
    }
}
