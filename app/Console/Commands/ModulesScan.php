<?php

namespace App\Console\Commands;

use App\Modules\ModuleRegistry;
use Illuminate\Console\Command;

class ModulesScan extends Command
{
    protected $signature = 'contexico:modules-scan';

    protected $description = 'Compare the module directory with the registered modules (reads manifest.json only; scheduled every 5 minutes)';

    public function handle(ModuleRegistry $registry): int
    {
        $summary = $registry->scan();

        $this->line(match ($summary['result']) {
            'locked' => 'A module scan is already running.',
            'config_error' => 'Modules are disabled or MODULES_PATH is invalid: '.implode(', ', $registry->problems()).'.',
            default => sprintf('New: %d, invalid: %d, changed: %d, missing: %d, removed: %d.', $summary['discovered'], $summary['invalid'], $summary['changed'], $summary['missing'], $summary['removed']),
        });

        return self::SUCCESS;
    }
}
