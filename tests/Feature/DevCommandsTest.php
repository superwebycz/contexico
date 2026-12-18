<?php

namespace Tests\Feature;

use Illuminate\Foundation\DevCommands;
use Tests\TestCase;

class DevCommandsTest extends TestCase
{
    public function test_composer_dev_starts_the_web_server_the_queue_and_the_scheduler(): void
    {
        $commands = array_column(DevCommands::commands(), 'command', 'name');

        $this->assertSame([
            'server' => 'php artisan serve',
            'queue' => 'php artisan queue:listen --queue=default,extraction --timeout=330 --tries=3',
            'scheduler' => 'php artisan schedule:work',
        ], $commands, 'queue:listen loads fresh code for every job, so a code update never needs a worker restart.');
    }
}
