<?php

namespace App\Jobs;

/**
 * The two queues of the application (milestone 28, P-29). The work on attachments (text, OCR, thumbnails) has its own
 * workers; every other job stays in the default queue, which exactly one worker reads, and goes first. A job gets its
 * queue only from the Queue attribute of its class, never from the place that dispatches it.
 */
final class Queues
{
    public const DEFAULT = 'default';

    public const EXTRACTION = 'extraction';

    /**
     * The jobs of the attachment queue, as the queue payload names them (displayName); "Retry failed jobs" puts them
     * back on the attachment queue even when they failed in the default queue before milestone 28.
     */
    public const EXTRACTION_JOBS = [ExtractFileText::class, ExtractInboxItemText::class, GenerateThumbnail::class];

    /**
     * The jobs of the archive check (milestone 29, T7): short batches in the attachment queue, so a new attachment
     * waits for at most one of them. They are no work on attachments: the start of an attachment job is stamped only
     * for EXTRACTION_JOBS, and a waiting batch never counts as an attachment waiting for its text (StuckTexts).
     */
    public const ARCHIVE_JOBS = [ArchiveCheckBatch::class];
}
