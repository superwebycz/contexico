<?php

namespace App\Console\Commands;

use App\Modules\ModuleUsage;
use Illuminate\Console\Command;

class UsagePrune extends Command
{
    protected $signature = 'contexico:usage-prune';

    protected $description = 'Delete token usage reported by modules that is older than 400 days (scheduled daily)';

    public function handle(ModuleUsage $usage): int
    {
        $this->line('Pruned usage rows: '.$usage->prune().'.');

        return self::SUCCESS;
    }
}
