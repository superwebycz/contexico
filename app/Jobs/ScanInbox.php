<?php

namespace App\Jobs;

use App\Inbox\InboxScanner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Manual scan started from the administration; runs in the queue worker under the same lock as the
 * scheduled scan, so the web server is never blocked by it.
 */
class ScanInbox implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout;

    public int $uniqueFor;

    public function __construct()
    {
        $this->timeout = (int) config('contexico.inbox.lock_seconds');
        $this->uniqueFor = (int) config('contexico.inbox.lock_seconds');
    }

    public function handle(InboxScanner $scanner): void
    {
        $scanner->run();
    }
}
