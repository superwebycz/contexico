<?php

namespace Tests\Feature;

use App\System\DateTimeBlueprint;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

class DateTimeColumnsTest extends TestCase
{
    use CommitsFulltextData;

    private const MIGRATION = 'database/migrations/2026_12_03_100000_store_times_as_datetime.php';

    private const LEGACY = 'dst_legacy_times';

    private const FRESH = 'dst_fresh_times';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists(self::LEGACY);
        Schema::dropIfExists(self::FRESH);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists(self::LEGACY);
        Schema::dropIfExists(self::FRESH);

        parent::tearDown();
    }

    /**
     * @return array<string, array{string, string, string|null, string, string}>
     */
    private static function columns(string $table): array
    {
        $columns = [];
        foreach (DB::select('SELECT COLUMN_NAME AS col, DATA_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS `default`, EXTRA AS extra, COLUMN_COMMENT AS comment, DATETIME_PRECISION AS `precision` FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]) as $column) {
            $columns[(string) $column->col] = [(string) $column->type.'('.(int) $column->precision.')', (string) $column->nullable, $column->default === null ? null : strtolower((string) $column->default), strtolower((string) $column->extra), (string) $column->comment];
        }

        return $columns;
    }

    public function test_no_column_keeps_a_time_as_timestamp_or_takes_the_clock_of_the_database_session(): void
    {
        $this->assertSame([], DB::select("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE = 'timestamp'"));
        $this->assertSame([], DB::select("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND (LOWER(COALESCE(COLUMN_DEFAULT, '')) LIKE 'current_timestamp%' OR LOWER(EXTRA) LIKE '%on update%')"));
        $this->assertSame([['datetime(0)', 'NO', 'utc_timestamp()', '', '']], [self::columns('audit_events')['created_at']]);
        $this->assertSame([['datetime(0)', 'NO', 'utc_timestamp()', '', '']], [self::columns('failed_jobs')['failed_at']]);

        $id = DB::table('audit_events')->insertGetId(['event' => 'document.created', 'subject_type' => 'document', 'subject_id' => 1, 'context' => '{}']);
        $row = DB::selectOne('SELECT TIMESTAMPDIFF(SECOND, created_at, UTC_TIMESTAMP()) AS behind FROM audit_events WHERE id = ?', [$id]);
        $this->assertContains((int) $row->behind, [0, 1, 2], 'An event without a time gets the time in UTC, not the clock of the session.');
    }

    public function test_new_tables_get_datetime_for_every_kind_of_time_column(): void
    {
        $this->assertInstanceOf(DateTimeBlueprint::class, app(Blueprint::class, ['connection' => DB::connection(), 'table' => 'x']));
        Schema::create(self::FRESH, function (Blueprint $table) {
            $table->id();
            $table->timestamps();
            $table->softDeletes();
            $table->timestamp('seen_at');
            $table->timestampTz('sent_at')->nullable();
            $table->timestamp('measured_at', 3)->nullable();
        });

        $this->assertSame([
            'id' => ['bigint(0)', 'NO', null, 'auto_increment', ''],
            'created_at' => ['datetime(0)', 'YES', 'null', '', ''],
            'updated_at' => ['datetime(0)', 'YES', 'null', '', ''],
            'deleted_at' => ['datetime(0)', 'YES', 'null', '', ''],
            'seen_at' => ['datetime(0)', 'NO', null, '', ''],
            'sent_at' => ['datetime(0)', 'YES', 'null', '', ''],
            'measured_at' => ['datetime(3)', 'YES', 'null', '', ''],
        ], self::columns(self::FRESH));
    }

    public function test_the_migration_turns_timestamp_columns_into_datetime_with_the_strings_the_application_wrote_and_runs_again_without_a_change(): void
    {
        DB::statement('CREATE TABLE '.self::LEGACY." (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, note VARCHAR(40) NOT NULL, created_at TIMESTAMP NULL DEFAULT NULL, sent_at TIMESTAMP NOT NULL, logged_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, measured_at TIMESTAMP(3) NULL DEFAULT NULL COMMENT 'Kept comment', touched_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP)");
        $written = [
            'summer' => '2026-07-01 12:00:00', 'winter' => '2026-12-01 12:00:00', 'autumn 00:30' => '2026-10-25 00:30:00', 'autumn 01:30' => '2026-10-25 01:30:00',
            'autumn 02:30' => '2026-10-25 02:30:00', 'spring 00:59' => '2027-03-28 00:59:00', 'spring 03:00' => '2027-03-28 03:00:00', 'range' => '2038-01-19 03:14:07',
        ];
        foreach ($written as $note => $utc) {
            DB::table(self::LEGACY)->insert(['note' => $note, 'created_at' => $utc, 'sent_at' => $utc, 'logged_at' => $utc, 'measured_at' => $utc.'.125', 'touched_at' => $utc]);
        }
        DB::table(self::LEGACY)->insert(['note' => 'empty', 'sent_at' => '2026-07-01 12:00:00']);
        $seen = fn () => DB::table(self::LEGACY)->orderBy('id')->get(['note', 'created_at', 'sent_at', 'logged_at', 'measured_at', 'touched_at'])->map(fn (object $row) => (array) $row)->all();
        $before = $seen();
        $zone = DB::selectOne('SELECT @@SESSION.time_zone AS zone, @@SESSION.lock_wait_timeout AS wait');

        (require base_path(self::MIGRATION))->up();

        $this->assertSame($before, $seen(), 'Every time reads back as the string the application wrote, also in the hour of the autumn change.');
        $this->assertSame([
            'id' => ['bigint(0)', 'NO', null, 'auto_increment', ''],
            'note' => ['varchar(0)', 'NO', null, '', ''],
            'created_at' => ['datetime(0)', 'YES', 'null', '', ''],
            'sent_at' => ['datetime(0)', 'NO', null, '', ''],
            'logged_at' => ['datetime(0)', 'NO', 'utc_timestamp()', '', ''],
            'measured_at' => ['datetime(3)', 'YES', 'null', '', 'Kept comment'],
            'touched_at' => ['datetime(0)', 'YES', 'null', '', ''],
        ], self::columns(self::LEGACY));
        $this->assertEquals($zone, DB::selectOne('SELECT @@SESSION.time_zone AS zone, @@SESSION.lock_wait_timeout AS wait'));

        DB::table(self::LEGACY)->where('note', 'summer')->update(['note' => 'summer again']);
        $this->assertSame('2026-07-01 12:00:00', DB::table(self::LEGACY)->where('note', 'summer again')->value('touched_at'), 'No time changes by itself on an update.');
        DB::table(self::LEGACY)->where('note', 'summer again')->update(['created_at' => '2027-03-28 02:30:00']);
        $this->assertSame('2027-03-28 02:30:00', DB::table(self::LEGACY)->where('note', 'summer again')->value('created_at'));

        $after = self::columns(self::LEGACY);
        $rows = $seen();
        (require base_path(self::MIGRATION))->up();
        $this->assertSame([$after, $rows], [self::columns(self::LEGACY), $seen()], 'A second run changes nothing.');
    }
}
