<?php

namespace App\Console\Commands;

use App\Models\User;
use App\System\Doctor;
use App\System\EnvironmentFile;
use App\Users\UserAccounts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class Install extends Command
{
    /**
     * The password is never an option: it would stay in the shell history and the process list.
     */
    protected $signature = 'contexico:install {--name= : Name of the first administrator} {--email= : E-mail of the first administrator} {--password-file= : File whose first line is the administrator password}';

    protected $description = 'Install Contexico: check the environment, create APP_KEY if missing, migrate and create the first administrator (safe to repeat)';

    /**
     * Checks without which the installation cannot continue; the rest only warn.
     */
    private const BLOCKING = ['php_version', 'php_extensions', 'db_connection'];

    public function handle(Doctor $doctor, EnvironmentFile $env, UserAccounts $accounts): int
    {
        $blocking = array_values(array_filter($doctor->run(), fn (array $check) => $check['status'] === 'error' && in_array($check['key'], self::BLOCKING, true)));

        if ($blocking !== []) {
            foreach ($blocking as $check) {
                $this->error(__('dms.system.checks.'.$check['key'].'.problem', $check['params']));
                $this->line('  → '.__('dms.system.checks.'.$check['key'].'.advice', $check['params']));
            }
            $this->line(__('dms.install.aborted'));

            return self::FAILURE;
        }

        try {
            $key = $env->ensureAppKey();
        } catch (RuntimeException) {
            $this->error(__('dms.install.env_missing', ['path' => $env->path()]));

            return self::FAILURE;
        }
        if ($key !== null) {
            config(['app.key' => $key]);
            $this->info(__('dms.install.key_created'));
        } else {
            $this->line(__('dms.install.key_kept'));
        }

        Artisan::call('migrate', ['--force' => true]);
        $this->info(__('dms.install.migrated'));

        if (User::query()->exists()) {
            $this->warn(__('dms.install.users_exist'));
            $this->nextSteps();

            return self::SUCCESS;
        }

        $input = $this->administrator();
        if ($input === null) {
            return self::FAILURE;
        }

        try {
            $user = $accounts->createFirstAdministrator(...$input);
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        } catch (ConflictHttpException) {
            $this->warn(__('dms.install.users_exist'));
            $this->nextSteps();

            return self::SUCCESS;
        }
        $this->info(__('dms.install.admin_created', ['email' => $user->email]));
        $this->nextSteps();

        return self::SUCCESS;
    }

    /**
     * @return array{0: string, 1: string, 2: string}|null name, e-mail, password
     */
    private function administrator(): ?array
    {
        $name = is_string($this->option('name')) ? $this->option('name') : '';
        $email = is_string($this->option('email')) ? $this->option('email') : '';
        $file = $this->option('password-file');

        if ($this->input->isInteractive()) {
            $name = $name !== '' ? $name : (string) $this->ask(__('dms.install.ask_name'));
            $email = $email !== '' ? $email : (string) $this->ask(__('dms.install.ask_email'));
        }

        if (is_string($file) && $file !== '') {
            if (! is_file($file) || ! is_readable($file)) {
                $this->error(__('dms.install.password_file_unreadable'));

                return null;
            }
            $password = rtrim((string) strtok((string) file_get_contents($file), "\n"), "\r");
        } elseif ($this->input->isInteractive()) {
            $password = (string) $this->secret(__('dms.install.ask_password'));
            if ($password !== (string) $this->secret(__('dms.install.ask_password_again'))) {
                $this->error(__('dms.install.password_mismatch'));

                return null;
            }
        } else {
            $this->error(__('dms.install.password_required'));

            return null;
        }

        return [trim($name), trim($email), $password];
    }

    private function nextSteps(): void
    {
        $this->newLine();
        foreach ((array) __('dms.install.next') as $step) {
            $this->line('  • '.$step);
        }
    }
}
