<?php

namespace Tests\Feature;

use App\Jobs\Queues;
use App\Models\ArchiveCheckRun;
use App\Models\MailAccount;
use App\System\Doctor;
use App\System\Heartbeat;
use App\System\QueueHealth;
use App\System\ServiceSupervisor;
use App\System\StartupServices;
use App\System\SystemProbe;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DoctorTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A healthy simulated environment; each test breaks one thing.
     *
     * @var array<string, mixed>
     */
    private array $env = [
        'php' => '8.3.6', 'missing' => [], 'ini' => ['upload_max_filesize' => '64M', 'post_max_size' => '64M', 'memory_limit' => '256M'],
        'database' => ['ok' => true, 'version' => '10.11.14-MariaDB', 'error' => null], 'token' => '3', 'collation' => 'utf8mb4_unicode_ci',
        'fulltext' => ['documents', 'document_file_texts'], 'pending' => [], 'writable' => true, 'free' => 50.0 * 1024 ** 3,
        'binaries' => true, 'languages' => ['ces', 'eng', 'osd'], 'cached' => true, 'absent' => null,
        'fresh' => ['sampled' => 12, 'missing' => 0, 'tables' => []],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['contexico.inbox.enabled' => false, 'contexico.modules.enabled' => false, 'contexico.documents.max_file_size_kb' => 20480]);
        $this->artisan('contexico:heartbeat');
        app(Heartbeat::class)->stamp(Heartbeat::QUEUE);
    }

    private function probe(): SystemProbe
    {
        $env = &$this->env;

        return new class($env) extends SystemProbe
        {
            /**
             * @param  array<string, mixed>  $env
             */
            public function __construct(private array &$env) {}

            public function phpVersion(): string
            {
                return $this->env['php'];
            }

            public function extensionLoaded(string $name): bool
            {
                return ! in_array($name, $this->env['missing'], true);
            }

            public function ini(string $name): string
            {
                return $this->env['ini'][$name];
            }

            public function database(): array
            {
                return $this->env['database'];
            }

            public function databaseVariable(string $name): ?string
            {
                return $this->env['token'];
            }

            public function databaseCollation(): ?string
            {
                return $this->env['collation'];
            }

            public function fulltextTables(): array
            {
                return $this->env['fulltext'];
            }

            public function pendingMigrations(): array
            {
                return $this->env['pending'];
            }

            public function fulltextMisses(): array
            {
                if ($this->env['fresh'] === 'throw') {
                    throw new RuntimeException('information_schema');
                }

                return $this->env['fresh'];
            }

            public function isWritable(string $path): bool
            {
                return $this->isReadableDirectory($path) && ($this->env['writable'] === true || ! str_contains($path, (string) $this->env['writable']));
            }

            public function isReadableDirectory(string $path): bool
            {
                return $this->env['absent'] === null || ! str_ends_with($path, (string) $this->env['absent']);
            }

            public function freeBytes(string $path): ?float
            {
                return $this->env['free'];
            }

            public function binaryAvailable(string $binary): bool
            {
                return $this->env['binaries'] === true || $binary !== $this->env['binaries'];
            }

            public function tesseractLanguages(string $binary): array
            {
                return $this->env['languages'];
            }

            public function configurationCached(): bool
            {
                return $this->env['cached'];
            }

            public function routesCached(): bool
            {
                return $this->env['cached'];
            }
        };
    }

    /**
     * @return array<string, string> key (+ parameter) => status
     */
    private function statuses(): array
    {
        $this->app->instance(SystemProbe::class, $this->probe());
        $result = [];
        foreach (app(Doctor::class)->run() as $check) {
            $result[$check['key'].($check['key'] === 'tool' ? ':'.$check['params']['tool'] : '')] = $check['status'];
        }

        return $result;
    }

    public function test_a_healthy_environment_has_only_ok_checks(): void
    {
        $statuses = $this->statuses();

        $this->assertSame(['ok'], array_values(array_unique($statuses)), (string) json_encode($statuses));
        $this->assertArrayHasKey('db_fulltext', $statuses);
        $this->assertArrayNotHasKey('https', $statuses, 'Security checks only in production.');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: list<string>, 2: string}>
     */
    public static function brokenEnvironments(): array
    {
        return [
            'old php' => [['php' => '8.2.20'], ['php_version'], 'error'],
            'missing extension' => [['missing' => ['pdo_mysql']], ['php_extensions'], 'error'],
            'missing zip for office text' => [['missing' => ['zip']], ['php_office'], 'warning'],
            'missing xmlreader for office text' => [['missing' => ['xmlreader']], ['php_office'], 'warning'],
            'small upload limit' => [['ini' => ['upload_max_filesize' => '2M', 'post_max_size' => '64M', 'memory_limit' => '256M']], ['php_limits'], 'warning'],
            'no database' => [['database' => ['ok' => false, 'version' => null, 'error' => 'QueryException']], ['db_connection'], 'error'],
            'mysql instead of mariadb' => [['database' => ['ok' => true, 'version' => '8.0.36', 'error' => null]], ['db_version'], 'warning'],
            'no fulltext' => [['fulltext' => ['documents']], ['db_fulltext'], 'error'],
            'large fulltext token' => [['token' => '4'], ['db_ft_min_token'], 'warning'],
            'stale fulltext index' => [['fresh' => ['sampled' => 12, 'missing' => 3, 'tables' => ['documents', 'counterparties']]], ['db_fulltext_fresh'], 'warning'],
            'wrong collation' => [['collation' => 'latin1_swedish_ci'], ['db_collation'], 'warning'],
            'pending migrations' => [['pending' => ['2026_10_16_000000_x']], ['db_migrations'], 'error'],
            'storage not writable' => [['writable' => 'logs'], ['storage_writable'], 'error'],
            'documents directory cannot be created' => [['absent' => 'documents', 'writable' => 'storage'], ['storage_writable'], 'error'],
            'disk almost full' => [['free' => 100.0 * 1024 ** 2], ['storage_space'], 'warning'],
            'missing pdftotext' => [['binaries' => 'pdftotext'], ['tool:pdftotext'], 'warning'],
            'missing czech ocr' => [['languages' => ['eng']], ['tool_languages'], 'warning'],
            'missing convert for image thumbnails' => [['binaries' => 'convert'], ['thumbnail_tool'], 'warning'],
            'missing prlimit for the office reader and the thumbnail memory cap' => [['binaries' => 'prlimit'], ['office_limit', 'thumbnail_limit'], 'warning'],
        ];
    }

    /**
     * @param  array<string, mixed>  $broken
     * @param  list<string>  $keys
     */
    #[DataProvider('brokenEnvironments')]
    public function test_each_problem_is_reported_with_its_status(array $broken, array $keys, string $status): void
    {
        $this->env = [...$this->env, ...$broken];

        $statuses = $this->statuses();

        foreach ($keys as $key) {
            $this->assertSame($status, $statuses[$key] ?? null, (string) json_encode($statuses));
        }
        $this->assertSame($keys, array_keys(array_filter($statuses, fn (string $s) => $s !== 'ok')), 'Only the broken checks fail.');
    }

    public function test_the_office_reader_checks_warn_with_their_package_and_the_memory_cap_shows_without_thumbnails(): void
    {
        $this->env['missing'] = ['zip', 'xmlreader'];
        $this->app->instance(SystemProbe::class, $this->probe());
        $office = collect(app(Doctor::class)->run())->firstWhere('key', 'php_office');

        $this->assertSame(['area' => 'php', 'key' => 'php_office', 'status' => 'warning', 'params' => ['php' => 'PHP příkazové řádky', 'missing' => 'zip, xmlreader', 'packages' => 'php8.3-zip, php8.3-xml']], $office);
        $this->assertSame('PHP webového serveru', collect(app(Doctor::class)->run(terminal: false))->firstWhere('key', 'php_office')['params']['php'] ?? null, 'The System status page checks the PHP of the web server.');
        $this->env['missing'] = ['xmlreader'];
        $this->assertSame(['xmlreader', 'php8.3-xml'], [$this->params('php_office')['missing'], $this->params('php_office')['packages']]);

        config(['contexico.thumbnails.enabled' => false]);
        $this->env['missing'] = [];
        $this->env['binaries'] = 'prlimit';
        $statuses = $this->statuses();
        $this->assertSame(['office_limit' => 'warning'], array_filter($statuses, fn (string $s) => $s !== 'ok'), 'The memory cap of the Office reader is checked also without thumbnails.');
        $this->assertSame(['tool' => 'prlimit', 'memory' => 512], $this->params('office_limit'));
    }

    public function test_the_command_explains_the_office_warnings_in_both_languages(): void
    {
        $this->env['missing'] = ['zip'];
        $this->env['binaries'] = 'prlimit';
        $this->app->instance(SystemProbe::class, $this->probe());

        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('PHP příkazové řádky nemá rozšíření pro text Office: zip.')->expectsOutputToContain('Nainstalujte php8.3-zip')
            ->expectsOutputToContain('Nástroj prlimit chybí; text Office se čte bez omezení paměti.')->expectsOutputToContain('Nástroj prlimit chybí; náhledy se tvoří bez omezení paměti')
            ->assertExitCode(0)->run();

        app()->setLocale('en');
        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('The command-line PHP lacks the extensions for Office text: zip.')->expectsOutputToContain('Install php8.3-zip')
            ->expectsOutputToContain('The prlimit tool is missing; Office text is read without a memory cap.')->assertExitCode(0)->run();
    }

    /**
     * @return array<string, string|int>
     */
    private function params(string $key): array
    {
        $this->app->instance(SystemProbe::class, $this->probe());

        return collect(app(Doctor::class)->run())->firstWhere('key', $key)['params'] ?? [];
    }

    public function test_thumbnail_checks_appear_only_while_thumbnails_are_on(): void
    {
        $this->assertSame(['ok', 'ok'], [$this->statuses()['thumbnail_tool'] ?? null, $this->statuses()['thumbnail_limit'] ?? null]);

        config(['contexico.thumbnails.memory_mb' => 0]);
        $this->assertArrayNotHasKey('thumbnail_limit', $this->statuses(), 'No cap configured, nothing to check.');

        config(['contexico.thumbnails.enabled' => false]);
        $this->assertArrayNotHasKey('thumbnail_tool', $this->statuses(), 'Switched off thumbnails need no tool.');
    }

    public function test_heartbeat_configuration_directories_and_production_security(): void
    {
        config(['app.key' => '', 'app.url' => 'http://localhost', 'contexico.inbox.enabled' => true, 'contexico.inbox.path' => '/nonexistent']);
        $this->env['writable'] = true;
        $this->travel(11)->minutes();

        $statuses = $this->statuses();
        $this->assertSame(['error', 'error', 'error', 'warning'], [$statuses['heartbeat_scheduler'], $statuses['heartbeat_queue'], $statuses['app_key'], $statuses['app_url']]);

        $this->app['env'] = 'production';
        config(['app.debug' => true, 'contexico.admin.password' => 'left-over', 'session.secure' => false]);
        $this->env['cached'] = false;
        $statuses = $this->statuses();
        $this->assertSame(['error', 'warning', 'warning', 'warning'], [$statuses['app_debug'], $statuses['caches'], $statuses['https'], $statuses['admin_password']]);
        $this->app['env'] = 'testing';
    }

    public function test_the_command_prints_advice_never_secrets_changes_nothing_and_sets_the_exit_code(): void
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32)), 'database.connections.mariadb.password' => 'db-secret-value', 'contexico.admin.password' => 'admin-secret-value']);
        $this->app->instance(SystemProbe::class, $this->probe());
        $before = [json_encode(config()->all()), DB::table('settings')->count()];

        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('Všechna povinná rozšíření PHP jsou načtená.')->doesntExpectOutputToContain('db-secret-value')
            ->doesntExpectOutputToContain('admin-secret-value')->doesntExpectOutputToContain(base64_encode(str_repeat('k', 32)))->assertExitCode(0)->run();
        $this->assertSame($before, [json_encode(config()->all()), DB::table('settings')->count()]);

        $this->env['missing'] = ['mbstring'];
        $this->app->instance(SystemProbe::class, $this->probe());
        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('Chybí rozšíření PHP: mbstring.')->expectsOutputToContain('Doinstalujte je')->assertExitCode(1)->run();
    }

    public function test_a_stale_fulltext_index_is_explained_with_its_tables_in_both_languages(): void
    {
        $this->env['fresh'] = ['sampled' => 12, 'missing' => 3, 'tables' => ['documents', 'counterparties']];
        $this->assertSame(['sampled' => 12, 'missing' => 3, 'tables' => 'documents, counterparties'], $this->params('db_fulltext_fresh'));

        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('Fulltextový index nenajde některé záznamy (nenalezeno 3, zkoušeno 12; tabulky: documents, counterparties). Hledání je vynechá.')
            ->expectsOutputToContain('spusťte OPTIMIZE TABLE documents, counterparties;')->assertExitCode(0)->run();

        app()->setLocale('en');
        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('The full-text index does not find some records (not found: 3, sampled: 12; tables: documents, counterparties).')
            ->expectsOutputToContain('run OPTIMIZE TABLE documents, counterparties; in the Contexico database')->assertExitCode(0)->run();
    }

    public function test_the_fulltext_index_is_sampled_only_once_it_exists_and_a_failed_sample_hides_only_its_row(): void
    {
        $this->assertSame('ok', $this->statuses()['db_fulltext_fresh'] ?? null);
        $this->assertSame(['sampled' => 12, 'missing' => 0, 'tables' => ''], $this->params('db_fulltext_fresh'));

        $this->env['fulltext'] = ['documents'];
        $this->assertArrayNotHasKey('db_fulltext_fresh', $this->statuses(), 'Without the indexes there is nothing to sample.');

        $this->env['fulltext'] = ['documents', 'document_file_texts'];
        $this->env['pending'] = ['2026_12_06_000000_x'];
        $this->assertArrayNotHasKey('db_fulltext_fresh', $this->statuses(), 'Before the migrations the tables may not be there yet.');

        $this->env['pending'] = [];
        $this->env['fresh'] = 'throw';
        $statuses = $this->statuses();
        $this->assertArrayNotHasKey('db_fulltext_fresh', $statuses);
        $this->assertSame('ok', $statuses['db_connection'] ?? null, 'A failed sample is not a failed connection.');
    }

    public function test_warnings_alone_do_not_fail_the_command(): void
    {
        $this->env['binaries'] = 'tesseract';
        $this->app->instance(SystemProbe::class, $this->probe());

        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('Nástroj tesseract chybí')->assertExitCode(0)->run();
    }

    public function test_the_real_probe_reads_the_test_environment(): void
    {
        $probe = new SystemProbe;

        $this->assertTrue($probe->database()['ok']);
        $this->assertStringContainsStringIgnoringCase('mariadb', (string) $probe->database()['version']);
        $this->assertSame('utf8mb4_unicode_ci', $probe->databaseCollation());
        $this->assertNotNull($probe->databaseVariable('innodb_ft_min_token_size'));
        $this->assertNull($probe->databaseVariable('x; drop table users'), 'Only plain variable names are queried.');
        $this->assertEqualsCanonicalizing(['documents', 'document_file_texts', 'counterparties'], $probe->fulltextTables());
        $this->assertSame(['sampled' => 0, 'missing' => 0, 'tables' => []], $probe->fulltextMisses(), 'An empty archive has nothing to sample.');
        $this->assertSame([], $probe->pendingMigrations());
        $this->assertTrue($probe->isWritable(storage_path()));
        $this->assertFalse($probe->isWritable('/nonexistent'));
        $this->assertTrue($probe->isReadableDirectory(base_path()));
        $this->assertNotNull($probe->freeBytes(storage_path()));
        $this->assertNull($probe->freeBytes('/nonexistent'));
        $this->assertTrue($probe->binaryAvailable(PHP_BINARY));
        $this->assertTrue($probe->binaryAvailable('php'));
        $this->assertFalse($probe->binaryAvailable('contexico-no-such-tool'));
        $this->assertSame([], $probe->tesseractLanguages('/nonexistent/tesseract'));
        $this->assertSame(PHP_VERSION, $probe->phpVersion());
        $this->assertTrue($probe->extensionLoaded('mbstring'));
        $this->assertSame((string) ini_get('memory_limit'), $probe->ini('memory_limit'));
        $this->assertFalse($probe->configurationCached());
        $this->assertFalse($probe->routesCached());
    }

    public function test_a_directory_that_does_not_exist_yet_is_fine_when_it_can_be_created(): void
    {
        config(['filesystems.disks.documents.root' => storage_path('app/documents')]);
        $this->env['absent'] = 'app/documents';

        $this->assertSame('ok', $this->statuses()['storage_writable']);
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function supervisorWrote(array $status): void
    {
        file_put_contents(StartupServices::statusFile(), (string) json_encode([...$status, 'services' => []]));
    }

    public function test_a_running_supervisor_older_than_the_code_only_warns(): void
    {
        $this->assertFileDoesNotExist(StartupServices::statusFile(), 'Tests never read the status file of the dev supervisor.');
        $this->assertSame('ok', $this->statuses()['supervisor_generation'], 'No supervisor at all: nothing to restart.');

        $this->supervisorWrote(['heartbeat' => time()]);
        $this->assertSame('warning', $this->statuses()['supervisor_generation'], 'A running supervisor of 0.27 writes no generation.');
        $this->assertSame(['generation' => 1, 'required' => ServiceSupervisor::GENERATION], $this->params('supervisor_generation'));
        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('Dohled služeb běží se starší verzí, která nezná nové volby fronty.')->expectsOutputToContain('Restartujte ho (příručka, Aktualizace na 0.28).')->assertExitCode(0)->run();

        $this->supervisorWrote(['heartbeat' => time() - 3600]);
        $this->assertSame('ok', $this->statuses()['supervisor_generation'], 'A supervisor that stopped long ago does not run.');
        $this->supervisorWrote(['heartbeat' => time(), 'generation' => ServiceSupervisor::GENERATION]);
        $this->assertSame('ok', $this->statuses()['supervisor_generation']);
        $this->supervisorWrote(['heartbeat' => time(), 'generation' => ServiceSupervisor::GENERATION + 1]);
        $this->assertSame('ok', $this->statuses()['supervisor_generation'], 'Newer than the code (a rollback) needs no restart warning.');
    }

    private function attachmentJobWaited(int $seconds): void
    {
        DB::table('jobs')->insert(['queue' => Queues::EXTRACTION, 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => time() - $seconds, 'created_at' => time() - $seconds]);
    }

    public function test_a_stuck_attachment_queue_only_warns_and_tells_how_to_start_its_workers(): void
    {
        $this->assertSame('ok', $this->statuses()['queue_extraction'], 'An empty attachment queue.');

        $this->attachmentJobWaited(11 * 60);
        $this->attachmentJobWaited(3 * 3600);
        $this->assertSame('warning', $this->statuses()['queue_extraction'], 'No attachment job ever started.');
        $this->assertSame(['count' => 2, 'minutes' => QueueHealth::STUCK_MINUTES, 'jobs' => '2 úlohy čekají'], $this->params('queue_extraction'));
        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('Fronta příloh stojí: 2 úlohy čekají déle než 10 minut a žádná nezačala.')
            ->expectsOutputToContain('Běží worker pro přílohy? Vestavěné služby: po aktualizaci na 0.28 restartujte dohled (contexico:services).')->assertExitCode(0)->run();

        app()->setLocale('en');
        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('The attachment queue is stuck: 2 jobs have been waiting for more than 10 minutes and none has started.')
            ->expectsOutputToContain('Is a worker for attachments running?')->assertExitCode(0)->run();
        app()->setLocale('cs');

        app(QueueHealth::class)->recordStart();
        $this->assertSame('ok', $this->statuses()['queue_extraction'], 'A worker took an attachment job just now: a large batch, not a stuck queue.');
        $this->travel(3)->days();
        $this->assertSame('warning', $this->statuses()['queue_extraction'], 'Never an error, however long (Install::BLOCKING, smoke of install-check).');
    }

    public function test_the_stuck_queue_message_agrees_with_the_number_of_waiting_jobs_in_both_languages(): void
    {
        $messages = ['cs' => [], 'en' => []];
        foreach ([1, 2, 4, 5, 12] as $count) {
            DB::table('jobs')->delete();
            for ($job = 0; $job < $count; $job++) {
                $this->attachmentJobWaited(11 * 60);
            }
            foreach (['cs', 'en'] as $locale) {
                app()->setLocale($locale);
                $messages[$locale][$count] = __('dms.system.checks.queue_extraction.problem', $this->params('queue_extraction'));
            }
        }
        app()->setLocale('cs');

        $this->assertSame([
            1 => 'Fronta příloh stojí: 1 úloha čeká déle než 10 minut a žádná nezačala.',
            2 => 'Fronta příloh stojí: 2 úlohy čekají déle než 10 minut a žádná nezačala.',
            4 => 'Fronta příloh stojí: 4 úlohy čekají déle než 10 minut a žádná nezačala.',
            5 => 'Fronta příloh stojí: 5 úloh čeká déle než 10 minut a žádná nezačala.',
            12 => 'Fronta příloh stojí: 12 úloh čeká déle než 10 minut a žádná nezačala.',
        ], $messages['cs']);
        $this->assertSame([
            1 => 'The attachment queue is stuck: 1 job has been waiting for more than 10 minutes and none has started.',
            2 => 'The attachment queue is stuck: 2 jobs have been waiting for more than 10 minutes and none has started.',
            4 => 'The attachment queue is stuck: 4 jobs have been waiting for more than 10 minutes and none has started.',
            5 => 'The attachment queue is stuck: 5 jobs have been waiting for more than 10 minutes and none has started.',
            12 => 'The attachment queue is stuck: 12 jobs have been waiting for more than 10 minutes and none has started.',
        ], $messages['en']);
    }

    public function test_before_the_first_migration_the_stuck_queue_check_reads_no_table_and_is_ok(): void
    {
        $this->attachmentJobWaited(3600);
        Schema::shouldReceive('hasTable')->andReturn(false);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $statuses = $this->statuses();

        $this->assertSame([], $queries);
        $this->assertSame(['ok', 'ok'], [$statuses['queue_extraction'], $statuses['supervisor_generation']], 'contexico:install runs Doctor on an empty database.');
    }

    public function test_before_the_first_migration_the_runtime_checks_read_no_table(): void
    {
        Schema::shouldReceive('hasTable')->andReturn(false);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $statuses = $this->statuses();
        $this->supervisorWrote(['heartbeat' => time()]);
        $outdated = $this->statuses();

        $this->assertSame([], $queries, 'contexico:install runs Doctor on an empty database.');
        $this->assertSame(['error', 'error', 'ok'], [$statuses['heartbeat_scheduler'], $statuses['heartbeat_queue'], $statuses['supervisor_generation']]);
        $this->assertSame('warning', $outdated['supervisor_generation'], 'The status file alone tells an old supervisor.');
    }

    /**
     * A run of the archive check that ended 3 hours ago with these counts.
     *
     * @param  array<string, array<string, int>>  $kinds
     */
    private function archiveRun(string $status, array $kinds = []): void
    {
        $run = new ArchiveCheckRun;
        $run->forceFill([
            'kind' => 'light', 'source' => 'terminal', 'status' => $status, 'phase' => $status === ArchiveCheckRun::DONE ? 'done' : 'light', 'counts' => ['kinds' => $kinds, 'orphan_bytes' => 0, 'skipped' => []],
            'started_at' => Carbon::now()->subHours(3), 'finished_at' => in_array($status, [ArchiveCheckRun::DONE, ArchiveCheckRun::FAILED], true) ? Carbon::now()->subHours(3) : null,
        ])->save();
    }

    /**
     * @return array{area: string, key: string, status: string, params: array<string, string|int>, message: string}
     */
    private function archiveRow(string $locale = 'cs'): array
    {
        app()->setLocale($locale);
        $this->app->instance(SystemProbe::class, $this->probe());
        $row = collect(app(Doctor::class)->run())->last();
        $this->assertIsArray($row);
        $message = __('dms.system.checks.archive_check.'.($row['status'] === 'ok' ? 'ok' : 'problem'), $row['params']);
        app()->setLocale('cs');

        return [...$row, 'message' => $message];
    }

    public function test_the_archive_row_comes_last_and_is_ok_before_the_first_check_in_both_languages(): void
    {
        $row = $this->archiveRow();

        $this->assertSame(['archive', 'archive_check', 'ok', 'Kontrola archivu ještě neběžela.'], [$row['area'], $row['key'], $row['status'], $row['message']], 'Appended last: the order of the other rows stays.');
        $this->assertSame('The archive check has not run yet.', $this->archiveRow('en')['message']);
        $this->assertSame('Archiv', __('dms.system.areas.archive'));
    }

    public function test_before_the_first_migration_the_archive_row_reads_no_table_and_is_ok(): void
    {
        $this->archiveRun(ArchiveCheckRun::DONE, ['file_missing' => ['error' => 1]]);
        Schema::shouldReceive('hasTable')->andReturn(false);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $statuses = $this->statuses();

        $this->assertSame([], $queries, 'contexico:install runs Doctor on an empty database.');
        $this->assertSame('ok', $statuses['archive_check']);
    }

    public function test_the_archive_row_follows_the_last_finished_check(): void
    {
        $this->archiveRun(ArchiveCheckRun::DONE, ['thumbnail_none' => ['info' => 4]]);
        $this->assertSame(['ok', 'Poslední kontrola před 3 hodinami bez chyb a varování.'], [$this->archiveRow()['status'], $this->archiveRow()['message']], 'Information alone is ok.');
        $this->assertSame('The last check 3 hours ago found no errors or warnings.', $this->archiveRow('en')['message']);

        $this->archiveRun(ArchiveCheckRun::DONE, ['orphan_files' => ['warning' => 5], 'inbox_original' => ['warning' => 1, 'info' => 2]]);
        $this->assertSame(['warning', 'Poslední kontrola před 3 hodinami: chyby 0, varování 6.'], [$this->archiveRow()['status'], $this->archiveRow()['message']]);
        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('Poslední kontrola před 3 hodinami: chyby 0, varování 6.')->expectsOutputToContain('Podrobnosti vypíše php artisan contexico:archive-check')->assertExitCode(0)->run();

        $this->archiveRun(ArchiveCheckRun::DONE, ['file_missing' => ['error' => 2], 'orphan_files' => ['warning' => 5]]);
        $this->assertSame(['error', 'The last check 3 hours ago: errors 2, warnings 5.'], [$this->archiveRow('en')['status'], $this->archiveRow('en')['message']]);
        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('Poslední kontrola před 3 hodinami: chyby 2, varování 5.')->assertExitCode(1)->run();

        $this->archiveRun(ArchiveCheckRun::RUNNING);
        $this->assertSame('error', $this->archiveRow()['status'], 'A running check changes nothing: the last finished one decides.');

        $this->archiveRun(ArchiveCheckRun::FAILED);
        $this->assertSame(['error', 'Poslední kontrola před 3 hodinami: chyby 2, varování 5. Poslední kontrola archivu nedoběhla.'], [$this->archiveRow()['status'], $this->archiveRow()['message']]);

        DB::table('archive_check_runs')->delete();
        $this->archiveRun(ArchiveCheckRun::DONE);
        $this->archiveRun(ArchiveCheckRun::FAILED);
        $this->assertSame(['warning', 'Poslední kontrola archivu nedoběhla.'], [$this->archiveRow()['status'], $this->archiveRow()['message']], 'A check that did not finish after a clean one only warns.');
        $this->assertSame('The last archive check did not finish.', $this->archiveRow('en')['message']);
    }

    /**
     * A row of the doctor with its texts in both languages.
     *
     * @return array{area: string, status: string, params: array<string, string|int>, cs: string, en: string, advice: string, advice_en: string}|null
     */
    private function row(string $key): ?array
    {
        $this->app->instance(SystemProbe::class, $this->probe());
        $row = collect(app(Doctor::class)->run())->firstWhere('key', $key);
        if (! is_array($row)) {
            return null;
        }
        $text = 'dms.system.checks.'.$key.'.'.($row['status'] === 'ok' ? 'ok' : 'problem');

        return ['area' => $row['area'], 'status' => $row['status'], 'params' => $row['params'], 'cs' => __($text, $row['params'], 'cs'), 'en' => __($text, $row['params'], 'en'),
            'advice' => __('dms.system.checks.'.$key.'.advice', $row['params'], 'cs'), 'advice_en' => __('dms.system.checks.'.$key.'.advice', $row['params'], 'en')];
    }

    public function test_a_mailbox_of_microsoft_365_needs_a_redirect_uri_with_https_and_only_warns_also_outside_production(): void
    {
        config(['app.url' => 'http://dms.firma.test']);
        MailAccount::factory()->create();
        MailAccount::factory()->microsoft()->create()->delete();
        $this->assertArrayNotHasKey('ms_redirect', $this->statuses(), 'Without a mailbox of Microsoft 365 the doctor says nothing about the redirect URI; a deleted one does not count.');

        MailAccount::factory()->microsoft()->withoutSecret()->create(['ms_account' => null, 'ms_connected_at' => null]);
        $statuses = $this->statuses();
        $this->assertSame(['ms_redirect'], array_keys(array_filter($statuses, fn (string $status) => $status !== 'ok')), 'A switched-off mailbox that is not connected yet is enough (U7).');
        $this->assertSame(['ms_redirect', 'mailboxes', 'archive_check'], array_slice(array_keys($statuses), -3), 'In the area of mailboxes, before the row of mailboxes; Archiv stays last.');
        $this->assertSame([
            'area' => 'mail', 'status' => 'warning', 'params' => ['url' => 'http://dms.firma.test/inbox/import/microsoft'],
            'cs' => 'Schránky Microsoft 365 nepůjde připojit: adresa přesměrování http://dms.firma.test/inbox/import/microsoft nezačíná https (http jen na tomto počítači: localhost, 127.0.0.1, [::1]).',
            'en' => 'Microsoft 365 mailboxes cannot be connected: the redirect URI http://dms.firma.test/inbox/import/microsoft does not start with https (http is allowed only on this computer: localhost, 127.0.0.1, [::1]).',
            'advice' => 'Nastavte APP_URL na adresu https, na které uživatelé Contexico otevírají, a stejnou adresu přesměrování zapište do registrace aplikace v Microsoft Entra; postup popisuje příručka správce v kapitole Microsoft 365 a Exchange Online.',
            'advice_en' => 'Set APP_URL to the https address users open Contexico at, and add the same redirect URI to the app registration in the Microsoft Entra admin center; the administrator manual (docs/administration.md, chapter Microsoft 365 and Exchange Online) tells how.',
        ], $this->row('ms_redirect'));

        $this->app->instance(SystemProbe::class, $this->probe());
        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('nezačíná https')->expectsOutputToContain('registrace aplikace v Microsoft Entra')->assertExitCode(0)->run();

        $this->app['env'] = 'production';
        $this->assertSame('warning', $this->statuses()['ms_redirect'], 'The same in production: never an error, install-check never fails.');
        $this->app['env'] = 'testing';

        foreach (['' => ['warning', 'warning'], 'http://localhost' => ['ok', 'warning']] as $url => $expected) {
            config(['app.url' => $url]);
            $this->assertSame($expected, [$this->statuses()['ms_redirect'], $this->statuses()['app_url']], "The old check of APP_URL stays beside it: $url");
        }
        foreach (['https://dms.firma.test', 'https://dms.firma.test:8443/', 'http://localhost:8000', 'http://127.0.0.1:8765', 'http://[::1]:8000'] as $url) {
            config(['app.url' => $url]);
            $this->assertSame('ok', $this->statuses()['ms_redirect'], $url);
        }
        $this->assertSame(['ok', 'Adresa přesměrování pro Microsoft 365: http://[::1]:8000/inbox/import/microsoft', 'Redirect URI for Microsoft 365: http://[::1]:8000/inbox/import/microsoft'], [$this->row('ms_redirect')['status'] ?? null, $this->row('ms_redirect')['cs'] ?? null, $this->row('ms_redirect')['en'] ?? null]);
    }

    public function test_the_test_addresses_of_microsoft_365_only_warn_and_name_only_their_variables(): void
    {
        $this->assertArrayNotHasKey('ms_test_addresses', $this->statuses(), 'Not set: no row.');
        config(['contexico.mail.ms_test.authorize_url' => '  ']);
        $this->assertArrayNotHasKey('ms_test_addresses', $this->statuses(), 'Spaces are no address.');

        config(['contexico.mail.ms_test.imap' => '127.0.0.1:1993']);
        $statuses = $this->statuses();
        $this->assertSame(['ms_test_addresses'], array_keys(array_filter($statuses, fn (string $status) => $status !== 'ok')), 'One of the three is enough.');
        $this->assertSame(['ms_test_addresses', 'mailboxes', 'archive_check'], array_slice(array_keys($statuses), -3));
        $this->assertSame(['settings' => 'MAIL_MS_TEST_IMAP'], $this->row('ms_test_addresses')['params'] ?? null);

        config(['contexico.mail.ms_test.authorize_url' => 'http://127.0.0.1:1980/authorize', 'contexico.mail.ms_test.token_url' => 'https://login.example.test/token']);
        $this->assertSame([
            'area' => 'mail', 'status' => 'warning', 'params' => ['settings' => 'MAIL_MS_TEST_AUTHORIZE_URL, MAIL_MS_TEST_TOKEN_URL, MAIL_MS_TEST_IMAP'],
            'cs' => 'Jsou nastavené zkušební adresy přihlášení Microsoft 365 (MAIL_MS_TEST_AUTHORIZE_URL, MAIL_MS_TEST_TOKEN_URL, MAIL_MS_TEST_IMAP). Contexico je použije jen mimo produkční režim, jen na tomto počítači a jen u schránek, jejichž ID adresáře končí na .test.',
            'en' => 'Microsoft 365 test sign-in addresses are set (MAIL_MS_TEST_AUTHORIZE_URL, MAIL_MS_TEST_TOKEN_URL, MAIL_MS_TEST_IMAP). Contexico uses them only outside production, only on this computer and only for mailboxes whose Directory (tenant) ID ends in .test.',
            'advice' => 'Patří jen na vývojovou instanci pro scénáře; na produkční instanci je odstraňte z .env.',
            'advice_en' => 'They belong only on a development instance for the scenarios; remove them from .env on a production instance.',
        ], $this->row('ms_test_addresses'), 'Set but not on loopback warns all the same.');

        $this->app->instance(SystemProbe::class, $this->probe());
        $command = $this->artisan('contexico:doctor');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('Jsou nastavené zkušební adresy přihlášení Microsoft 365')->doesntExpectOutputToContain('127.0.0.1:1993')->assertExitCode(0)->run();

        $this->app['env'] = 'production';
        $this->assertSame('warning', $this->statuses()['ms_test_addresses'], 'In production the addresses do nothing, the warning stays.');
        $this->app['env'] = 'testing';
    }
}
