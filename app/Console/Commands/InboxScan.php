<?php

namespace App\Console\Commands;

use App\Inbox\InboxScanner;
use Illuminate\Console\Command;

class InboxScan extends Command
{
    protected $signature = 'contexico:inbox-scan {--limit= : At most this many files in this run (default INBOX_BATCH_SIZE)}';

    protected $description = 'Take files over from the watched folder into incoming items (idempotent; scheduled every minute)';

    public function handle(InboxScanner $scanner): int
    {
        $limit = $this->option('limit');
        $summary = $scanner->run(is_numeric($limit) ? max(0, (int) $limit) : null);

        $this->line(match ($summary['result']) {
            'disabled' => 'Inbox import is disabled (INBOX_ENABLED / INBOX_PATH).',
            'locked' => 'A scan is already running.',
            'config_error' => 'The inbox configuration is invalid; see the administration.',
            default => sprintf(
                'Taken over: %d, rejected: %d, skipped: %d, errors: %d, waiting: %d (recovered: %d).',
                $summary['imported'], $summary['rejected'], $summary['skipped'], $summary['failed'], $summary['pending'], $summary['recovered'],
            ),
        });

        return self::SUCCESS;
    }
}
