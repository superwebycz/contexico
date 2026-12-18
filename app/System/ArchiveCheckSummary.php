<?php

namespace App\System;

use App\Models\ArchiveCheckFinding;
use App\Models\ArchiveCheckRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The state of the archive for the row Archiv of contexico:doctor and System status and for the key archive of the
 * status snapshot (milestone 29, refinement 5, T14): the last finished check decides, an error makes it error, a
 * warning makes it warning; a check that did not finish after it is a warning too. Before the first check it is ok;
 * before the first migration it reads nothing (contexico:install runs Doctor on an empty database).
 */
class ArchiveCheckSummary
{
    public const FINDINGS_PER_PAGE = 50;

    /**
     * Kinds stored as one finding each (the others are only counted, or one summary finding counts many keys).
     */
    private const STORED_ONE_BY_ONE = [ArchiveCheck::FILE_MISSING, ArchiveCheck::FILE_SIZE, ArchiveCheck::FILE_HASH, ArchiveCheck::FILE_UNREADABLE, ArchiveCheck::THUMBNAIL_LOST, ArchiveCheck::INBOX_ORIGINAL];

    /**
     * @return array{status: 'ok'|'warning'|'error', ran: bool, unfinished: bool, last_finished_at: string|null, errors: int, warnings: int}
     */
    public function latest(): array
    {
        if (! Schema::hasTable('archive_check_runs')) {
            return ['status' => 'ok', 'ran' => false, 'unfinished' => false, 'last_finished_at' => null, 'errors' => 0, 'warnings' => 0];
        }

        $done = ArchiveCheckRun::query()->where('status', ArchiveCheckRun::DONE)->orderByDesc('id')->first();
        $ended = ArchiveCheckRun::query()->whereIn('status', [ArchiveCheckRun::DONE, ArchiveCheckRun::FAILED])->orderByDesc('id')->first();
        $unfinished = $ended !== null && $ended->status === ArchiveCheckRun::FAILED;
        $totals = ArchiveCheck::totals($done?->counts);

        return [
            'status' => $totals['error'] > 0 ? 'error' : ($totals['warning'] > 0 || $unfinished ? 'warning' : 'ok'),
            'ran' => $done !== null,
            'unfinished' => $unfinished,
            'last_finished_at' => $done?->finished_at?->toIso8601String(),
            'errors' => $totals['error'],
            'warnings' => $totals['warning'],
        ];
    }

    /**
     * The archive check for System status (T12, T13): the running check with its progress, the last finished check
     * with its counts by kind and severity, whether the latest check that ended did not finish, and one page of the
     * stored errors and warnings of the last finished check with the document, attachment or incoming item they belong
     * to. Ids, names of files and numbers only, never a storage key, a path or an archive path (P-19).
     *
     * @return array{running: array<string, mixed>|null, last: array<string, mixed>|null, unfinished: bool, findings: array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, per_page: int, total: int}}}
     */
    public function report(int $page): array
    {
        $running = ArchiveCheckRun::query()->whereIn('status', [ArchiveCheckRun::QUEUED, ArchiveCheckRun::RUNNING])->orderByDesc('id')->first();
        $last = ArchiveCheckRun::query()->where('status', ArchiveCheckRun::DONE)->orderByDesc('id')->first();
        $ended = ArchiveCheckRun::query()->whereIn('status', [ArchiveCheckRun::DONE, ArchiveCheckRun::FAILED])->orderByDesc('id')->first();

        return [
            'running' => $running === null ? null : self::progress($running),
            'last' => $last === null ? null : [...self::progress($last), ...self::counts($last)],
            'unfinished' => $ended !== null && $ended->status === ArchiveCheckRun::FAILED,
            'findings' => self::findings($last, $page),
        ];
    }

    /**
     * The state and progress of a run (T8): phase, files and bytes of the content verification, its amount and times.
     *
     * @return array{id: int, kind: string, source: string, status: string, phase: string, error: string|null, files_done: int, files_total: int, bytes_done: int, bytes_total: int, hash_limit_bytes: int|null, started_at: string|null, finished_at: string|null, updated_at: string|null}
     */
    public static function progress(ArchiveCheckRun $run): array
    {
        return [
            'id' => $run->id, 'kind' => $run->kind, 'source' => $run->source, 'status' => $run->status, 'phase' => $run->phase, 'error' => $run->error,
            'files_done' => $run->files_done, 'files_total' => $run->files_total, 'bytes_done' => $run->bytes_done, 'bytes_total' => $run->bytes_total, 'hash_limit_bytes' => $run->hash_limit_bytes,
            'started_at' => $run->started_at?->toIso8601String(), 'finished_at' => $run->finished_at?->toIso8601String(), 'updated_at' => $run->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The counts of a run by kind and severity, the bytes of orphan files, what was not checked, the totals by severity
     * and how many findings were stored of how many found (at most ArchiveCheck::FINDINGS_CAP are stored).
     *
     * @return array{kinds: array<string, array<string, int>>, orphan_bytes: int, skipped: list<string>, totals: array{error: int, warning: int, info: int}, findings_stored: int, findings_total: int}
     */
    private static function counts(ArchiveCheckRun $run): array
    {
        $counts = $run->counts ?? [];
        $kinds = [];
        foreach ((array) ($counts['kinds'] ?? []) as $kind => $severities) {
            foreach ((array) $severities as $severity => $count) {
                $kinds[(string) $kind][(string) $severity] = (int) $count;
            }
        }
        $total = DB::table('archive_check_findings')->where('run_id', $run->id)->where('kind', ArchiveCheck::STORAGE_UNAVAILABLE)->count();
        foreach (self::STORED_ONE_BY_ONE as $kind) {
            $total += array_sum($kinds[$kind] ?? []);
        }

        return [
            'kinds' => $kinds,
            'orphan_bytes' => (int) ($counts['orphan_bytes'] ?? 0),
            'skipped' => array_values(array_map(fn (mixed $skipped) => (string) $skipped, (array) ($counts['skipped'] ?? []))),
            'totals' => ArchiveCheck::totals($counts),
            'findings_stored' => $run->findings_stored,
            'findings_total' => max($run->findings_stored, $total),
        ];
    }

    /**
     * One page of the stored errors and warnings of a run, errors first: the kind, severity, sizes and the document
     * with the name of its attachment, or the incoming item with its name.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    private static function findings(?ArchiveCheckRun $run, int $page): array
    {
        $query = fn () => DB::table('archive_check_findings')->where('archive_check_findings.run_id', $run->id ?? 0)
            ->whereIn('archive_check_findings.severity', [ArchiveCheckFinding::ERROR, ArchiveCheckFinding::WARNING]);
        $total = $query()->count();
        $rows = $query()
            ->leftJoin('document_files', 'document_files.id', '=', 'archive_check_findings.document_file_id')
            ->leftJoin('inbox_items', 'inbox_items.id', '=', 'archive_check_findings.inbox_item_id')
            ->orderBy('archive_check_findings.severity')->orderBy('archive_check_findings.id')
            ->forPage($page, self::FINDINGS_PER_PAGE)
            ->get([
                'archive_check_findings.id', 'archive_check_findings.kind', 'archive_check_findings.severity', 'archive_check_findings.document_file_id', 'archive_check_findings.inbox_item_id',
                'archive_check_findings.expected_size', 'archive_check_findings.actual_size', 'document_files.document_id', 'document_files.original_name as file_name', 'inbox_items.original_name as item_name',
            ]);

        return [
            'data' => array_values($rows->map(fn (object $row) => [
                'id' => (int) $row->id,
                'kind' => (string) $row->kind,
                'severity' => (string) $row->severity,
                'document_id' => $row->document_id === null ? null : (int) $row->document_id,
                'file_id' => $row->document_file_id === null ? null : (int) $row->document_file_id,
                'inbox_item_id' => $row->inbox_item_id === null ? null : (int) $row->inbox_item_id,
                'name' => $row->file_name ?? $row->item_name,
                'expected_size' => $row->expected_size === null ? null : (int) $row->expected_size,
                'actual_size' => $row->actual_size === null ? null : (int) $row->actual_size,
            ])->all()),
            'meta' => ['current_page' => $page, 'last_page' => max(1, (int) ceil($total / self::FINDINGS_PER_PAGE)), 'per_page' => self::FINDINGS_PER_PAGE, 'total' => $total],
        ];
    }
}
