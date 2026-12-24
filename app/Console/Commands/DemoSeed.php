<?php

namespace App\Console\Commands;

use App\Settings\Locales;
use App\System\DemoData;
use Illuminate\Console\Command;

class DemoSeed extends Command
{
    protected $signature = 'contexico:demo-seed {--locale= : Language of the demo data (cs or en); by default the default language of the instance}';

    protected $description = 'Fill a fresh installation with fictitious demo data in the language of the instance (refuses a database with real data; safe to repeat)';

    public function handle(DemoData $demo): int
    {
        $option = $this->option('locale');
        $locale = is_string($option) ? Locales::supported($option) : $demo->defaultLocale();
        if ($locale === null) {
            $this->error(__('dms.demo.locale', ['codes' => implode(', ', Locales::codes())]));

            return self::FAILURE;
        }

        if ($demo->alreadySeeded()) {
            $this->info(__('dms.demo.already'));

            return self::SUCCESS;
        }

        $refusal = $demo->refusal();
        if ($refusal !== null) {
            $this->error(__('dms.demo.refused.'.$refusal));
            if ($refusal !== 'no_administrator') {
                $this->line(__('dms.demo.how'));
            }

            return self::FAILURE;
        }

        $passwords = $demo->seed($locale);

        $this->info(__('dms.demo.done', ['language' => Locales::name(DemoData::dataLocale($locale))]));
        $this->line(__('dms.demo.passwords'));
        foreach ($passwords as $email => $password) {
            $this->line(sprintf('  %-32s %s', $email, $password));
        }
        $this->newLine();
        $this->line(__('dms.demo.files', ['path' => DemoData::filesPath($locale)]));

        return self::SUCCESS;
    }
}
