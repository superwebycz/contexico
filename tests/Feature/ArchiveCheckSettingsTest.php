<?php

namespace Tests\Feature;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Jobs\ArchiveCheckBatch;
use App\Models\ArchiveCheckRun;
use App\Models\AuditEvent;
use App\Models\User;
use App\System\ArchiveCheck;
use App\System\ArchiveCheckSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsArchive;
use Tests\TestCase;

/**
 * Milestone 29, part C (T9, refinements 3 and 4): the nightly archive check is on, at 03:30 in the zone of the server
 * and Automatic without any row of settings (a fresh install and the update); the zone comes from /etc/timezone or the
 * link /etc/localtime, UTC otherwise; the window of three hours starts at the last occurrence of the chosen time, also
 * over midnight and through summer time, with one attempt in it; a change is stored and audited only when it is one;
 * the schedule asks due() every minute without overlapping and --background starts a light check in the queue.
 */
class ArchiveCheckSettingsTest extends TestCase
{
    use BuildsArchive, RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = storage_path('framework/testing/timezone-'.getmypid().'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->directory);
        $directory = $this->directory;
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));
    }

    /**
     * The settings with a zone file of the given content (null: none) and a link /etc/localtime to the given target.
     */
    private function settings(?string $timezone = 'Europe/Prague', ?string $link = null): ArchiveCheckSettings
    {
        $file = $this->directory.'/timezone';
        $localtime = $this->directory.'/localtime';
        File::delete([$file]);
        if (is_link($localtime)) {
            unlink($localtime);
        }
        if ($timezone !== null) {
            File::put($file, $timezone."\n");
        }
        if ($link !== null) {
            symlink($link, $localtime);
        }

        return new ArchiveCheckSettings(app(AuditLog::class), app(ArchiveCheck::class), $file, $localtime);
    }

    private function scheduleRun(string $startedAt, string $status = ArchiveCheckRun::DONE, string $source = 'schedule'): void
    {
        DB::table('archive_check_runs')->insert([
            'kind' => ArchiveCheckRun::LIGHT, 'source' => $source, 'status' => $status, 'phase' => ArchiveCheckRun::PHASE_DONE, 'counts' => '{}',
            'started_at' => Carbon::parse($startedAt)->utc(), 'finished_at' => Carbon::parse($startedAt)->utc(), 'created_at' => Carbon::parse($startedAt)->utc(), 'updated_at' => Carbon::parse($startedAt)->utc(),
        ]);
    }

    private function nextRun(ArchiveCheckSettings $settings, string $at): ?string
    {
        return $settings->nextRunAt(Carbon::parse($at, 'Europe/Prague'))?->toIso8601String();
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function command(array $options): PendingCommand
    {
        $command = $this->artisan('contexico:archive-check', $options);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function store(string $key, mixed $value): void
    {
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()]);
    }

    public function test_without_rows_the_check_is_on_at_half_past_three_and_automatic(): void
    {
        $settings = $this->settings();

        $this->assertSame(['enabled' => true, 'time' => '03:30', 'limit' => 'auto'], $settings->values());
        $this->assertSame(0, DB::table('settings')->where('key', 'like', 'archive_check.%')->count());
        $this->assertSame(2 * ArchiveCheck::GB, $settings->hashLimitBytes(), 'Automatic: at least 2 GB a night.');

        foreach ([[ArchiveCheckSettings::ENABLED, 'yes'], [ArchiveCheckSettings::TIME, '25:00'], [ArchiveCheckSettings::LIMIT_GB, 1001]] as [$key, $broken]) {
            $this->store($key, $broken);
        }
        $this->assertSame(['enabled' => true, 'time' => '03:30', 'limit' => 'auto'], $settings->values(), 'A broken row means the default.');

        $this->store(ArchiveCheckSettings::LIMIT_GB, 3);
        $this->assertSame(3 * ArchiveCheck::GB, $settings->hashLimitBytes());
    }

    /**
     * @return array<string, array{string|null, string|null, string}>
     */
    public static function zones(): array
    {
        return [
            'the zone file' => ['Europe/Prague', '/usr/share/zoneinfo/America/New_York', 'Europe/Prague'],
            'the link when there is no file' => [null, '/usr/share/zoneinfo/America/New_York', 'America/New_York'],
            'a relative link' => [null, '../usr/share/zoneinfo/Asia/Tokyo', 'Asia/Tokyo'],
            'a link into the posix tree' => [null, '/usr/share/zoneinfo/posix/Europe/Berlin', 'Europe/Berlin'],
            'the link when the file names no zone' => ['Mars/Olympus', '/usr/share/zoneinfo/Europe/Vienna', 'Europe/Vienna'],
            'a link outside zoneinfo' => [null, '/etc/somewhere/Europe/Paris', 'UTC'],
            'an offset is no zone name' => ['+01:00', null, 'UTC'],
            'nothing' => [null, null, 'UTC'],
        ];
    }

    #[DataProvider('zones')]
    public function test_the_zone_of_the_server_comes_from_the_system_and_falls_back_to_utc(?string $file, ?string $link, string $expected): void
    {
        $this->assertSame($expected, $this->settings($file, $link)->timezone());
    }

    public function test_the_nightly_window_lasts_three_hours_from_the_chosen_time_in_the_zone_of_the_server(): void
    {
        $settings = $this->settings('Europe/Prague');

        $this->assertFalse($settings->due(Carbon::parse('2026-11-25 03:29:59', 'Europe/Prague')), 'Before the time (the window of yesterday is over).');
        $this->assertTrue($settings->due(Carbon::parse('2026-11-25 03:30:00', 'Europe/Prague')));
        $this->assertTrue($settings->due(Carbon::parse('2026-11-25 02:30:00', 'UTC')), 'The time is read in the zone of the server, not of the application.');
        $this->assertTrue($settings->due(Carbon::parse('2026-11-25 06:29:59', 'Europe/Prague')));
        $this->assertFalse($settings->due(Carbon::parse('2026-11-25 06:30:00', 'Europe/Prague')), 'Not later than three hours.');
        $this->assertFalse($settings->due(Carbon::parse('2026-11-25 12:00:00', 'Europe/Prague')));

        $this->assertTrue($this->settings('UTC')->due(Carbon::parse('2026-11-25 03:30:00', 'UTC')), 'With UTC as the zone of the server.');
        $this->assertFalse($this->settings('UTC')->due(Carbon::parse('2026-11-25 03:30:00', 'Europe/Prague')));
    }

    public function test_one_attempt_a_window_counts_only_nightly_checks_and_also_one_that_failed(): void
    {
        $settings = $this->settings('Europe/Prague');
        $at = Carbon::parse('2026-11-25 04:00:00', 'Europe/Prague');

        $this->scheduleRun('2026-11-24 03:31:00 Europe/Prague');
        $this->scheduleRun('2026-11-25 03:40:00 Europe/Prague', ArchiveCheckRun::DONE, 'admin');
        $this->scheduleRun('2026-11-25 03:45:00 Europe/Prague', ArchiveCheckRun::DONE, 'terminal');
        $this->assertTrue($settings->due($at), 'Last night and checks of an administrator or the terminal do not count.');

        $this->scheduleRun('2026-11-25 03:31:00 Europe/Prague', ArchiveCheckRun::FAILED);
        $this->assertFalse($settings->due($at), 'One attempt a night, also when it failed.');
        $this->assertFalse($settings->due(Carbon::parse('2026-11-25 06:00:00', 'Europe/Prague')));
        $this->assertTrue($settings->due(Carbon::parse('2026-11-26 03:30:00', 'Europe/Prague')), 'The next night again.');

        $this->scheduleRun('2026-11-27 03:30:00 Europe/Prague');
        $this->assertFalse($settings->due(Carbon::parse('2026-11-27 03:31:00', 'Europe/Prague')), 'A nightly check that started at the very start of the window counts for it.');
    }

    public function test_a_window_over_midnight_starts_once(): void
    {
        $settings = $this->settings('Europe/Prague');
        $admin = User::factory()->admin()->create();
        $settings->setTime(Request::create('/'), $admin, '23:00');

        $this->assertFalse($settings->due(Carbon::parse('2026-11-25 22:59:00', 'Europe/Prague')));
        $this->assertTrue($settings->due(Carbon::parse('2026-11-25 23:00:00', 'Europe/Prague')));
        $this->assertTrue($settings->due(Carbon::parse('2026-11-26 00:30:00', 'Europe/Prague')), 'A server that was off at 23:00 starts after midnight.');
        $this->assertTrue($settings->due(Carbon::parse('2026-11-26 01:59:59', 'Europe/Prague')));
        $this->assertFalse($settings->due(Carbon::parse('2026-11-26 02:00:00', 'Europe/Prague')), 'At most three hours after the time.');

        $this->scheduleRun('2026-11-25 23:30:00 Europe/Prague');
        $this->assertFalse($settings->due(Carbon::parse('2026-11-26 00:30:00', 'Europe/Prague')), 'No second check after midnight in the same window.');
        $this->assertFalse($settings->due(Carbon::parse('2026-11-25 23:45:00', 'Europe/Prague')));
        $this->assertTrue($settings->due(Carbon::parse('2026-11-26 23:00:00', 'Europe/Prague')), 'The window of the next day.');
    }

    public function test_summer_time_neither_skips_nor_doubles_the_check(): void
    {
        $settings = $this->settings('Europe/Prague');
        $admin = User::factory()->admin()->create();

        $this->assertTrue($settings->due(Carbon::parse('2026-03-29 01:30:00', 'UTC')), '03:30 on the day the clock jumps from 02:00 to 03:00 is 01:30 UTC.');
        $this->assertFalse($settings->due(Carbon::parse('2026-03-29 01:29:00', 'UTC')));
        $this->assertTrue($settings->due(Carbon::parse('2026-10-25 02:30:00', 'UTC')), '03:30 on the day the clock goes back is 02:30 UTC.');
        $this->assertFalse($settings->due(Carbon::parse('2026-10-25 01:30:00', 'UTC')), '01:30 UTC that night is 02:30 local time, before the time.');

        $settings->setTime(Request::create('/'), $admin, '02:30');
        $this->assertTrue($settings->due(Carbon::parse('2026-03-29 01:30:00', 'UTC')), 'A time that does not exist that night (02:30) moves on with the clock to 03:30 and is not skipped.');
        $this->assertFalse($settings->due(Carbon::parse('2026-03-29 00:59:00', 'UTC')));

        $this->assertFalse($settings->due(Carbon::parse('2026-10-25 00:30:00', 'UTC')), 'Of the two 02:30 of the night the clock goes back, the window starts at one only (the second, 01:30 UTC).');
        $this->assertTrue($settings->due(Carbon::parse('2026-10-25 01:30:00', 'UTC')));
        $this->scheduleRun('2026-10-25 01:31:00 UTC');
        $this->assertFalse($settings->due(Carbon::parse('2026-10-25 02:00:00', 'UTC')), 'No second check that night.');
        $this->assertFalse($settings->due(Carbon::parse('2026-10-25 04:29:00', 'UTC')));
    }

    public function test_summer_time_in_eastern_europe_neither_skips_nor_doubles_the_default_check(): void
    {
        $settings = $this->settings('Europe/Helsinki');

        $this->assertFalse($settings->due(Carbon::parse('2026-03-29 01:29:00', 'UTC')));
        $this->assertTrue($settings->due(Carbon::parse('2026-03-29 01:30:00', 'UTC')), 'In Eastern Europe the clock jumps from 03:00 to 04:00, so 03:30 does not exist that night: the check starts at 04:30 local time and is not skipped.');
        $this->assertFalse($settings->due(Carbon::parse('2026-10-25 00:30:00', 'UTC')), 'Of the two 03:30 of the night the clock goes back in Eastern Europe, the window starts at one only (the second).');
        $this->assertTrue($settings->due(Carbon::parse('2026-10-25 01:30:00', 'UTC')));
        $this->scheduleRun('2026-10-25 01:31:00 UTC');
        $this->assertFalse($settings->due(Carbon::parse('2026-10-25 02:00:00', 'UTC')), 'No second check that night.');
    }

    public function test_a_switched_off_check_and_a_database_before_the_migration_are_never_due(): void
    {
        $settings = $this->settings('Europe/Prague');
        $admin = User::factory()->admin()->create();
        $settings->setEnabled(Request::create('/'), $admin, false);
        $this->assertFalse($settings->due(Carbon::parse('2026-11-25 03:30:00', 'Europe/Prague')));
        $this->assertNull($settings->nextRunAt(Carbon::parse('2026-11-25 03:30:00', 'Europe/Prague')));

        Schema::shouldReceive('hasTable')->once()->with('archive_check_runs')->andReturn(false);
        DB::enableQueryLog();
        $this->assertFalse($settings->due(Carbon::parse('2026-11-25 03:30:00', 'Europe/Prague')));
        $this->assertSame([], DB::getQueryLog(), 'Before the migration of milestone 29 nothing is read.');
    }

    public function test_the_next_run_is_the_chosen_time_of_the_next_day_or_the_next_minute_in_an_open_window(): void
    {
        $settings = $this->settings('Europe/Prague');

        $this->assertSame('2026-11-26T03:30:00+01:00', $this->nextRun($settings, '2026-11-25 10:00:00'));
        $this->assertSame('2026-11-25T03:30:00+01:00', $this->nextRun($settings, '2026-11-25 01:00:00'));
        $this->assertSame('2026-11-25T04:01:00+01:00', $this->nextRun($settings, '2026-11-25 04:00:20'), 'The window is open and nothing started yet.');
        $this->scheduleRun('2026-11-25 03:30:10 Europe/Prague');
        $this->assertSame('2026-11-26T03:30:00+01:00', $this->nextRun($settings, '2026-11-25 04:00:20'));
        $this->assertSame('2026-03-29T03:30:00+02:00', $this->nextRun($settings, '2026-03-28 12:00:00'), 'Summer time.');
    }

    public function test_a_change_is_stored_only_as_a_difference_from_the_default_and_audited_only_when_it_changes(): void
    {
        $settings = $this->settings();
        $admin = User::factory()->admin()->create();
        $request = Request::create('/');

        $settings->setTime($request, $admin, '04:15');
        $settings->setTime($request, $admin, '04:15');
        $settings->setLimit($request, $admin, 3);
        $settings->setEnabled($request, $admin, false);
        $settings->setEnabled($request, $admin, false);
        $this->assertSame(['enabled' => false, 'time' => '04:15', 'limit' => 3], $settings->values());
        $this->assertSame([ArchiveCheckSettings::ENABLED => 'false', ArchiveCheckSettings::LIMIT_GB => '3', ArchiveCheckSettings::TIME => '"04:15"'], DB::table('settings')->where('key', 'like', 'archive_check.%')->orderBy('key')->pluck('value', 'key')->all());

        $settings->setTime($request, $admin, '03:30');
        $settings->setLimit($request, $admin, 'auto');
        $settings->setEnabled($request, $admin, true);
        $settings->setEnabled($request, $admin, true);
        $this->assertSame(0, DB::table('settings')->where('key', 'like', 'archive_check.%')->count(), 'The defaults leave no row.');

        $this->assertSame([
            [ArchiveCheckSettings::TIME, '03:30', '04:15'],
            [ArchiveCheckSettings::LIMIT_GB, 'auto', 3],
            [ArchiveCheckSettings::ENABLED, true, false],
            [ArchiveCheckSettings::TIME, '04:15', '03:30'],
            [ArchiveCheckSettings::LIMIT_GB, 3, 'auto'],
            [ArchiveCheckSettings::ENABLED, false, true],
        ], AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->orderBy('id')->get()->map(fn (AuditEvent $event) => [$event->context['key'], $event->context['previous'], $event->context['value']])->all());
    }

    public function test_values_out_of_range_are_refused(): void
    {
        $settings = $this->settings();
        $admin = User::factory()->admin()->create();
        $request = Request::create('/');

        foreach ([fn () => $settings->setTime($request, $admin, '4:15'), fn () => $settings->setTime($request, $admin, '24:00'), fn () => $settings->setLimit($request, $admin, 0), fn () => $settings->setLimit($request, $admin, 1001)] as $i => $change) {
            try {
                $change();
                $this->fail("Change $i was accepted.");
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(0, DB::table('settings')->where('key', 'like', 'archive_check.%')->count());
        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_the_schedule_asks_every_minute_without_overlapping_and_the_command_starts_a_light_check_in_the_queue(): void
    {
        $this->assertStringContainsString("Schedule::command('contexico:archive-check --background')->everyMinute()->withoutOverlapping()->when(fn () => app(ArchiveCheckSettings::class)->due());", (string) file_get_contents(base_path('routes/console.php')));

        Queue::fake();
        $this->store(ArchiveCheckSettings::LIMIT_GB, 3);
        $this->command(['--background' => true])->expectsOutputToContain('je zařazená a poběží na pozadí')->assertExitCode(0)->run();
        $run = ArchiveCheckRun::query()->sole();
        $this->assertSame([ArchiveCheckRun::LIGHT, 'schedule', ArchiveCheckRun::QUEUED, 3 * ArchiveCheck::GB, null], [$run->kind, $run->source, $run->status, $run->hash_limit_bytes, $run->requested_by]);
        Queue::assertPushedOn('extraction', ArchiveCheckBatch::class, fn (ArchiveCheckBatch $job) => $job->runId === $run->id);

        $this->command(['--background' => true])->expectsOutputToContain('Kontrola archivu už běží')->assertExitCode(2)->run();
        $this->assertSame(1, ArchiveCheckRun::query()->count());
    }

    public function test_without_options_the_terminal_verifies_the_nightly_amount_of_the_settings(): void
    {
        $this->store(ArchiveCheckSettings::LIMIT_GB, 5);
        $this->attachment('content');

        $this->command([])->expectsOutputToContain('obsah souborů nejvýš 5 GB')->assertExitCode(0)->run();

        $this->assertSame(5 * ArchiveCheck::GB, ArchiveCheckRun::query()->sole()->hash_limit_bytes);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function refusedWithBackground(): array
    {
        return [
            'with quarantine' => [['--background' => true, '--quarantine' => true]],
            'with full' => [['--background' => true, '--full' => true]],
            'with limit' => [['--background' => true, '--limit' => '1']],
            'with the list' => [['--background' => true, '--list-orphans' => true]],
            'with max' => [['--background' => true, '--max' => '5']],
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    #[DataProvider('refusedWithBackground')]
    public function test_background_is_refused_with_any_other_option(array $options): void
    {
        Queue::fake();

        $this->command($options)->expectsOutputToContain('Volba --background je jen pro noční plán')->assertExitCode(1)->run();

        $this->assertSame(0, ArchiveCheckRun::query()->count());
        Queue::assertNothingPushed();
    }
}
