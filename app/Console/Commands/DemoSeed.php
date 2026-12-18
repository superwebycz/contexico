<?php

namespace App\Console\Commands;

use App\System\DemoData;
use Illuminate\Console\Command;

class DemoSeed extends Command
{
    protected $signature = 'contexico:demo-seed';

    protected $description = 'Fill a fresh installation with fictitious demo data (refuses a database with real data; safe to repeat)';

    public function handle(DemoData $demo): int
    {
        if ($demo->alreadySeeded()) {
            $this->info(__('dms.demo.already'));

            return self::SUCCESS;
        }

        $refusal = $demo->refusal();
        if ($refusal !== null) {
            $this->error(__('dms.demo.refused.'.$refusal));
            $this->line(__('dms.demo.how'));

            return self::FAILURE;
        }

        $passwords = $demo->seed();

        $this->info(__('dms.demo.done'));
        $this->line(__('dms.demo.passwords'));
        foreach ($passwords as $email => $password) {
            $this->line(sprintf('  %-32s %s', $email, $password));
        }
        $this->newLine();
        $this->line(__('dms.demo.files'));

        return self::SUCCESS;
    }
}
