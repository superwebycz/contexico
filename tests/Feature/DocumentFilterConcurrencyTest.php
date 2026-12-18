<?php

namespace Tests\Feature;

use App\Documents\DocumentFilterLibrary;
use App\Models\DocumentFilter;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 26, T6: the writes of one owner wait for each other on the lock of the owner's row in users. A second
 * connection stands for another save of the same user (another tab or device) while the first one is inside its
 * transaction: it cannot take the lock, so the count against the limit of 30 and the free name hold until the first
 * save commits. The unique index (user_id, name_key) answers like a taken name. The data is committed (no
 * RefreshDatabase transaction) and the tables are truncated after every test.
 */
class DocumentFilterConcurrencyTest extends TestCase
{
    use CommitsFulltextData;

    private const OTHER = 'document_filters_other_save';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    protected function tearDown(): void
    {
        DB::purge(self::OTHER);
        parent::tearDown();
    }

    public function test_a_second_save_of_the_owner_waits_for_the_first_so_the_31st_filter_is_refused(): void
    {
        foreach (range(1, 29) as $number) {
            DB::table('document_filters')->insert(['user_id' => $this->user->id, 'name' => "Filtr $number", 'name_key' => "filtr $number", 'criteria' => '{"status":"draft"}', 'sort_order' => $number,
                'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        }
        $stranger = User::factory()->create();
        $other = $this->otherSave();
        $refused = null;
        $strangerLocked = null;
        $this->meanwhile('/^select .* from `users` where `users`.`id` = \? limit 1 for update$/', function () use ($other, $stranger, &$refused, &$strangerLocked) {
            $other->beginTransaction();
            try {
                $strangerLocked = $other->table('users')->where('id', $stranger->id)->lockForUpdate()->value('id') === $stranger->id;
                $other->table('users')->where('id', $this->user->id)->lockForUpdate()->value('id');
                $refused = false;
            } catch (QueryException $e) {
                $refused = $e->errorInfo[1] ?? $e->getCode();
            } finally {
                $other->rollBack();
            }
        });

        $this->library()->create($this->user, 'Třicátý', ['status' => 'approved'], null);

        $this->assertSame(1205, $refused, 'The other save of the owner waits for the lock until it gives up.');
        $this->assertTrue($strangerLocked, 'The saves of another user do not wait.');
        $this->assertSame(30, DocumentFilter::query()->where('user_id', $this->user->id)->count());
        try {
            $this->library()->create($this->user, 'Třicátý první', ['status' => 'approved'], null);
            $this->fail('The 31st filter must be refused.');
        } catch (ValidationException $e) {
            $this->assertSame(['name' => [__('dms.document_filters.errors.limit', ['max' => 30])]], $e->errors());
        }
        $this->assertSame(30, DocumentFilter::query()->where('user_id', $this->user->id)->count());
    }

    public function test_the_unique_index_of_the_name_answers_like_a_taken_name(): void
    {
        $this->meanwhile('/^select exists\(select \* from `document_filters` where `user_id` = \? and `name_key` = \?/', function () {
            DB::table('document_filters')->insert(['user_id' => $this->user->id, 'name' => 'Faktury', 'name_key' => 'faktury', 'criteria' => '{"status":"draft"}', 'sort_order' => 1,
                'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        });

        try {
            $this->library()->create($this->user, 'FAKTURY', ['status' => 'approved'], null);
            $this->fail('The duplicate key must be refused.');
        } catch (ValidationException $e) {
            $this->assertSame(['name' => [__('dms.document_filters.errors.name_taken')]], $e->errors());
        }
        $this->assertSame(0, DocumentFilter::query()->count(), 'The transaction of the refused save is rolled back.');
    }

    private function library(): DocumentFilterLibrary
    {
        return app(DocumentFilterLibrary::class);
    }

    /**
     * Another connection to the same test database, waiting at most a second for a lock.
     */
    private function otherSave(): Connection
    {
        config(['database.connections.'.self::OTHER => config('database.connections.'.config('database.default'))]);
        $other = DB::connection(self::OTHER);
        $this->assertSame(DB::connection()->getDatabaseName(), $other->getDatabaseName());
        $other->statement('SET SESSION innodb_lock_wait_timeout = 1');

        return $other;
    }

    /**
     * Runs the action once, right after the first query of the default connection that matches.
     */
    private function meanwhile(string $pattern, callable $action): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $pattern, $action) {
            if (! $done && $query->connectionName !== self::OTHER && preg_match($pattern, $query->sql) === 1) {
                $done = true;
                $action();
            }
        });
    }
}
