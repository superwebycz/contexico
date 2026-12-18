<?php

use App\System\ArchiveCheckSettings;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('contexico:heartbeat')->everyMinute()->withoutOverlapping();
Schedule::command('contexico:inbox-scan')->everyMinute()->withoutOverlapping()->runInBackground();
Schedule::command('contexico:mail-fetch --background')->everyMinute()->withoutOverlapping(15)->runInBackground();
Schedule::command('contexico:modules-scan')->everyFiveMinutes()->withoutOverlapping()->runInBackground();
Schedule::command('contexico:webhooks-dispatch')->everyMinute()->withoutOverlapping()->runInBackground();
Schedule::command('contexico:webhooks-prune')->daily()->withoutOverlapping();
Schedule::command('contexico:usage-prune')->daily()->withoutOverlapping();
Schedule::command('contexico:archive-check --background')->everyMinute()->withoutOverlapping()->when(fn () => app(ArchiveCheckSettings::class)->due());
