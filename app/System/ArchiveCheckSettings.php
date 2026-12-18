<?php

namespace App\System;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\ArchiveCheckRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * The nightly archive check (milestone 29, refinements 3 and 4, T9): on or off, the time of day in the zone of the
 * server and how much content it verifies a night (Automatic, or a fixed 1 to 1000 GB). Three rows of settings outside
 * AppSettings, each written only when it differs from the default (no row: on, 03:30, Automatic), so it is on after a
 * fresh install and after the update. A change is audited with its key, the previous and the new value only when it
 * really changes; the API and the scenario safeguard use the same setters.
 *
 * The zone of the server comes from the operating system: /etc/timezone, else the target of /etc/localtime below
 * zoneinfo/, UTC when neither names a valid zone; it is never stored. The nightly window starts at the last
 * occurrence of the chosen time and lasts three hours, also over midnight; within it the check starts once.
 */
class ArchiveCheckSettings
{
    public const ENABLED = 'archive_check.enabled';

    public const TIME = 'archive_check.time';

    public const LIMIT_GB = 'archive_check.limit_gb';

    public const AUTOMATIC = 'auto';

    /**
     * After the changes of summer time in Central and Western Europe and the USA (02:00 to 03:00), outside working
     * hours almost anywhere; where the clock changes from 03:00 to 04:00 (Eastern Europe) the window still starts once.
     */
    public const DEFAULT_TIME = '03:30';

    public const MAX_GB = 1000;

    public const TIME_PATTERN = '/^([01][0-9]|2[0-3]):[0-5][0-9]$/';

    /**
     * A server that was off at the chosen time still starts the check within this time, never later in the morning.
     */
    public const WINDOW_SECONDS = 3 * 3600;

    public function __construct(
        private readonly AuditLog $audit,
        private readonly ArchiveCheck $check,
        private readonly string $timezoneFile = '/etc/timezone',
        private readonly string $localtimeLink = '/etc/localtime',
    ) {}

    /**
     * @return array{enabled: bool, time: string, limit: 'auto'|int}
     */
    public function values(): array
    {
        $stored = DB::table('settings')->whereIn('key', [self::ENABLED, self::TIME, self::LIMIT_GB])->pluck('value', 'key')
            ->map(fn (mixed $value) => is_string($value) ? json_decode($value, true) : null);
        $enabled = $stored->get(self::ENABLED);
        $time = $stored->get(self::TIME);
        $limit = $stored->get(self::LIMIT_GB);

        return [
            'enabled' => ! is_bool($enabled) || $enabled,
            'time' => is_string($time) && preg_match(self::TIME_PATTERN, $time) === 1 ? $time : self::DEFAULT_TIME,
            'limit' => is_int($limit) && $limit >= 1 && $limit <= self::MAX_GB ? $limit : self::AUTOMATIC,
        ];
    }

    /**
     * The nightly amount of content verification in bytes: Automatic (ArchiveCheck::automaticHashBytes) or the fixed
     * number of GB.
     */
    public function hashLimitBytes(): int
    {
        $limit = $this->values()['limit'];

        return $limit === self::AUTOMATIC ? $this->check->automaticHashBytes() : $limit * ArchiveCheck::GB;
    }

    /**
     * The settings for the interface: the time with the zone of the server, the automatic amount in GB and the next
     * nightly start (null when off).
     *
     * @return array{enabled: bool, time: string, timezone: string, limit: array{setting: 'auto'|int, automatic_gb: int}, next_run_at: string|null}
     */
    public function overview(): array
    {
        $values = $this->values();

        return [
            'enabled' => $values['enabled'],
            'time' => $values['time'],
            'timezone' => $this->timezone(),
            'limit' => ['setting' => $values['limit'], 'automatic_gb' => intdiv($this->check->automaticHashBytes(), ArchiveCheck::GB)],
            'next_run_at' => $this->nextRunAt()?->toIso8601String(),
        ];
    }

    /**
     * The zone of the server: /etc/timezone, else the target of the link /etc/localtime below zoneinfo/, else UTC; only
     * a valid IANA name counts.
     */
    public function timezone(): string
    {
        $name = trim((string) @file_get_contents($this->timezoneFile));
        if (! self::validZone($name)) {
            $target = @readlink($this->localtimeLink);
            $at = is_string($target) ? strpos($target, 'zoneinfo/') : false;
            $name = is_string($target) && $at !== false ? (string) preg_replace('#^(posix|right)/#', '', substr($target, $at + strlen('zoneinfo/'))) : '';
        }

        return self::validZone($name) ? $name : 'UTC';
    }

    /**
     * Whether the nightly check should start now (the scheduler asks every minute): it is on, now is within the window
     * that starts at the last occurrence of the chosen time, and no nightly check started since the start of that
     * window, not even one that failed (one attempt a night). False before the migration of milestone 29.
     */
    public function due(?CarbonInterface $now = null): bool
    {
        if (! Schema::hasTable('archive_check_runs')) {
            return false;
        }
        $values = $this->values();
        if (! $values['enabled']) {
            return false;
        }

        $now = CarbonImmutable::instance($now ?? Carbon::now());
        $start = $this->windowStart($now, $values['time']);
        if ($now->getTimestamp() >= $start->getTimestamp() + self::WINDOW_SECONDS) {
            return false;
        }

        return ! ArchiveCheckRun::query()->where('source', 'schedule')->where('started_at', '>=', $start->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s'))->exists();
    }

    /**
     * The next nightly start in the zone of the server: null when off; the next minute while the window is open and the
     * check has not started in it yet, otherwise the chosen time of the next day.
     */
    public function nextRunAt(?CarbonInterface $now = null): ?CarbonImmutable
    {
        $values = $this->values();
        if (! $values['enabled']) {
            return null;
        }

        $now = CarbonImmutable::instance($now ?? Carbon::now());
        $zone = new DateTimeZone($this->timezone());
        if ($this->due($now)) {
            return $now->setTimezone($zone)->startOfMinute()->addMinute();
        }

        return self::at($this->windowStart($now, $values['time'])->setTimezone($zone)->addDay()->format('Y-m-d'), $values['time'], $zone);
    }

    /**
     * The start of the current or the last window: the chosen time today in the zone of the server, or yesterday when
     * now is earlier. A time that does not exist on a day of summer time moves on with the clock.
     */
    public function windowStart(CarbonInterface $now, ?string $time = null): CarbonImmutable
    {
        $time ??= $this->values()['time'];
        $zone = new DateTimeZone($this->timezone());
        $local = CarbonImmutable::instance($now)->setTimezone($zone);
        $start = self::at($local->format('Y-m-d'), $time, $zone);

        return $start->getTimestamp() > $local->getTimestamp() ? self::at($local->subDay()->format('Y-m-d'), $time, $zone) : $start;
    }

    public function setEnabled(Request $request, User $admin, bool $enabled): void
    {
        $this->store($request, $admin, self::ENABLED, $enabled, $enabled === true);
    }

    public function setTime(Request $request, User $admin, string $time): void
    {
        if (preg_match(self::TIME_PATTERN, $time) !== 1) {
            throw new InvalidArgumentException('The time of the nightly archive check is HH:MM.');
        }

        $this->store($request, $admin, self::TIME, $time, $time === self::DEFAULT_TIME);
    }

    /**
     * @param  'auto'|int  $limit
     */
    public function setLimit(Request $request, User $admin, string|int $limit): void
    {
        if ($limit !== self::AUTOMATIC && (! is_int($limit) || $limit < 1 || $limit > self::MAX_GB)) {
            throw new InvalidArgumentException('The nightly amount is auto or 1 to '.self::MAX_GB.' GB.');
        }

        $this->store($request, $admin, self::LIMIT_GB, $limit, $limit === self::AUTOMATIC);
    }

    /**
     * Stores one value (the default deletes the row) and audits a real change of the effective value.
     */
    private function store(Request $request, User $admin, string $key, bool|string|int $value, bool $default): void
    {
        DB::transaction(function () use ($request, $admin, $key, $value, $default) {
            $previous = $this->values()[[self::ENABLED => 'enabled', self::TIME => 'time', self::LIMIT_GB => 'limit'][$key]];
            if ($default) {
                DB::table('settings')->where('key', $key)->delete();
            } else {
                DB::table('settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value), 'updated_by' => $admin->id, 'updated_at' => now(), 'created_at' => now()]);
            }

            if ($previous !== $value) {
                $this->audit->recordSettings($request, AuditEventType::SettingsUpdated, ['key' => $key, 'previous' => $previous, 'value' => $value]);
            }
        });
    }

    private static function at(string $date, string $time, DateTimeZone $zone): CarbonImmutable
    {
        return CarbonImmutable::parse("$date $time:00", $zone);
    }

    private static function validZone(string $name): bool
    {
        return $name !== '' && in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
    }
}
