<?php

namespace App\Console\Commands;

use App\Webhooks\WebhookDispatcher;
use Illuminate\Console\Command;

class WebhooksDispatch extends Command
{
    protected $signature = 'contexico:webhooks-dispatch';

    protected $description = 'Send due webhook deliveries (safety net next to the queue; scheduled every minute)';

    public function handle(WebhookDispatcher $dispatcher): int
    {
        $this->line('Attempted deliveries: '.$dispatcher->dispatchDue().'.');

        return self::SUCCESS;
    }
}
