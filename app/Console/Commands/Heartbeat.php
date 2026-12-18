<?php

namespace App\Console\Commands;

use App\System\Heartbeat as SystemHeartbeat;
use Illuminate\Console\Command;

class Heartbeat extends Command
{
    protected $signature = 'contexico:heartbeat';

    protected $description = 'Record that the scheduler runs and queue a job that records that the queue runs (scheduled every minute)';

    public function handle(SystemHeartbeat $heartbeat): int
    {
        $heartbeat->beat();

        return self::SUCCESS;
    }
}
