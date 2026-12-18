<?php

namespace App\Console\Commands;

use App\System\ServiceSupervisor;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class Services extends Command
{
    private const MARKER = '# contexico-services';

    protected $signature = 'contexico:services {--once : One pass, then stop what was started and exit} {--install : Start the supervisor at boot (an @reboot entry in the crontab of this user)} {--uninstall : Remove the @reboot entry}';

    protected $description = 'Keep the startup services switched on in Settings running (one instance at a time)';

    public function handle(ServiceSupervisor $supervisor): int
    {
        if ($this->option('install') || $this->option('uninstall')) {
            return $this->crontab((bool) $this->option('install'));
        }

        $lock = fopen((string) config('contexico.services.lock_file'), 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->info('The supervisor already runs.');

            return self::SUCCESS;
        }

        $running = true;
        $this->trap([SIGTERM, SIGINT, SIGHUP], function () use (&$running) {
            $running = false;
        });

        do {
            try {
                $supervisor->tick(PHP_BINARY);
            } catch (\Throwable $e) {
                $this->warn(date(DATE_ATOM).' check failed, trying again in the next pass: '.$e->getMessage());
            }
            for ($slept = 0; $running && ! $this->option('once') && $slept < (int) config('contexico.services.poll_seconds'); $slept++) {
                sleep(1);
            }
        } while ($running && ! $this->option('once'));

        $supervisor->stopAll();
        flock($lock, LOCK_UN);

        return self::SUCCESS;
    }

    private function crontab(bool $install): int
    {
        $list = new Process(['crontab', '-l']);
        $list->run();
        $lines = array_values(array_filter(explode("\n", $list->isSuccessful() ? $list->getOutput() : ''), fn (string $line) => $line !== '' && ! str_contains($line, self::MARKER.' '.base_path())));

        if ($install) {
            $lines[] = sprintf('@reboot cd %s && %s artisan contexico:services >> %s 2>&1 %s %s', escapeshellarg(base_path()), escapeshellarg(PHP_BINARY), escapeshellarg(storage_path('logs/services.log')), self::MARKER, base_path());
        }

        $write = new Process(['crontab', '-']);
        $write->setInput(implode("\n", $lines)."\n");
        $write->run();

        if (! $write->isSuccessful()) {
            $this->error('crontab failed: '.trim($write->getErrorOutput()));

            return self::FAILURE;
        }

        $this->info($install ? 'The supervisor starts at boot (crontab @reboot). Start it now: php artisan contexico:services' : 'The @reboot entry was removed.');

        return self::SUCCESS;
    }
}
