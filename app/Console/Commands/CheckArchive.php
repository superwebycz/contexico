<?php

namespace App\Console\Commands;

use App\Models\ArchiveCheckFinding;
use App\Models\ArchiveCheckRun;
use App\Storage\StorageUnavailableException;
use App\System\ArchiveCheck;
use App\System\ArchiveCheckSettings;
use App\System\ArchiveQuarantine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * contexico:archive-check (milestone 29, T10): the archive check in the terminal, synchronously, with the same service
 * as the nightly check. It deletes nothing and ends with 1 only when the check finds an error (warnings and
 * information do not change the code) and with 2 when a check already runs. --quarantine instead moves orphan files
 * older than an hour into the quarantine of the document storage (ArchiveQuarantine, at most 1 000 a run unless
 * --max says more); it starts no check and never changes the database. Keys of orphan files reach only this terminal
 * (--list-orphans), never the log, the API or the interface (P-19).
 */
class CheckArchive extends Command
{
    public const ALREADY_RUNNING = 2;

    protected $signature = 'contexico:archive-check
        {--full : Verify the content (SHA-256) of every file}
        {--limit= : Verify the content of at most this many GB (0 = no content verification; default: the nightly amount)}
        {--list-orphans : Also print the keys of orphan files with their size and age (only in this terminal)}
        {--quarantine : Instead of a check, move orphan files older than one hour to _quarantine/<date>/ of the document storage}
        {--max= : With --quarantine, move at most this many files (default 1000)}
        {--background : For the nightly schedule only: start a light check with the nightly amount as batches in the attachment queue and end at once}';

    protected $description = 'Check the archive (stored files, orphan files, thumbnails, incoming originals, texts); deletes nothing';

    public function handle(ArchiveCheck $check, ArchiveQuarantine $quarantine, ArchiveCheckSettings $settings): int
    {
        $refused = $this->refused();
        if ($refused !== null) {
            $this->error(__('dms.system.archive.cli.'.$refused));

            return self::FAILURE;
        }

        return match (true) {
            (bool) $this->option('quarantine') => $this->quarantine($quarantine),
            (bool) $this->option('background') => $this->background($check, $settings),
            default => $this->check($check, $settings),
        };
    }

    /**
     * The key of the message of options that do not fit together, refused before any work.
     */
    private function refused(): ?string
    {
        $limit = $this->option('limit');
        $max = $this->option('max');

        return match (true) {
            $this->option('background') && ($this->option('quarantine') || $this->option('full') || $limit !== null || $this->option('list-orphans') || $max !== null) => 'option_background',
            $this->option('quarantine') && ($this->option('full') || $limit !== null || $this->option('list-orphans')) => 'option_quarantine',
            $max !== null && (! $this->option('quarantine') || ! is_string($max) || preg_match('/^[1-9][0-9]{0,8}$/', $max) !== 1) => 'option_max',
            $this->option('full') && $limit !== null => 'option_full_limit',
            $limit !== null && (! is_string($limit) || preg_match('/^(0|[1-9][0-9]{0,5})$/', $limit) !== 1) => 'option_limit',
            default => null,
        };
    }

    /**
     * Moves orphan files into the quarantine (--quarantine, at most --max per run) and prints the counts.
     */
    private function quarantine(ArchiveQuarantine $quarantine): int
    {
        $max = $this->option('max');

        try {
            $result = $quarantine->run(is_string($max) ? (int) $max : ArchiveQuarantine::DEFAULT_MAX);
        } catch (StorageUnavailableException) {
            $this->error(__('dms.system.archive.cli.quarantine_unavailable'));

            return self::FAILURE;
        }

        $this->info(__('dms.system.archive.cli.quarantine', $result));

        return self::SUCCESS;
    }

    /**
     * The nightly check of the schedule (T9): a light check with the nightly amount of the settings, started as a queued
     * run whose batches go to the attachment queue; it ends at once with 0, or with 2 when a check already runs.
     */
    private function background(ArchiveCheck $check, ArchiveCheckSettings $settings): int
    {
        $run = $check->startInBackground(ArchiveCheckRun::LIGHT, 'schedule', $settings->hashLimitBytes());
        if ($run === null) {
            $this->warn(__('dms.system.archive.cli.running', ['id' => $check->active()->id ?? '?']));

            return self::ALREADY_RUNNING;
        }

        $this->line(__('dms.system.archive.cli.queued', ['id' => $run->id]));

        return self::SUCCESS;
    }

    /**
     * Runs one check synchronously in the terminal and prints its summary; 1 when it found an error, 2 when another
     * check is running.
     */
    private function check(ArchiveCheck $check, ArchiveCheckSettings $settings): int
    {
        $full = (bool) $this->option('full');
        $limit = $this->option('limit');
        $bytes = $full ? null : (is_string($limit) ? (int) $limit * ArchiveCheck::GB : $settings->hashLimitBytes());

        $run = $check->start($full ? ArchiveCheckRun::FULL : ArchiveCheckRun::LIGHT, 'terminal', $bytes);
        if ($run === null) {
            $this->warn(__('dms.system.archive.cli.running', ['id' => $check->active()->id ?? '?']));

            return self::ALREADY_RUNNING;
        }

        $this->line(match (true) {
            $bytes === null => __('dms.system.archive.cli.started_full', ['id' => $run->id]),
            $bytes === 0 => __('dms.system.archive.cli.started_light_only', ['id' => $run->id]),
            default => __('dms.system.archive.cli.started_light', ['id' => $run->id, 'limit' => intdiv($bytes, ArchiveCheck::GB)]),
        });
        if (function_exists('pcntl_signal')) {
            $this->trap([SIGINT, SIGTERM], function () use ($check, $run): void {
                $check->fail($run, 'interrupted');
                exit(130);
            });
        }

        $started = microtime(true);
        try {
            $check->advance($run, null, $this->option('list-orphans') ? $this->orphanPrinter() : null);
        } catch (Throwable $e) {
            $check->fail($run, 'exception');
            Log::warning('Archive check failed', ['run_id' => $run->id, 'exception' => $e::class]);
            $this->error(__('dms.system.archive.cli.failed', ['id' => $run->id, 'error' => class_basename($e)]));

            return self::FAILURE;
        }

        $run->refresh();
        if ($run->status !== ArchiveCheckRun::DONE) {
            $this->error(__('dms.system.archive.cli.failed', ['id' => $run->id, 'error' => (string) $run->error]));

            return self::FAILURE;
        }

        $totals = $this->summary($run, microtime(true) - $started);

        return $totals['error'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return \Closure(string, int, int): void
     */
    private function orphanPrinter(): \Closure
    {
        $first = true;

        return function (string $key, int $size, int $age) use (&$first): void {
            if ($first) {
                $this->line(__('dms.system.archive.cli.orphans'));
                $first = false;
            }
            $this->line(sprintf('  %s  %d B  %d h', $key, $size, intdiv($age, 3600)));
        };
    }

    /**
     * Prints the counts of the run by kind and severity and what was not checked.
     *
     * @return array{error: int, warning: int, info: int}
     */
    private function summary(ArchiveCheckRun $run, float $seconds): array
    {
        $counts = $run->counts ?? [];
        $this->line(__('dms.system.archive.cli.finished', ['seconds' => number_format($seconds, 1, '.', ''), 'files' => $run->files_done, 'size' => number_format($run->bytes_done / 1024 ** 2, 1, '.', '')]));

        $lines = 0;
        foreach (ArchiveCheck::KINDS as $kind) {
            foreach ([ArchiveCheckFinding::ERROR => 'red', ArchiveCheckFinding::WARNING => 'yellow', ArchiveCheckFinding::INFO => 'default'] as $severity => $color) {
                $count = (int) ($counts['kinds'][$kind][$severity] ?? 0);
                if ($count === 0) {
                    continue;
                }
                $bytes = $kind === ArchiveCheck::ORPHAN_FILES ? ' ('.__('dms.system.archive.cli.orphan_bytes', ['size' => number_format((int) ($counts['orphan_bytes'] ?? 0) / 1024 ** 2, 1, '.', '')]).')' : '';
                $this->line(sprintf('  <fg=%s>%-12s</> %s: %d%s', $color, '['.__('dms.system.archive.severities.'.$severity).']', __('dms.system.archive.kinds.'.$kind), $count, $bytes));
                $lines++;
            }
        }
        foreach ((array) ($counts['skipped'] ?? []) as $skipped) {
            $this->line('  '.__('dms.system.archive.skipped.'.$skipped));
        }
        if ($lines === 0) {
            $this->info(__('dms.system.archive.cli.nothing'));
        }

        $totals = ArchiveCheck::totals($counts);
        $this->line(__('dms.system.summary', ['errors' => $totals['error'], 'warnings' => $totals['warning']]));

        return $totals;
    }
}
