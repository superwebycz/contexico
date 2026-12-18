<?php

namespace Tests\Feature;

use App\Documents\DocumentBatchSettings;
use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\User;
use App\Settings\AppSettings;
use App\System\ArchiveCheckSettings;
use App\System\StartupServices;
use App\Users\UserAccounts;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 21, part D1: scripts/scenario-locale.php saves the language of the SCENARIO_EMAIL account and the state of
 * the default_locale row before the visible scenarios, forces only an own choice other than cs, and puts both back
 * after the run through the services of the screen. The script runs as it does in the global setup of the scenarios
 * and in the trap of scripts/user-tests.sh, here only on the test database (committed data) with a temporary state
 * file (SCENARIO_LOCALE_STATE), never the one of the dev instance.
 */
class ScenarioLocaleScriptTest extends TestCase
{
    use CommitsFulltextData;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/contexico-scenario-locale-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function state(): string
    {
        return "{$this->directory}/scenario-locale.json";
    }

    /**
     * @return array<string, mixed>
     */
    private function savedState(): array
    {
        $state = json_decode((string) file_get_contents($this->state()), true);
        $this->assertIsArray($state);

        return $state;
    }

    /**
     * Runs the script like the scenarios do; without an e-mail SCENARIO_EMAIL is not set at all (the trap of
     * scripts/user-tests.sh does not load .env.scenarios).
     */
    private function script(string $command, ?string $email = null): Process
    {
        $process = new Process(['php', base_path('scripts/scenario-locale.php'), $command], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mariadb', 'DB_DATABASE' => 'contexico_test', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'array',
            'INBOX_PATH' => '', 'MODULES_PATH' => '', 'DOCUMENTS_STORAGE_ROOT' => "{$this->directory}/documents", 'THUMBNAILS_STORAGE_ROOT' => "{$this->directory}/thumbnails",
            'SCENARIO_LOCALE_STATE' => $this->state(), 'SCENARIO_EMAIL' => $email ?? false,
        ]);
        $process->run();

        return $process;
    }

    private function account(?string $locale): User
    {
        $user = User::factory()->admin()->create();
        $user->forceFill(['locale' => $locale])->save();

        return $user;
    }

    private function localeOf(User $user): mixed
    {
        return DB::table('users')->where('id', $user->id)->value('locale');
    }

    /**
     * @return array{exists: bool, value: mixed}
     */
    private function defaultLocaleRow(): array
    {
        $row = DB::table('settings')->where('key', AppSettings::DEFAULT_LOCALE)->first(['value']);

        return ['exists' => $row !== null, 'value' => $row === null ? null : json_decode((string) $row->value, true)];
    }

    /**
     * The default language changed on the screen by another administrator, as SC-140 does during a run.
     */
    private function setDefaultLocale(?string $locale): void
    {
        $admin = User::factory()->admin()->create();
        $request = Request::create('/api/admin/settings', 'PUT');
        $request->setUserResolver(fn () => $admin);
        app(AppSettings::class)->set($request, $admin, AppSettings::DEFAULT_LOCALE, $locale);
    }

    private function defaultLocaleAudits(): int
    {
        return AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->where('context->key', AppSettings::DEFAULT_LOCALE)->count();
    }

    /**
     * The number of attachment workers chosen on the screen by another administrator, as SC-182 does during a run
     * (milestone 28).
     *
     * @param  'auto'|int  $workers
     */
    private function setWorkers(string|int $workers): void
    {
        $admin = User::factory()->admin()->create();
        $request = Request::create('/api/admin/services/queue', 'PUT');
        $request->setUserResolver(fn () => $admin);
        app(StartupServices::class)->setExtractionWorkers($request, $admin, $workers);
    }

    private function workers(): string|int
    {
        return app(StartupServices::class)->extractionWorkers();
    }

    private function workerAudits(): int
    {
        return AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->where('context->key', StartupServices::EXTRACTION_WORKERS)->count();
    }

    /**
     * The nightly archive check changed on the screen by another administrator, as SC-191 does during a run
     * (milestone 29): only the given values, through the setters of ArchiveCheckSettings.
     *
     * @param  array{enabled?: bool, time?: string, limit?: 'auto'|int}  $values
     */
    private function setArchiveCheck(array $values): void
    {
        $admin = User::factory()->admin()->create();
        $request = Request::create('/api/admin/archive-check/settings', 'PUT');
        $request->setUserResolver(fn () => $admin);
        $settings = app(ArchiveCheckSettings::class);
        if (array_key_exists('enabled', $values)) {
            $settings->setEnabled($request, $admin, $values['enabled']);
        }
        if (array_key_exists('time', $values)) {
            $settings->setTime($request, $admin, $values['time']);
        }
        if (array_key_exists('limit', $values)) {
            $settings->setLimit($request, $admin, $values['limit']);
        }
    }

    /**
     * The stored rows of the nightly archive check by key: their decoded value, a missing row as null.
     *
     * @return array<string, mixed>
     */
    private function archiveCheckRows(): array
    {
        $rows = [];
        foreach ([ArchiveCheckSettings::ENABLED, ArchiveCheckSettings::TIME, ArchiveCheckSettings::LIMIT_GB] as $key) {
            $value = DB::table('settings')->where('key', $key)->value('value');
            $rows[$key] = is_string($value) ? json_decode($value, true) : null;
        }

        return $rows;
    }

    private function archiveCheckAudits(): int
    {
        return AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->whereIn('context->key', [ArchiveCheckSettings::ENABLED, ArchiveCheckSettings::TIME, ArchiveCheckSettings::LIMIT_GB])->count();
    }

    /**
     * The limit of the bulk changes changed on the screen by another administrator, as SC-205 does during a run
     * (milestone 31), through DocumentBatchSettings.
     */
    private function setBatchLimit(int $limit): void
    {
        $admin = User::factory()->admin()->create();
        $request = Request::create('/api/admin/document-batches/settings', 'PUT');
        $request->setUserResolver(fn () => $admin);
        app(DocumentBatchSettings::class)->setLimit($request, $admin, $limit);
    }

    /**
     * The stored row of the limit of the bulk changes: its decoded value, a missing row as null.
     */
    private function batchLimitRow(): mixed
    {
        $value = DB::table('settings')->where('key', DocumentBatchSettings::LIMIT)->value('value');

        return is_string($value) ? json_decode($value, true) : null;
    }

    private function batchLimitAudits(): int
    {
        return AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->where('context->key', DocumentBatchSettings::LIMIT)->count();
    }

    public function test_save_force_and_restore_bring_back_an_own_language_of_the_account_and_leave_the_default_language_alone(): void
    {
        $account = $this->account('en');
        $other = $this->account('en');

        $save = $this->script('save', $account->email);
        $this->assertSame(0, $save->getExitCode(), $save->getOutput().$save->getErrorOutput());
        $this->assertStringContainsString('Scenario locale state saved at ', $save->getOutput());
        $this->assertStringContainsString("account #{$account->id} {$account->email} (users.locale \"en\"), default_locale no row, attachment workers \"auto\", nightly archive check (enabled no row, time no row, limit_gb no row), bulk change limit no row.", $save->getOutput());
        $saved = $this->savedState();
        $this->assertSame(['user_id', 'email', 'locale', 'default_locale', 'extraction_workers', 'archive_check', 'document_batches_limit', 'saved_at'], array_keys($saved));
        $this->assertSame(['exists' => false, 'value' => null], $saved['document_batches_limit']);
        $this->assertSame(array_fill_keys([ArchiveCheckSettings::ENABLED, ArchiveCheckSettings::TIME, ArchiveCheckSettings::LIMIT_GB], ['exists' => false, 'value' => null]), $saved['archive_check']);
        $this->assertSame([$account->id, $account->email, 'en', ['exists' => false, 'value' => null], 'auto'], [$saved['user_id'], $saved['email'], $saved['locale'], $saved['default_locale'], $saved['extraction_workers']]);
        $this->assertLessThan(60, Carbon::parse((string) $saved['saved_at'])->diffInSeconds(Carbon::now(), true), 'The time of saving is written.');
        $this->assertStringContainsString((string) $saved['saved_at'], $save->getOutput());

        $force = $this->script('force', $account->email);
        $this->assertSame(0, $force->getExitCode(), $force->getOutput());
        $this->assertSame("Account #{$account->id} {$account->email}: own language \"en\" set to \"cs\" for the run; the default language is not forced (no row).\n", $force->getOutput());
        $this->assertSame('cs', $this->localeOf($account));
        $this->assertSame('en', $this->localeOf($other), 'Only the scenario account is forced.');
        $this->assertSame(['exists' => false, 'value' => null], $this->defaultLocaleRow(), 'The default language is never forced.');
        $again = $this->script('force', $account->email);
        $this->assertStringContainsString('own language "cs" kept', $again->getOutput());

        $restore = $this->script('restore');
        $this->assertSame(0, $restore->getExitCode(), $restore->getOutput().$restore->getErrorOutput());
        $this->assertStringContainsString("Account #{$account->id} {$account->email}: users.locale \"cs\" restored to \"en\".", $restore->getOutput());
        $this->assertStringContainsString('default_locale: no row unchanged.', $restore->getOutput());
        $this->assertStringContainsString('Attachment workers: "auto" unchanged.', $restore->getOutput());
        $this->assertStringContainsString("archive_check.enabled: no row unchanged.\narchive_check.time: no row unchanged.\narchive_check.limit_gb: no row unchanged.\n", $restore->getOutput());
        $this->assertSame('en', $this->localeOf($account), 'The account is found by the saved id, SCENARIO_EMAIL is not needed.');
        $this->assertFileDoesNotExist($this->state());
        $this->assertSame(0, AuditEvent::query()->count(), 'Neither the own language nor an unchanged default language is audited.');

        $twice = $this->script('restore');
        $this->assertSame(0, $twice->getExitCode());
        $this->assertSame("No saved scenario locale state; nothing to restore.\n", $twice->getOutput());
        $this->assertSame('en', $this->localeOf($account));
    }

    public function test_an_account_without_an_own_choice_is_not_forced_and_gets_null_back(): void
    {
        $account = $this->account(null);

        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $this->assertNull($this->savedState()['locale']);
        $force = $this->script('force', $account->email);
        $this->assertSame(0, $force->getExitCode());
        $this->assertStringContainsString('own language null kept (the cookie cs keeps it Czech)', $force->getOutput());
        $this->assertNull($this->localeOf($account));

        app(UserAccounts::class)->setLocale($account, 'en');
        $restore = $this->script('restore');
        $this->assertSame(0, $restore->getExitCode(), $restore->getOutput());
        $this->assertStringContainsString('users.locale "en" restored to null.', $restore->getOutput());
        $this->assertNull($this->localeOf($account));
    }

    public function test_restore_removes_a_default_language_row_created_during_the_run_with_the_scenario_account_as_the_actor(): void
    {
        $account = $this->account(null);
        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $this->setDefaultLocale('en');
        $this->assertSame(['exists' => true, 'value' => 'en'], $this->defaultLocaleRow());

        $restore = $this->script('restore');
        $this->assertSame(0, $restore->getExitCode(), $restore->getOutput().$restore->getErrorOutput());
        $this->assertStringContainsString("default_locale: row \"en\" restored to no row (audited as settings.updated by account #{$account->id} {$account->email}).", $restore->getOutput());
        $this->assertSame(['exists' => false, 'value' => null], $this->defaultLocaleRow(), 'No row again, not a row with the language of the installation.');
        $event = AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->latest('id')->firstOrFail();
        $this->assertSame(['key' => AppSettings::DEFAULT_LOCALE, 'previous' => 'en', 'value' => null], $event->context);
        $this->assertSame($account->id, $event->actor_id, 'The script makes the request, the actor is the SCENARIO_EMAIL account.');
        $this->assertSame('127.0.0.1', $event->ip_address);
    }

    public function test_restore_puts_back_a_stored_default_language_and_leaves_an_unchanged_one_alone(): void
    {
        $account = $this->account('cs');
        $this->setDefaultLocale('en');
        $this->assertSame(1, $this->defaultLocaleAudits());

        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $this->assertSame(['exists' => true, 'value' => 'en'], $this->savedState()['default_locale']);
        $force = $this->script('force', $account->email);
        $this->assertStringContainsString('own language "cs" kept; the default language is not forced (row "en")', $force->getOutput());
        $unchanged = $this->script('restore');
        $this->assertSame(0, $unchanged->getExitCode());
        $this->assertStringContainsString('users.locale "cs" unchanged.', $unchanged->getOutput());
        $this->assertStringContainsString('default_locale: row "en" unchanged.', $unchanged->getOutput());
        $this->assertSame(1, $this->defaultLocaleAudits(), 'Nothing is stored or audited when nothing changed.');

        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $this->setDefaultLocale(null);
        $restore = $this->script('restore');
        $this->assertSame(0, $restore->getExitCode(), $restore->getOutput());
        $this->assertStringContainsString('default_locale: no row restored to row "en"', $restore->getOutput());
        $this->assertSame(['exists' => true, 'value' => 'en'], $this->defaultLocaleRow());
        $event = AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->latest('id')->firstOrFail();
        $this->assertSame(['key' => AppSettings::DEFAULT_LOCALE, 'previous' => null, 'value' => 'en'], $event->context);
        $this->assertSame($account->id, $event->actor_id);
    }

    public function test_save_keeps_an_older_state_after_an_interrupted_run_and_reports_its_age(): void
    {
        $account = $this->account('en');
        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $this->assertSame(0, $this->script('force', $account->email)->getExitCode());
        $state = $this->savedState();
        $state['saved_at'] = Carbon::now()->subMinutes(125)->toIso8601String();
        file_put_contents($this->state(), (string) json_encode($state));

        $save = $this->script('save', $account->email);
        $this->assertSame(0, $save->getExitCode(), $save->getOutput());
        $this->assertStringStartsWith("WARNING: an older scenario locale state from {$state['saved_at']} (2 h 5 min old) was found and kept, not overwritten: account #{$account->id} {$account->email} (users.locale \"en\")", $save->getOutput());
        $this->assertSame('en', $this->savedState()['locale'], 'The forced cs never replaces the original language.');

        $this->script('force', $account->email);
        $this->assertSame(0, $this->script('restore')->getExitCode());
        $this->assertSame('en', $this->localeOf($account));
    }

    public function test_restore_reports_saved_values_it_cannot_store_again_and_a_missing_account(): void
    {
        $account = $this->account('de');
        DB::table('settings')->insert(['key' => AppSettings::DEFAULT_LOCALE, 'value' => json_encode('xx'), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $this->assertSame(['de', ['exists' => true, 'value' => 'xx']], [$this->savedState()['locale'], $this->savedState()['default_locale']]);
        $this->assertStringContainsString('own language "de" set to "cs"', $this->script('force', $account->email)->getOutput());
        $this->setDefaultLocale('en');

        $restore = $this->script('restore');
        $this->assertSame(0, $restore->getExitCode(), $restore->getOutput());
        $this->assertStringContainsString('WARNING: the saved users.locale "de" is not a supported language; the account gets null, which is read the same way.', $restore->getOutput());
        $this->assertStringContainsString('WARNING: the saved default_locale row "xx" is not a supported language and cannot be stored again; the row is removed, which is read the same way.', $restore->getOutput());
        $this->assertNull($this->localeOf($account));
        $this->assertSame(['exists' => false, 'value' => null], $this->defaultLocaleRow());

        $gone = $this->account(null);
        $this->assertSame(0, $this->script('save', $gone->email)->getExitCode());
        DB::table('users')->where('id', $gone->id)->delete();
        $missing = $this->script('restore');
        $this->assertSame(1, $missing->getExitCode());
        $this->assertStringContainsString("The saved account #{$gone->id} {$gone->email} does not exist; its language cannot be restored.", $missing->getOutput());
        $this->assertStringContainsString('default_locale: no row unchanged.', $missing->getOutput());
        $this->assertFileDoesNotExist($this->state());
    }

    public function test_restore_puts_back_the_number_of_attachment_workers_through_the_service_of_the_screen_only_when_it_differs(): void
    {
        $account = $this->account(null);
        $this->setWorkers(1);

        $save = $this->script('save', $account->email);
        $this->assertSame(0, $save->getExitCode(), $save->getOutput().$save->getErrorOutput());
        $this->assertStringContainsString('default_locale no row, attachment workers 1, nightly archive check (', $save->getOutput());
        $this->assertSame(1, $this->savedState()['extraction_workers']);
        $force = $this->script('force', $account->email);
        $this->assertSame(0, $force->getExitCode());
        $this->assertSame(1, $this->workers(), 'The number of attachment workers is never forced.');
        $this->setWorkers(2);
        $audits = $this->workerAudits();

        $restore = $this->script('restore');
        $this->assertSame(0, $restore->getExitCode(), $restore->getOutput().$restore->getErrorOutput());
        $this->assertStringContainsString("Attachment workers: 2 restored to 1 (audited as settings.updated by account #{$account->id} {$account->email}).", $restore->getOutput());
        $this->assertSame(1, $this->workers());
        $this->assertSame('1', DB::table('settings')->where('key', StartupServices::EXTRACTION_WORKERS)->value('value'));
        $this->assertSame($audits + 1, $this->workerAudits());
        $event = AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->latest('id')->firstOrFail();
        $this->assertSame(['key' => StartupServices::EXTRACTION_WORKERS, 'previous' => 2, 'value' => 1], $event->context);
        $this->assertSame($account->id, $event->actor_id, 'The script makes the request, the actor is the SCENARIO_EMAIL account.');
        $this->assertSame('127.0.0.1', $event->ip_address);
        $this->assertFileDoesNotExist($this->state());

        $this->setWorkers(StartupServices::AUTOMATIC);
        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $this->assertSame('auto', $this->savedState()['extraction_workers']);
        $this->setWorkers(3);
        $automatic = $this->script('restore');
        $this->assertSame(0, $automatic->getExitCode(), $automatic->getOutput());
        $this->assertStringContainsString('Attachment workers: 3 restored to "auto"', $automatic->getOutput());
        $this->assertSame(StartupServices::AUTOMATIC, $this->workers());
        $this->assertFalse(DB::table('settings')->where('key', StartupServices::EXTRACTION_WORKERS)->exists(), 'Automatic again, no row, not the computed number.');

        $this->setWorkers(4);
        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $audits = $this->workerAudits();
        $unchanged = $this->script('restore');
        $this->assertSame(0, $unchanged->getExitCode());
        $this->assertStringContainsString('Attachment workers: 4 unchanged.', $unchanged->getOutput());
        $this->assertSame($audits, $this->workerAudits(), 'Nothing is stored or audited when nothing changed.');
    }

    public function test_an_old_state_file_without_the_number_of_attachment_workers_is_read_and_leaves_that_setting_alone(): void
    {
        $account = $this->account('en');
        $this->setWorkers(2);
        $savedAt = Carbon::now()->subMinutes(30)->toIso8601String();
        file_put_contents($this->state(), (string) json_encode(['user_id' => $account->id, 'email' => $account->email, 'locale' => 'en', 'default_locale' => ['exists' => false, 'value' => null], 'saved_at' => $savedAt]));
        $this->assertSame(0, $this->script('force', $account->email)->getExitCode());
        $this->assertSame('cs', $this->localeOf($account));

        $save = $this->script('save', $account->email);
        $this->assertSame(0, $save->getExitCode(), $save->getOutput());
        $this->assertStringContainsString("was found and kept, not overwritten: account #{$account->id} {$account->email} (users.locale \"en\"), default_locale no row. These values are restored after this run.", $save->getOutput());
        $this->assertArrayNotHasKey('extraction_workers', $this->savedState(), 'An older state is kept as it is, the current number is not added to it.');
        $this->setWorkers(3);
        $audits = $this->workerAudits();

        $restore = $this->script('restore');
        $this->assertSame(0, $restore->getExitCode(), $restore->getOutput().$restore->getErrorOutput());
        $this->assertStringContainsString("Account #{$account->id} {$account->email}: users.locale \"cs\" restored to \"en\".", $restore->getOutput());
        $this->assertStringContainsString('Attachment workers: 3 left as it is (the state was saved before 0.28 and has no number of attachment workers).', $restore->getOutput());
        $this->assertStringContainsString("Scenario locale state from $savedAt restored and removed.", $restore->getOutput());
        $this->assertSame('en', $this->localeOf($account));
        $this->assertSame(3, $this->workers());
        $this->assertSame($audits, $this->workerAudits());
        $this->assertFileDoesNotExist($this->state());
    }

    public function test_a_saved_number_of_attachment_workers_that_cannot_be_stored_again_or_a_missing_account_is_reported(): void
    {
        $account = $this->account(null);
        $this->setWorkers(2);
        foreach (['"2"', '0', '5', '2.5', 'null', '"automatic"'] as $invalid) {
            file_put_contents($this->state(), sprintf('{"user_id": %d, "email": "%s", "locale": null, "default_locale": {"exists": false, "value": null}, "extraction_workers": %s, "saved_at": ""}', $account->id, $account->email, $invalid));
            $broken = $this->script('restore');
            $this->assertSame(1, $broken->getExitCode(), $invalid);
            $this->assertStringContainsString('cannot be read; nothing changed.', $broken->getOutput(), $invalid);
            $this->assertFileExists($this->state(), 'An unreadable state is kept for a look.');
        }
        $this->assertSame(2, $this->workers());
        unlink($this->state());

        $gone = $this->account(null);
        $this->assertSame(0, $this->script('save', $gone->email)->getExitCode());
        DB::table('users')->where('id', $gone->id)->delete();
        $this->setWorkers(StartupServices::AUTOMATIC);
        $audits = $this->workerAudits();
        $missing = $this->script('restore');
        $this->assertSame(1, $missing->getExitCode());
        $this->assertStringContainsString('Attachment workers: "auto" cannot be restored to 2 without the saved account; choose it in Settings → Startup services.', $missing->getOutput());
        $this->assertSame(StartupServices::AUTOMATIC, $this->workers());
        $this->assertSame($audits, $this->workerAudits());
        $this->assertFileDoesNotExist($this->state());
    }

    public function test_the_script_refuses_clearly_and_changes_nothing_without_a_usable_account_or_state(): void
    {
        $account = $this->account('en');
        $other = $this->account(null);

        $unknown = $this->script('save', 'nobody@example.test');
        $this->assertSame(1, $unknown->getExitCode());
        $this->assertSame("There is no account with SCENARIO_EMAIL nobody@example.test; nothing changed.\n", $unknown->getOutput());
        $missing = $this->script('save');
        $this->assertSame(1, $missing->getExitCode());
        $this->assertSame("SCENARIO_EMAIL (.env.scenarios) is not set; nothing changed.\n", $missing->getOutput());
        $this->assertFileDoesNotExist($this->state());

        $force = $this->script('force', $account->email);
        $this->assertSame(1, $force->getExitCode());
        $this->assertStringStartsWith('No saved scenario locale state; nothing changed.', $force->getOutput());
        $this->assertSame('en', $this->localeOf($account), 'Without a saved state the account is never forced.');
        $usage = $this->script('reset', $account->email);
        $this->assertSame(2, $usage->getExitCode());
        $this->assertStringContainsString('Usage: php scripts/scenario-locale.php save|force|restore', $usage->getErrorOutput());

        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $before = (string) file_get_contents($this->state());
        $foreign = $this->script('save', $other->email);
        $this->assertSame(1, $foreign->getExitCode());
        $this->assertStringContainsString("belongs to account #{$account->id} {$account->email} (users.locale \"en\"), default_locale no row, attachment workers \"auto\", nightly archive check (enabled no row, time no row, limit_gb no row), bulk change limit no row, not to SCENARIO_EMAIL {$other->email}; nothing changed. Run php scripts/scenario-locale.php restore first.", $foreign->getOutput());
        $this->assertSame($before, file_get_contents($this->state()));

        file_put_contents($this->state(), '{"user_id": "1"');
        $this->script('force', $account->email);
        $broken = $this->script('restore');
        $this->assertSame(1, $broken->getExitCode());
        $this->assertStringContainsString('cannot be read; nothing changed.', $broken->getOutput());
        $this->assertFileExists($this->state(), 'An unreadable state is kept for a look.');
        $this->assertSame('en', $this->localeOf($account));
        $this->assertNull($this->localeOf($other));
    }

    public function test_restore_puts_back_the_rows_of_the_nightly_archive_check_through_its_settings_only_when_they_differ(): void
    {
        $account = $this->account(null);
        $this->setArchiveCheck(['enabled' => false, 'time' => '04:15', 'limit' => 3]);

        $save = $this->script('save', $account->email);
        $this->assertSame(0, $save->getExitCode(), $save->getOutput().$save->getErrorOutput());
        $this->assertStringContainsString('attachment workers "auto", nightly archive check (enabled row false, time row "04:15", limit_gb row 3), bulk change limit no row.', $save->getOutput());
        $this->assertSame([
            ArchiveCheckSettings::ENABLED => ['exists' => true, 'value' => false], ArchiveCheckSettings::TIME => ['exists' => true, 'value' => '04:15'], ArchiveCheckSettings::LIMIT_GB => ['exists' => true, 'value' => 3],
        ], $this->savedState()['archive_check']);
        $this->assertSame(0, $this->script('force', $account->email)->getExitCode());
        $this->assertSame([ArchiveCheckSettings::ENABLED => false, ArchiveCheckSettings::TIME => '04:15', ArchiveCheckSettings::LIMIT_GB => 3], $this->archiveCheckRows(), 'The nightly archive check is never forced.');
        $this->setArchiveCheck(['enabled' => true, 'time' => '05:00', 'limit' => ArchiveCheckSettings::AUTOMATIC]);
        $audits = $this->archiveCheckAudits();

        $restore = $this->script('restore');
        $this->assertSame(0, $restore->getExitCode(), $restore->getOutput().$restore->getErrorOutput());
        $actor = "(audited as settings.updated by account #{$account->id} {$account->email})";
        $this->assertStringContainsString("archive_check.enabled: no row restored to row false $actor.\narchive_check.time: row \"05:00\" restored to row \"04:15\" $actor.\narchive_check.limit_gb: no row restored to row 3 $actor.\n", $restore->getOutput());
        $this->assertSame([ArchiveCheckSettings::ENABLED => false, ArchiveCheckSettings::TIME => '04:15', ArchiveCheckSettings::LIMIT_GB => 3], $this->archiveCheckRows());
        $this->assertSame($audits + 3, $this->archiveCheckAudits());
        $events = AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->latest('id')->limit(3)->get()->reverse()->values();
        $this->assertSame([
            ['key' => ArchiveCheckSettings::ENABLED, 'previous' => true, 'value' => false],
            ['key' => ArchiveCheckSettings::TIME, 'previous' => '05:00', 'value' => '04:15'],
            ['key' => ArchiveCheckSettings::LIMIT_GB, 'previous' => ArchiveCheckSettings::AUTOMATIC, 'value' => 3],
        ], $events->pluck('context')->all());
        $this->assertSame([$account->id], $events->pluck('actor_id')->unique()->values()->all(), 'The script makes the requests, the actor is the SCENARIO_EMAIL account.');
        $this->assertSame(['127.0.0.1'], $events->pluck('ip_address')->unique()->values()->all());
        $this->assertFileDoesNotExist($this->state());

        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $audits = $this->archiveCheckAudits();
        $unchanged = $this->script('restore');
        $this->assertSame(0, $unchanged->getExitCode());
        $this->assertStringContainsString("archive_check.enabled: row false unchanged.\narchive_check.time: row \"04:15\" unchanged.\narchive_check.limit_gb: row 3 unchanged.\n", $unchanged->getOutput());
        $this->assertSame($audits, $this->archiveCheckAudits(), 'Nothing is stored or audited when nothing changed.');

        $this->setArchiveCheck(['enabled' => true, 'time' => ArchiveCheckSettings::DEFAULT_TIME, 'limit' => ArchiveCheckSettings::AUTOMATIC]);
        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $this->setArchiveCheck(['enabled' => false, 'time' => '04:15', 'limit' => 3]);
        $defaults = $this->script('restore');
        $this->assertSame(0, $defaults->getExitCode(), $defaults->getOutput());
        $this->assertStringContainsString("archive_check.time: row \"04:15\" restored to no row $actor.", $defaults->getOutput());
        $this->assertSame(array_fill_keys([ArchiveCheckSettings::ENABLED, ArchiveCheckSettings::TIME, ArchiveCheckSettings::LIMIT_GB], null), $this->archiveCheckRows(), 'The defaults again, no rows, not rows with the default values.');
        $this->assertSame(0, DB::table('settings')->where('key', 'like', 'archive_check.%')->count());
    }

    public function test_an_old_state_without_the_nightly_archive_check_leaves_it_alone_and_a_broken_or_unusable_one_is_reported(): void
    {
        $account = $this->account(null);
        $state = ['user_id' => $account->id, 'email' => $account->email, 'locale' => null, 'default_locale' => ['exists' => false, 'value' => null], 'extraction_workers' => 'auto', 'saved_at' => ''];
        file_put_contents($this->state(), (string) json_encode($state));
        $save = $this->script('save', $account->email);
        $this->assertSame(0, $save->getExitCode(), $save->getOutput());
        $this->assertArrayNotHasKey('archive_check', $this->savedState(), 'An older state is kept as it is, the current rows are not added to it.');
        $this->setArchiveCheck(['time' => '04:15']);
        $audits = $this->archiveCheckAudits();

        $old = $this->script('restore');
        $this->assertSame(0, $old->getExitCode(), $old->getOutput().$old->getErrorOutput());
        $this->assertStringContainsString('Nightly archive check (enabled no row, time row "04:15", limit_gb no row) left as it is (the state was saved before 0.29 and has no settings of the nightly archive check).', $old->getOutput());
        $this->assertSame('04:15', $this->archiveCheckRows()[ArchiveCheckSettings::TIME]);
        $this->assertSame($audits, $this->archiveCheckAudits());
        $this->assertFileDoesNotExist($this->state());

        $rows = fn (array $change) => [...array_fill_keys([ArchiveCheckSettings::ENABLED, ArchiveCheckSettings::TIME, ArchiveCheckSettings::LIMIT_GB], ['exists' => false, 'value' => null]), ...$change];
        foreach ([[], [ArchiveCheckSettings::TIME => ['exists' => false, 'value' => null]], $rows([ArchiveCheckSettings::TIME => ['exists' => 'yes', 'value' => '04:15']]), $rows(['archive_check.other' => ['exists' => false, 'value' => null]]), 'auto'] as $invalid) {
            file_put_contents($this->state(), (string) json_encode([...$state, 'archive_check' => $invalid]));
            $broken = $this->script('restore');
            $this->assertSame(1, $broken->getExitCode(), (string) json_encode($invalid));
            $this->assertStringContainsString('cannot be read; nothing changed.', $broken->getOutput(), (string) json_encode($invalid));
            $this->assertFileExists($this->state(), 'An unreadable state is kept for a look.');
        }
        $this->assertSame('04:15', $this->archiveCheckRows()[ArchiveCheckSettings::TIME]);

        file_put_contents($this->state(), (string) json_encode([...$state, 'archive_check' => $rows([ArchiveCheckSettings::TIME => ['exists' => true, 'value' => '25:00'], ArchiveCheckSettings::LIMIT_GB => ['exists' => true, 'value' => '3']])]));
        $unusable = $this->script('restore');
        $this->assertSame(0, $unusable->getExitCode(), $unusable->getOutput().$unusable->getErrorOutput());
        $this->assertStringContainsString('WARNING: the saved archive_check.time row "25:00" cannot be stored again; the row is removed, which is read the same way.', $unusable->getOutput());
        $this->assertStringContainsString("archive_check.time: row \"04:15\" restored to no row (audited as settings.updated by account #{$account->id} {$account->email}).", $unusable->getOutput());
        $this->assertStringContainsString('WARNING: the saved archive_check.limit_gb row "3" cannot be stored again; the row is removed, which is read the same way.', $unusable->getOutput());
        $this->assertStringContainsString('archive_check.limit_gb: no row restored to no row (the same effective value, not audited).', $unusable->getOutput());
        $this->assertSame(array_fill_keys([ArchiveCheckSettings::ENABLED, ArchiveCheckSettings::TIME, ArchiveCheckSettings::LIMIT_GB], null), $this->archiveCheckRows());

        $gone = $this->account(null);
        $this->assertSame(0, $this->script('save', $gone->email)->getExitCode());
        DB::table('users')->where('id', $gone->id)->delete();
        $this->setArchiveCheck(['enabled' => false]);
        $audits = $this->archiveCheckAudits();
        $missing = $this->script('restore');
        $this->assertSame(1, $missing->getExitCode());
        $this->assertStringContainsString('archive_check.enabled: row false cannot be restored to no row without the saved account; set it in Settings → Nightly archive check.', $missing->getOutput());
        $this->assertFalse($this->archiveCheckRows()[ArchiveCheckSettings::ENABLED]);
        $this->assertSame($audits, $this->archiveCheckAudits());
        $this->assertFileDoesNotExist($this->state());
    }

    public function test_restore_puts_back_the_row_of_the_limit_of_the_bulk_changes_through_its_settings_only_when_it_differs(): void
    {
        $account = $this->account(null);
        $this->setBatchLimit(250);

        $save = $this->script('save', $account->email);
        $this->assertSame(0, $save->getExitCode(), $save->getOutput().$save->getErrorOutput());
        $this->assertStringContainsString('limit_gb no row), bulk change limit row 250.', $save->getOutput());
        $this->assertSame(['exists' => true, 'value' => 250], $this->savedState()['document_batches_limit']);
        $this->assertSame(0, $this->script('force', $account->email)->getExitCode());
        $this->assertSame(250, $this->batchLimitRow(), 'The limit of the bulk changes is never forced.');
        $this->setBatchLimit(10);
        $audits = $this->batchLimitAudits();

        $restore = $this->script('restore');
        $this->assertSame(0, $restore->getExitCode(), $restore->getOutput().$restore->getErrorOutput());
        $this->assertStringContainsString("archive_check.limit_gb: no row unchanged.\ndocument_batches.limit: row 10 restored to row 250 (audited as settings.updated by account #{$account->id} {$account->email}).\n", $restore->getOutput());
        $this->assertSame(250, $this->batchLimitRow());
        $this->assertSame($audits + 1, $this->batchLimitAudits());
        $event = AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->latest('id')->firstOrFail();
        $this->assertSame(['key' => DocumentBatchSettings::LIMIT, 'previous' => 10, 'value' => 250], $event->context);
        $this->assertSame([$account->id, '127.0.0.1'], [$event->actor_id, $event->ip_address], 'The script makes the request, the actor is the SCENARIO_EMAIL account.');
        $this->assertFileDoesNotExist($this->state());

        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $audits = $this->batchLimitAudits();
        $unchanged = $this->script('restore');
        $this->assertSame(0, $unchanged->getExitCode());
        $this->assertStringContainsString("document_batches.limit: row 250 unchanged.\n", $unchanged->getOutput());
        $this->assertSame($audits, $this->batchLimitAudits(), 'Nothing is stored or audited when nothing changed.');

        $this->setBatchLimit(DocumentBatchSettings::DEFAULT_LIMIT);
        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $this->assertSame(['exists' => false, 'value' => null], $this->savedState()['document_batches_limit']);
        $this->setBatchLimit(10);
        $defaults = $this->script('restore');
        $this->assertSame(0, $defaults->getExitCode(), $defaults->getOutput());
        $this->assertStringContainsString("document_batches.limit: row 10 restored to no row (audited as settings.updated by account #{$account->id} {$account->email}).", $defaults->getOutput());
        $this->assertSame(0, DB::table('settings')->where('key', DocumentBatchSettings::LIMIT)->count(), 'The default again, no row, not a row with the default value.');
    }

    public function test_an_old_state_without_the_limit_of_the_bulk_changes_leaves_it_alone_and_a_broken_or_unusable_one_is_reported(): void
    {
        $account = $this->account(null);
        $rows = array_fill_keys([ArchiveCheckSettings::ENABLED, ArchiveCheckSettings::TIME, ArchiveCheckSettings::LIMIT_GB], ['exists' => false, 'value' => null]);
        $state = ['user_id' => $account->id, 'email' => $account->email, 'locale' => null, 'default_locale' => ['exists' => false, 'value' => null], 'extraction_workers' => 'auto', 'archive_check' => $rows, 'saved_at' => ''];
        file_put_contents($this->state(), (string) json_encode($state));
        $this->assertSame(0, $this->script('save', $account->email)->getExitCode());
        $this->assertArrayNotHasKey('document_batches_limit', $this->savedState(), 'An older state is kept as it is, the current row is not added to it.');
        $this->setBatchLimit(10);
        $audits = $this->batchLimitAudits();

        $old = $this->script('restore');
        $this->assertSame(0, $old->getExitCode(), $old->getOutput().$old->getErrorOutput());
        $this->assertStringContainsString('Bulk change limit row 10 left as it is (the state was saved before 0.31 and has no limit of the bulk changes).', $old->getOutput());
        $this->assertSame(10, $this->batchLimitRow());
        $this->assertSame($audits, $this->batchLimitAudits());
        $this->assertFileDoesNotExist($this->state());

        foreach (['auto', [], ['exists' => 'yes', 'value' => 250], ['exists' => true]] as $invalid) {
            file_put_contents($this->state(), (string) json_encode([...$state, 'document_batches_limit' => $invalid]));
            $broken = $this->script('restore');
            $this->assertSame(1, $broken->getExitCode(), (string) json_encode($invalid));
            $this->assertStringContainsString('cannot be read; nothing changed.', $broken->getOutput(), (string) json_encode($invalid));
            $this->assertFileExists($this->state(), 'An unreadable state is kept for a look.');
        }
        $this->assertSame(10, $this->batchLimitRow());

        foreach ([['exists' => true, 'value' => DocumentBatchSettings::MAX_LIMIT + 1], ['exists' => true, 'value' => '250']] as $unusable) {
            $this->setBatchLimit(10);
            file_put_contents($this->state(), (string) json_encode([...$state, 'document_batches_limit' => $unusable]));
            $restored = $this->script('restore');
            $this->assertSame(0, $restored->getExitCode(), $restored->getOutput().$restored->getErrorOutput());
            $this->assertStringContainsString('WARNING: the saved document_batches.limit row '.json_encode($unusable['value']).' cannot be stored again; the row is removed, which is read the same way.', $restored->getOutput());
            $this->assertStringContainsString("document_batches.limit: row 10 restored to no row (audited as settings.updated by account #{$account->id} {$account->email}).", $restored->getOutput());
            $this->assertNull($this->batchLimitRow());
        }

        $gone = $this->account(null);
        $this->assertSame(0, $this->script('save', $gone->email)->getExitCode());
        DB::table('users')->where('id', $gone->id)->delete();
        $this->setBatchLimit(10);
        $audits = $this->batchLimitAudits();
        $missing = $this->script('restore');
        $this->assertSame(1, $missing->getExitCode());
        $this->assertStringContainsString('document_batches.limit: row 10 cannot be restored to no row without the saved account; set it in Settings → Bulk changes.', $missing->getOutput());
        $this->assertSame(10, $this->batchLimitRow());
        $this->assertSame($audits, $this->batchLimitAudits());
        $this->assertFileDoesNotExist($this->state());
    }
}
