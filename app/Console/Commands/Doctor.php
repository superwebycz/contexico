<?php

namespace App\Console\Commands;

use App\System\Doctor as SystemDoctor;
use Illuminate\Console\Command;

class Doctor extends Command
{
    protected $signature = 'contexico:doctor';

    protected $description = 'Check the environment (PHP, database, storage, OCR tools, queue and scheduler, configuration) and advise how to fix problems; changes nothing';

    public function handle(SystemDoctor $doctor): int
    {
        $checks = $doctor->run();
        $area = null;

        foreach ($checks as $check) {
            if ($check['area'] !== $area) {
                $area = $check['area'];
                $this->newLine();
                $this->line('<options=bold>'.__('dms.system.areas.'.$area).'</>');
            }

            $ok = $check['status'] === 'ok';
            $color = ['ok' => 'green', 'warning' => 'yellow', 'error' => 'red'][$check['status']];
            $this->line(sprintf('  <fg=%s>%-9s</> %s', $color, '['.__('dms.system.statuses.'.$check['status']).']', __('dms.system.checks.'.$check['key'].'.'.($ok ? 'ok' : 'problem'), $check['params'])));

            if (! $ok) {
                $this->line('            → '.__('dms.system.checks.'.$check['key'].'.advice', $check['params']));
            }
        }

        $statuses = array_count_values(array_column($checks, 'status'));
        $this->newLine();
        $this->line(__('dms.system.summary', ['errors' => $statuses['error'] ?? 0, 'warnings' => $statuses['warning'] ?? 0]));

        return SystemDoctor::failed($checks) ? self::FAILURE : self::SUCCESS;
    }
}
