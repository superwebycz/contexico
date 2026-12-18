<?php

namespace App\System;

use App\Enums\InboxItemStatus;
use App\Enums\ModuleStatus;
use App\Inbox\InboxScanner;
use App\Jobs\Queues;
use App\MailImport\MailboxHealth;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\InboxItem;
use App\Models\Module;
use App\Modules\ModuleHealth;
use App\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The read-only overview behind Administration → System status. Failed queue jobs are shown by type, time and a
 * short error code only: neither the job payload nor the exception text (which contains paths) leaves the server.
 */
class SystemStatus
{
    public const FAILED_LIST = 20;

    public const RETRY_LIMIT = 500;

    public function __construct(private readonly Doctor $doctor, private readonly Heartbeat $heartbeat, private readonly ModuleHealth $modules, private readonly QueueHealth $queues, private readonly ArchiveCheckSummary $archive, private readonly MailboxHealth $mailboxes) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'version' => (string) config('contexico.version'),
            'checks' => array_map(fn (array $check) => [
                'area' => $check['area'],
                'key' => $check['key'],
                'status' => $check['status'],
                'message' => __('dms.system.checks.'.$check['key'].'.'.($check['status'] === 'ok' ? 'ok' : 'problem'), $check['params']),
                'advice' => $check['status'] === 'ok' ? null : __('dms.system.checks.'.$check['key'].'.advice', $check['params']),
            ], $this->doctor->run(terminal: false)),
            'heartbeat' => ['scheduler' => $this->heartbeat->status(Heartbeat::SCHEDULE), 'queue' => $this->heartbeat->status(Heartbeat::QUEUE)],
            'queues' => $this->queues->snapshot(),
            'archive' => array_intersect_key($this->archive->latest(), array_flip(['status', 'last_finished_at', 'errors', 'warnings'])),
            'mail' => array_intersect_key($this->mailboxes->summary(), array_flip(['enabled', 'errors', 'warnings', 'last_run_at'])),
            'counts' => [
                'documents' => Document::query()->count(),
                'files' => DocumentFile::query()->whereNull('removed_at')->count(),
                'queued_jobs' => DB::table('jobs')->count(),
                'failed_jobs' => DB::table('failed_jobs')->count(),
                'inbox_new' => InboxItem::query()->where('status', InboxItemStatus::New->value)->count(),
                'active_modules' => Module::query()->where('status', ModuleStatus::Active->value)->count(),
            ],
            'last_inbox_scan' => self::finishedAt(Cache::get(InboxScanner::LAST_RUN)),
            'last_module_scan' => self::finishedAt(Cache::get(ModuleRegistry::LAST_SCAN)),
            'modules' => $this->modules->report(),
            'failed_jobs' => $this->failedJobs(),
        ];
    }

    /**
     * @return list<array{id: int, job: string, failed_at: string, error: string}>
     */
    public function failedJobs(): array
    {
        return array_values(DB::table('failed_jobs')->orderByDesc('id')->limit(self::FAILED_LIST)->get(['id', 'payload', 'exception', 'failed_at'])
            ->map(fn (object $row) => [
                'id' => (int) $row->id,
                'job' => self::jobName((string) $row->payload),
                'failed_at' => (string) $row->failed_at,
                'error' => self::errorCode((string) $row->exception),
            ])->all());
    }

    /**
     * Puts failed jobs back on the queue (at most RETRY_LIMIT, oldest first) and returns how many.
     */
    public function retryFailed(): int
    {
        $rows = DB::table('failed_jobs')->orderBy('id')->limit(self::RETRY_LIMIT)->get(['id', 'uuid']);
        $ids = $rows->pluck('uuid')->map(fn ($uuid) => (string) $uuid)->all();

        if ($ids !== []) {
            self::moveAttachmentJobs(array_values($rows->pluck('id')->map(fn ($id) => (int) $id)->all()));
            Artisan::call('queue:retry', ['id' => $ids]);
        }

        return count($ids);
    }

    /**
     * queue:retry returns a job to the queue it failed in. An attachment job that failed in the default queue (before
     * milestone 28) would hold up the worker of light jobs, so the chosen rows of the three attachment jobs go back to
     * the attachment queue (clarification 13); other jobs keep their queue.
     *
     * @param  list<int>  $ids
     */
    private static function moveAttachmentJobs(array $ids): void
    {
        DB::table('failed_jobs')->whereIn('id', $ids)->whereIn('payload->displayName', Queues::EXTRACTION_JOBS)->update(['queue' => Queues::EXTRACTION]);
    }

    private static function jobName(string $payload): string
    {
        $data = json_decode($payload, true);
        $name = is_array($data) && is_string($data['displayName'] ?? null) ? $data['displayName'] : 'unknown';

        return substr((string) preg_replace('/[^A-Za-z0-9_]/', '', class_basename($name)), 0, 80) ?: 'unknown';
    }

    /**
     * The short name of the exception class only, e.g. "QueryException" — never its message or trace.
     */
    private static function errorCode(string $exception): string
    {
        $first = strtok($exception, ":\n");

        return substr((string) preg_replace('/[^A-Za-z0-9_]/', '', class_basename(is_string($first) ? trim($first) : '')), 0, 80) ?: 'unknown';
    }

    private static function finishedAt(mixed $run): ?string
    {
        return is_array($run) && is_string($run['finished_at'] ?? null) ? $run['finished_at'] : null;
    }
}
