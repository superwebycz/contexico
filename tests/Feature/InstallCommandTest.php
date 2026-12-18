<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\System\SystemProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class InstallCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private string $passwordFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/contexico-install-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->directory);
        File::put($this->directory.'/.env', "APP_NAME=Contexico\nAPP_KEY=\nDB_CONNECTION=mariadb\n");
        $this->app->useEnvironmentPath($this->directory);
        $this->passwordFile = $this->directory.'/password.txt';
        File::put($this->passwordFile, "Silne-heslo-2026\n");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function install(array $options = [], bool $interactive = false): PendingCommand
    {
        $command = $this->artisan('contexico:install', $interactive ? $options : [...$options, '--no-interaction' => true]);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    /**
     * @return array<string, mixed>
     */
    private function admin(): array
    {
        return ['--name' => 'Jana Správcová', '--email' => 'jana@example.test', '--password-file' => $this->passwordFile];
    }

    public function test_an_empty_database_gets_one_administrator_and_nothing_else(): void
    {
        $this->install($this->admin())->expectsOutputToContain('APP_KEY byl vytvořen')->expectsOutputToContain('Správce jana@example.test byl vytvořen.')
            ->expectsOutputToContain('contexico:demo-seed')->doesntExpectOutputToContain('Silne-heslo-2026')->assertExitCode(0)->run();

        $admin = User::query()->sole();
        $this->assertSame(['Jana Správcová', 'jana@example.test', true, true, false], [$admin->name, $admin->email, $admin->isAdmin(), $admin->active, $admin->must_change_password]);
        $this->assertTrue(Hash::check('Silne-heslo-2026', $admin->password));
        $this->assertSame([0, 0, 0], [Department::query()->count(), DocumentType::query()->count(), Document::query()->count()]);
        $this->assertSame(['user_id' => $admin->id, 'role' => 'Správce', 'generated_password' => false, 'via' => 'install'], AuditEvent::query()->where('event', AuditEventType::UserCreated->value)->sole()->context);
        $this->assertMatchesRegularExpression('/^APP_KEY=base64:[A-Za-z0-9+\/=]{44}$/m', File::get($this->directory.'/.env'));
        $this->assertStringContainsString("APP_NAME=Contexico\n", File::get($this->directory.'/.env'), 'The rest of .env is untouched.');
    }

    public function test_an_existing_app_key_is_never_overwritten_and_a_repeated_run_is_safe(): void
    {
        File::put($this->directory.'/.env', "APP_KEY=base64:existujici-klic-nemenit\n");

        $this->install($this->admin())->expectsOutputToContain('APP_KEY už je nastavený')->assertExitCode(0)->run();
        $this->install($this->admin())->expectsOutputToContain('V databázi už jsou uživatelé')->assertExitCode(0)->run();

        $this->assertSame("APP_KEY=base64:existujici-klic-nemenit\n", File::get($this->directory.'/.env'));
        $this->assertDatabaseCount('users', 1);
    }

    public function test_a_database_with_users_gets_no_administrator(): void
    {
        $existing = User::factory()->create(['email' => 'stavajici@example.test']);

        $this->install($this->admin())->expectsOutputToContain('správce se nevytváří')->assertExitCode(0)->run();

        $this->assertSame([$existing->id], User::query()->pluck('id')->all());
        $this->assertFalse($existing->refresh()->isAdmin(), 'Existing users are not promoted.');
    }

    public function test_the_password_is_never_a_command_line_option(): void
    {
        $definition = Artisan::all()['contexico:install']->getDefinition();

        $this->assertFalse($definition->hasOption('password'));
        $this->assertSame(['name', 'email', 'password-file'], array_values(array_intersect(array_keys($definition->getOptions()), ['name', 'email', 'password', 'password-file'])));
    }

    public function test_password_rules_and_missing_input_are_refused_without_creating_anyone(): void
    {
        File::put($this->passwordFile, "kratke\n");
        $this->install($this->admin())->expectsOutputToContain('10')->assertExitCode(1)->run();

        $this->install(['--name' => 'Jana', '--email' => 'jana@example.test'])->expectsOutputToContain('--password-file')->assertExitCode(1)->run();
        $this->install([...$this->admin(), '--password-file' => $this->directory.'/neexistuje'])->expectsOutputToContain('Soubor s heslem neexistuje')->assertExitCode(1)->run();
        File::put($this->passwordFile, "Silne-heslo-2026\n");
        $this->install([...$this->admin(), '--email' => 'neni-email'])->assertExitCode(1)->run();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_interactive_installation_asks_and_confirms_the_password(): void
    {
        $this->install([], true)->expectsQuestion('Jméno prvního správce', 'Petr Správce')->expectsQuestion('E-mail prvního správce', 'petr@example.test')
            ->expectsQuestion('Heslo (aspoň 10 znaků, písmena i číslice)', 'Silne-heslo-2026')->expectsQuestion('Heslo znovu', 'Jine-heslo-2026')
            ->expectsOutputToContain('Hesla se neshodují')->assertExitCode(1)->run();
        $this->assertDatabaseCount('users', 0);

        $this->install([], true)->expectsQuestion('Jméno prvního správce', 'Petr Správce')->expectsQuestion('E-mail prvního správce', 'petr@example.test')
            ->expectsQuestion('Heslo (aspoň 10 znaků, písmena i číslice)', 'Silne-heslo-2026')->expectsQuestion('Heslo znovu', 'Silne-heslo-2026')
            ->assertExitCode(0)->run();
        $this->assertSame('petr@example.test', User::query()->sole()->email);
    }

    public function test_environment_problems_end_with_advice_not_an_exception(): void
    {
        File::delete($this->directory.'/.env');
        $this->install($this->admin())->expectsOutputToContain('Zkopírujte .env.example do .env')->assertExitCode(1)->run();

        $this->app->instance(SystemProbe::class, new class extends SystemProbe
        {
            public function extensionLoaded(string $name): bool
            {
                return $name !== 'pdo_mysql';
            }
        });
        File::put($this->directory.'/.env', "APP_KEY=\n");
        $this->install($this->admin())->expectsOutputToContain('Chybí rozšíření PHP: pdo_mysql.')->expectsOutputToContain('Instalace se přerušila')->assertExitCode(1)->run();

        $this->assertSame("APP_KEY=\n", File::get($this->directory.'/.env'), 'Nothing is changed when the environment is not ready.');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_missing_extensions_for_office_text_only_warn_and_the_installation_goes_on(): void
    {
        $this->app->instance(SystemProbe::class, new class extends SystemProbe
        {
            public function extensionLoaded(string $name): bool
            {
                return ! in_array($name, ['zip', 'xmlreader'], true);
            }

            public function binaryAvailable(string $binary): bool
            {
                return $binary !== 'prlimit' && parent::binaryAvailable($binary);
            }
        });

        $this->install($this->admin())->doesntExpectOutputToContain('Instalace se přerušila')->doesntExpectOutputToContain('pro text Office')
            ->expectsOutputToContain('Správce jana@example.test byl vytvořen.')->assertExitCode(0)->run();

        $this->assertSame('jana@example.test', User::query()->sole()->email);
    }
}
