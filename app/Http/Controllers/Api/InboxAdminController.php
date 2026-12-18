<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditLog;
use App\Enums\InboxItemStatus;
use App\Http\Controllers\Controller;
use App\Inbox\InboxConfig;
use App\Inbox\InboxScanner;
use App\Inbox\InboxSources;
use App\Jobs\ScanInbox;
use App\Models\InboxItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class InboxAdminController extends Controller
{
    public function __construct(private readonly AuditLog $audit, private readonly InboxConfig $config) {}

    /**
     * Configuration check, last run and counts. The watched path is returned only here (admin only);
     * archive paths of items never leave the server.
     */
    public function status(InboxSources $sources): JsonResponse
    {
        $counts = InboxItem::query()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $failed = InboxItem::query()
            ->with('mailAccount:id,name')
            ->where('status', InboxItemStatus::Failed->value)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit((int) config('contexico.inbox.failed_list_limit'))
            ->get();
        $enabled = $this->config->enabled();

        return response()->json(['data' => [
            'enabled' => $enabled,
            'path' => $this->config->inboxPath(),
            'active' => $sources->active(),
            'problems' => $enabled ? $this->config->problems() : [],
            'warnings' => $enabled ? $this->config->warnings() : [],
            'last_run' => Cache::get(InboxScanner::LAST_RUN),
            'scan_requested_at' => InboxScanner::state()['requested_at'] ?? null,
            'scan_started_at' => InboxScanner::state()['started_at'] ?? null,
            'scan_finished_at' => InboxScanner::state()['finished_at'] ?? null,
            'counts' => collect(InboxItemStatus::cases())->mapWithKeys(fn (InboxItemStatus $status) => [$status->value => (int) ($counts[$status->value] ?? 0)])->all(),
            'failed' => $failed->map(fn (InboxItem $item) => [
                'id' => $item->id,
                'original_name' => $item->original_name,
                'error_code' => $item->error_code?->value,
                'attempts' => $item->attempts,
                'archive' => $item->archive_kind,
                'source' => $item->sourceDetails(),
                'retryable' => $item->error_code?->isRetryable() === true && $item->source_kind === InboxItem::SOURCE_FOLDER,
                'updated_at' => $item->updated_at,
            ])->values(),
        ]]);
    }

    public function scan(Request $request): JsonResponse
    {
        $lock = InboxScanner::lock();

        if (InboxScanner::requestPending() || ! $lock->get()) {
            return response()->json(['message' => __('dms.inbox.import.already_running'), 'data' => ['result' => 'already_running']]);
        }

        $lock->release();
        $this->audit->recordInboxScan($request, ['enabled' => $this->config->enabled()]);
        InboxScanner::mark('requested_at');
        ScanInbox::dispatch();

        return response()->json(['data' => ['result' => 'started']], 202);
    }
}
