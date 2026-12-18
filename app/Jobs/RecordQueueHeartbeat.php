<?php

namespace App\Jobs;

use App\System\Heartbeat;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RecordQueueHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function handle(Heartbeat $heartbeat): void
    {
        $heartbeat->stamp(Heartbeat::QUEUE);
    }
}
