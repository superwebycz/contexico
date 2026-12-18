<?php

namespace App\Inbox;

use App\Audit\AuditLog;
use App\Documents\AttachmentStore;
use App\Documents\FileInspector;
use App\Documents\FileName;
use App\Enums\AuditEventType;
use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\Extraction\InboxTextProcessor;
use App\Models\InboxItem;
use App\Storage\StorageUnavailableException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Takes one file over from the watched folder. The order is binding: (1) the item row, (2) the original
 * is moved into the processed archive, (3) the archived copy goes through the attachment checks into the
 * document storage, (4) the item becomes new. A rejected file is moved on into the rejected archive.
 * Whether a file was processed is decided by where the file physically is, never by a hash.
 * Since milestone 30 the checks and storing of an attachment (intake()) and the record of a permanent error
 * (markFailed()) are shared with the items from email (App\MailImport\MailboxFetch); an item from email never goes
 * through the archive steps, takeOver() or resume().
 */
class InboxImporter
{
    public const IMPORTED = 'imported';

    public const REJECTED = 'rejected';

    public const FAILED = 'failed';

    public const PENDING = 'pending';

    public const SKIPPED = 'skipped';

    public function __construct(
        private readonly InboxConfig $config,
        private readonly InboxFilesystem $files,
        private readonly InboxMover $mover,
        private readonly FileInspector $inspector,
        private readonly AttachmentStore $attachments,
        private readonly AuditLog $audit,
        private readonly InboxTextProcessor $texts,
    ) {}

    public static function fingerprint(string $name, int $size, int $mtime): string
    {
        return hash('sha256', $name."\0".$size."\0".$mtime);
    }

    /**
     * @return self::IMPORTED|self::REJECTED|self::FAILED|self::PENDING|self::SKIPPED
     */
    public function takeOver(string $name, int $size, int $mtime): string
    {
        $fingerprint = self::fingerprint($name, $size, $mtime);
        $existing = InboxItem::query()->where('source_fingerprint', $fingerprint)
            ->where('source_kind', InboxItem::SOURCE_FOLDER)
            ->whereIn('status', [InboxItemStatus::Importing->value, InboxItemStatus::Failed->value])
            ->orderByDesc('id')->first();

        if ($existing?->status === InboxItemStatus::Failed && $existing->error_code === InboxError::MoveFailed) {
            return self::SKIPPED;
        }

        if ($existing?->status === InboxItemStatus::Failed) {
            $now = Carbon::now();
            $existing->forceFill([
                'status' => InboxItemStatus::Importing,
                'error_code' => null,
                'attempts' => 0,
                'archive_kind' => InboxItem::ARCHIVE_PROCESSED,
                'archive_path' => ArchiveNamer::directory($now).'/'.ArchiveNamer::fileName($now, $name),
            ])->save();
        }

        $item = $existing ?? $this->createItem($name, $fingerprint);

        return $this->moveToArchive($item);
    }

    /**
     * Continues an interrupted take-over (crash recovery and manual retry) from where the file really is.
     *
     * @return self::IMPORTED|self::REJECTED|self::FAILED|self::PENDING
     */
    public function resume(InboxItem $item): string
    {
        if ($item->source_kind !== InboxItem::SOURCE_FOLDER) {
            throw new LogicException('An item from email is finished only by the fetch of its mailbox (milestone 30, T9).');
        }

        if ($item->archive_kind === InboxItem::ARCHIVE_PROCESSED && $item->archive_path !== null && $this->isFile($this->config->processedPath().'/'.$item->archive_path)) {
            return $this->importFromArchive($item);
        }

        if ($this->isFile($this->config->inboxPath().'/'.$item->source_name)) {
            return $this->moveToArchive($item);
        }

        return $this->fail($item, InboxError::Unreadable);
    }

    private function createItem(string $name, string $fingerprint): InboxItem
    {
        $now = Carbon::now();
        $item = new InboxItem;
        $item->forceFill([
            'status' => InboxItemStatus::Importing,
            'original_name' => FileName::sanitize($name),
            'source_name' => $name,
            'source_fingerprint' => $fingerprint,
            'archive_kind' => InboxItem::ARCHIVE_PROCESSED,
            'archive_path' => ArchiveNamer::directory($now).'/'.ArchiveNamer::fileName($now, $name),
            'attempts' => 0,
        ])->save();

        return $item;
    }

    /**
     * @return self::IMPORTED|self::REJECTED|self::FAILED|self::PENDING
     */
    private function moveToArchive(InboxItem $item): string
    {
        $directory = dirname((string) $item->archive_path);
        $preferred = basename((string) $item->archive_path);
        $first = true;

        try {
            $final = $this->mover->move(
                $this->config->inboxPath().'/'.$item->source_name,
                $this->config->processedPath().'/'.$directory,
                function () use (&$first, $preferred, $item) {
                    $name = $first ? $preferred : ArchiveNamer::fileName(Carbon::now(), $item->original_name);
                    $first = false;

                    return $name;
                },
            );
        } catch (MoveFailed) {
            $item->forceFill(['attempts' => $item->attempts + 1])->save();

            if ($item->attempts >= (int) config('contexico.inbox.max_attempts')) {
                return $this->fail($item, InboxError::MoveFailed);
            }

            return self::PENDING;
        }

        $item->forceFill(['archive_kind' => InboxItem::ARCHIVE_PROCESSED, 'archive_path' => $directory.'/'.$final])->save();

        return $this->importFromArchive($item);
    }

    /**
     * @return self::IMPORTED|self::REJECTED|self::FAILED
     */
    private function importFromArchive(InboxItem $item): string
    {
        $path = $this->config->processedPath().'/'.$item->archive_path;
        $stat = $this->files->stat($path);

        if ($stat === null || $stat['type'] !== 'file' || ! $this->files->isReadable($path)) {
            return $this->fail($item, InboxError::Unreadable);
        }

        try {
            $error = $this->intake($item, $path, $stat['size']);
        } catch (StorageUnavailableException) {
            return $this->fail($item, InboxError::StorageFailed);
        } catch (IntakeFailed) {
            return $this->fail($item, InboxError::Unexpected);
        }

        if ($error !== null) {
            $this->reject($item, $path);

            return $this->fail($item, $error, self::REJECTED);
        }

        return self::IMPORTED;
    }

    /**
     * The shared end of every take-over, from the watched folder and from email (milestone 30, T9): the attachment
     * checks of FileInspector, the copy into the document storage through AttachmentStore, then in one transaction the
     * item becomes new with the audit InboxItemImported ({size, mime_type} and $auditContext, only identifiers), and
     * its text goes to the queue. A file that fails the checks returns its permanent error and nothing is written or
     * moved; the caller records it. A failing storage throws StorageUnavailableException and a failing transaction
     * IntakeFailed after the stored copy was discarded; the item stays as it was in both cases.
     *
     * @param  array<string, int|string>  $auditContext
     *
     * @throws StorageUnavailableException
     * @throws IntakeFailed
     */
    public function intake(InboxItem $item, string $path, int $size, array $auditContext = []): ?InboxError
    {
        $inspection = $this->inspector->inspect($path, $item->original_name, $size);

        if ($inspection['error'] !== null) {
            return match ($inspection['error']) {
                FileInspector::EMPTY => InboxError::EmptyFile,
                FileInspector::TOO_LARGE => InboxError::TooLarge,
                FileInspector::PROTECTED_OR_LEGACY => InboxError::ProtectedOrLegacy,
                default => InboxError::UnsupportedType,
            };
        }

        $stored = $this->attachments->store($path);

        try {
            DB::transaction(function () use ($item, $stored, $inspection, $auditContext) {
                $locked = InboxItem::query()->lockForUpdate()->findOrFail($item->id);
                $duplicate = InboxItem::query()->where('sha256', $stored['sha256'])->where('id', '<', $locked->id)->min('id');

                $locked->forceFill([
                    'status' => InboxItemStatus::New,
                    'mime_type' => $inspection['mime_type'],
                    'size_bytes' => $stored['size'],
                    'sha256' => $stored['sha256'],
                    'storage_key' => $stored['storage_key'],
                    'duplicate_of_item_id' => $duplicate === null ? null : (int) $duplicate,
                    'error_code' => null,
                    'imported_at' => Carbon::now(),
                ])->save();

                $this->audit->recordInbox(null, AuditEventType::InboxItemImported, $locked, ['size' => $stored['size'], 'mime_type' => $inspection['mime_type'], ...$auditContext]);
            });
        } catch (Throwable $e) {
            $this->attachments->discard($stored['storage_key']);
            Log::warning('Inbox import failed', ['item_id' => $item->id, 'exception' => $e::class]);

            throw new IntakeFailed;
        }

        rescue(fn () => $this->texts->enqueue($item, true));

        return null;
    }

    /**
     * Records a permanent error of an item (milestone 30, T9): the item fails with $error and the audit
     * InboxItemFailed carries the code and $context (only identifiers), in one transaction.
     *
     * @param  array<string, int|string>  $context
     */
    public function markFailed(InboxItem $item, InboxError $error, array $context = []): void
    {
        DB::transaction(function () use ($item, $error, $context) {
            $item->forceFill(['status' => InboxItemStatus::Failed, 'error_code' => $error])->save();
            $this->audit->recordInbox(null, AuditEventType::InboxItemFailed, $item, ['error_code' => $error->value, ...$context]);
        });
    }

    private function reject(InboxItem $item, string $path): void
    {
        $now = Carbon::now();
        $directory = ArchiveNamer::directory($now);

        try {
            $final = $this->mover->move($path, $this->config->rejectedPath().'/'.$directory, fn () => ArchiveNamer::fileName($now, $item->original_name));
            $item->forceFill(['archive_kind' => InboxItem::ARCHIVE_REJECTED, 'archive_path' => $directory.'/'.$final])->save();
        } catch (MoveFailed) {
            Log::warning('Rejected inbox file stays in the processed archive', ['item_id' => $item->id]);
        }
    }

    /**
     * @param  self::FAILED|self::REJECTED  $outcome
     * @return self::FAILED|self::REJECTED
     */
    private function fail(InboxItem $item, InboxError $error, string $outcome = self::FAILED): string
    {
        $this->markFailed($item, $error);

        return $outcome;
    }

    private function isFile(string $path): bool
    {
        return ($this->files->stat($path)['type'] ?? null) === 'file';
    }
}
