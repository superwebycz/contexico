<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\InboxItemStatus;
use App\Jobs\ArchiveCheckBatch;
use App\Jobs\ExtractFileText;
use App\Jobs\GenerateThumbnail;
use App\Jobs\Queues;
use App\Models\ArchiveCheckFinding;
use App\Models\ArchiveCheckRun;
use App\Models\AuditEvent;
use App\Models\User;
use App\Settings\Locales;
use App\System\ArchiveCheck;
use App\System\ArchiveCheckSettings;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsArchive;
use Tests\TestCase;

/**
 * Milestone 29, part C (T12, P-10, P-19): the archive check for administrators only. GET gives the running check with
 * its progress, the last finished one with its counts and one page of its errors and warnings with links to the
 * document or the incoming item, the stuck texts and the settings; never a storage key or a path. POST run starts a
 * full check in the background (202, 409 while one runs) and is audited with its kind only; the settings are read and
 * changed with validation (422) and every real change is audited once.
 */
class ArchiveCheckApiTest extends TestCase
{
    use BuildsArchive, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contexico.inbox.enabled' => false, 'contexico.thumbnails.enabled' => false]);
        $this->admin = User::factory()->admin()->create();
    }

    public function test_only_an_administrator_reaches_the_archive_check(): void
    {
        Queue::fake();
        $this->getJson('/api/admin/archive-check')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());

        foreach ([['GET', '/api/admin/archive-check'], ['POST', '/api/admin/archive-check/run'], ['GET', '/api/admin/archive-check/settings'], ['PUT', '/api/admin/archive-check/settings'], ['POST', '/api/admin/archive-check/thumbnails'], ['POST', '/api/admin/indexing/requeue-stuck']] as [$method, $uri]) {
            $this->json($method, $uri, ['enabled' => false])->assertForbidden();
        }

        $this->assertSame([0, 0, 0], [ArchiveCheckRun::query()->count(), DB::table('settings')->where('key', 'like', 'archive_check.%')->count(), AuditEvent::query()->count()]);
        Queue::assertNothingPushed();
        $this->actingAs(User::factory()->create(), 'web')->get('/system')->assertForbidden();
        $this->actingAs($this->admin, 'web')->get('/system')->assertOk()->assertSee('id="system-archive"', false)->assertSee("'/admin/archive-check?page='", false);
        $this->actingAs($this->admin, 'web')->get('/settings')->assertOk()->assertSee('id="setting-archive-check"', false)->assertSee("'/admin/archive-check/settings'", false);
    }

    public function test_before_any_check_the_state_is_empty_with_the_texts_and_the_settings(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/archive-check')->assertOk()
            ->assertJsonPath('data.running', null)->assertJsonPath('data.last', null)->assertJsonPath('data.unfinished', false)
            ->assertJsonPath('data.findings.data', [])->assertJsonPath('data.findings.meta', ['current_page' => 1, 'last_page' => 1, 'per_page' => 50, 'total' => 0])
            ->assertJsonPath('data.texts', ['attachments' => ['stuck' => 0, 'unprocessed' => 0], 'inbox_items' => ['stuck' => 0, 'unprocessed' => 0]])
            ->assertJsonPath('data.settings.enabled', true)->assertJsonPath('data.settings.time', '03:30')->assertJsonPath('data.settings.limit', ['setting' => 'auto', 'automatic_gb' => 2])
            ->assertJsonStructure(['data' => ['settings' => ['timezone', 'next_run_at']]]);
    }

    public function test_the_last_finished_check_lists_its_errors_and_warnings_page_by_page_with_links_and_no_key_or_path(): void
    {
        config(['contexico.thumbnails.enabled' => true]);
        $files = [];
        for ($i = 0; $i < 55; $i++) {
            $files[] = $this->attachment("missing $i", stored: false);
        }
        $thumbnail = $this->attachment('kept', ['thumbnail' => 'files/9.png', 'original_name' => 'scan.pdf']);
        $item = $this->inboxItem('item', ['status' => InboxItemStatus::Converted->value, 'original_name' => 'faktura.pdf']);
        $run = $this->runCheck(0);
        DB::table('archive_check_findings')->insert(['run_id' => $run->id, 'kind' => ArchiveCheck::INBOX_ORIGINAL, 'severity' => ArchiveCheckFinding::INFO, 'inbox_item_id' => $item, 'created_at' => Carbon::now()]);
        Sanctum::actingAs($this->admin);

        $first = $this->getJson('/api/admin/archive-check')->assertOk();
        $first->assertJsonPath('data.last.id', $run->id)->assertJsonPath('data.last.status', ArchiveCheckRun::DONE)->assertJsonPath('data.last.kinds.file_missing.error', 55)
            ->assertJsonPath('data.last.kinds.thumbnail_lost.warning', 1)->assertJsonPath('data.last.totals', ['error' => 55, 'warning' => 1, 'info' => 0])
            ->assertJsonPath('data.last.findings_stored', 56)->assertJsonPath('data.last.findings_total', 56)
            ->assertJsonPath('data.findings.meta', ['current_page' => 1, 'last_page' => 2, 'per_page' => 50, 'total' => 56]);
        $rows = $first->json('data.findings.data');
        $this->assertCount(50, $rows);
        $this->assertSame(['error'], array_values(array_unique(array_column($rows, 'severity'))), 'Errors first.');
        $this->assertContains($rows[0]['file_id'], $files);
        $this->assertSame([
            'id' => $rows[0]['id'], 'kind' => ArchiveCheck::FILE_MISSING, 'severity' => 'error', 'document_id' => $this->archiveDocument?->id, 'file_id' => $rows[0]['file_id'],
            'inbox_item_id' => null, 'name' => 'priloha.pdf', 'expected_size' => (int) DB::table('document_files')->where('id', $rows[0]['file_id'])->value('size'), 'actual_size' => null,
        ], $rows[0]);

        $second = $this->getJson('/api/admin/archive-check?page=2')->assertOk()->assertJsonPath('data.findings.meta.current_page', 2);
        $rows = $second->json('data.findings.data');
        $this->assertCount(6, $rows);
        $this->assertSame(['kind' => ArchiveCheck::THUMBNAIL_LOST, 'severity' => 'warning', 'document_id' => $this->archiveDocument?->id, 'file_id' => $thumbnail, 'name' => 'scan.pdf'], array_intersect_key($rows[5], array_flip(['kind', 'severity', 'document_id', 'file_id', 'name'])));
        $this->assertNotContains('info', array_column($rows, 'severity'), 'Information is counted, not listed.');

        foreach ([$first, $second] as $response) {
            $json = (string) $response->getContent();
            foreach ([...DB::table('document_files')->pluck('storage_key')->all(), ...DB::table('inbox_items')->pluck('storage_key')->all(), 'storage_key', 'archive_path', 'files/9.png', storage_path(), base_path()] as $secret) {
                $this->assertStringNotContainsString((string) $secret, $json);
            }
        }

        foreach (['0', '-1', 'x', '1001'] as $page) {
            $this->getJson('/api/admin/archive-check?page='.$page)->assertUnprocessable()->assertJsonValidationErrors('page');
        }
    }

    public function test_a_running_check_shows_its_progress_and_one_that_failed_after_the_last_is_unfinished(): void
    {
        Queue::fake();
        $done = $this->runCheck(0);
        $running = app(ArchiveCheck::class)->startInBackground(ArchiveCheckRun::LIGHT, 'schedule', 5 * ArchiveCheck::GB);
        $this->assertNotNull($running);
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/archive-check')->assertOk()
            ->assertJsonPath('data.running.id', $running->id)->assertJsonPath('data.running.status', ArchiveCheckRun::QUEUED)->assertJsonPath('data.running.phase', ArchiveCheckRun::PHASE_LIGHT)
            ->assertJsonPath('data.running.source', 'schedule')->assertJsonPath('data.running.hash_limit_bytes', 5 * ArchiveCheck::GB)
            ->assertJsonPath('data.last.id', $done->id)->assertJsonPath('data.unfinished', false);

        app(ArchiveCheck::class)->fail($running, 'interrupted');
        $this->getJson('/api/admin/archive-check')->assertOk()->assertJsonPath('data.running', null)->assertJsonPath('data.last.id', $done->id)->assertJsonPath('data.unfinished', true);
    }

    public function test_an_administrator_starts_a_full_check_in_the_background_once_and_only_its_kind_is_audited(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->admin);

        $run = $this->postJson('/api/admin/archive-check/run')->assertStatus(202)
            ->assertJsonPath('data.run.status', ArchiveCheckRun::QUEUED)->assertJsonPath('data.run.kind', ArchiveCheckRun::FULL)->assertJsonPath('data.run.source', 'admin')
            ->assertJsonPath('data.run.hash_limit_bytes', null)->json('data.run.id');
        $this->assertIsInt($run);
        $this->assertSame($this->admin->id, ArchiveCheckRun::query()->findOrFail($run)->requested_by);
        Queue::assertPushedOn(Queues::EXTRACTION, ArchiveCheckBatch::class, fn (ArchiveCheckBatch $job) => $job->runId === $run);

        $this->postJson('/api/admin/archive-check/run')->assertStatus(409)->assertJsonPath('code', 'already_running')->assertJsonPath('message', 'Kontrola archivu už běží. Počkejte, až doběhne.')->assertJsonPath('data.run.id', $run);
        Queue::assertPushed(ArchiveCheckBatch::class, 1);

        $event = AuditEvent::query()->where('event', AuditEventType::SystemArchiveCheckRequested->value)->sole();
        $this->assertSame([$this->admin->id, ['kind' => 'full']], [$event->actor_id, $event->context]);
        $this->assertStringContainsString('spuštění úplné kontroly archivu', (string) $this->getJson('/api/audit?event=system.')->assertOk()->json('data.0.sentence'));
        $this->assertSame(':actor – started a full archive check', trans('dms.audit.events.system.archive_check_requested', [], 'en'));
    }

    public function test_the_settings_are_read_and_changed_and_every_real_change_is_audited_once(): void
    {
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/archive-check/settings')->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.time', '03:30')->assertJsonPath('data.limit.setting', 'auto');

        $this->putJson('/api/admin/archive-check/settings', ['enabled' => false, 'time' => '04:15', 'limit_gb' => 3])->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.time', '04:15')->assertJsonPath('data.limit.setting', 3)->assertJsonPath('data.next_run_at', null);
        $this->putJson('/api/admin/archive-check/settings', ['enabled' => false, 'time' => '04:15', 'limit_gb' => 3])->assertOk();
        $this->putJson('/api/admin/archive-check/settings', [])->assertOk()->assertJsonPath('data.time', '04:15');

        $audited = fn () => AuditEvent::query()->where('event', AuditEventType::SettingsUpdated->value)->orderBy('id')->get()->map(fn (AuditEvent $event) => $event->context)->all();
        $this->assertSame([
            ['key' => ArchiveCheckSettings::ENABLED, 'previous' => true, 'value' => false],
            ['key' => ArchiveCheckSettings::TIME, 'previous' => '03:30', 'value' => '04:15'],
            ['key' => ArchiveCheckSettings::LIMIT_GB, 'previous' => 'auto', 'value' => 3],
        ], $audited());
        $sentences = $this->getJson('/api/audit?event=settings.')->assertOk()->json('data');
        $this->assertIsArray($sentences);
        $this->assertStringContainsString('archive_check.time z „03:30“ na „04:15“', implode('|', array_column($sentences, 'sentence')));

        $this->putJson('/api/admin/archive-check/settings', ['enabled' => true, 'time' => '03:30', 'limit_gb' => 'auto'])->assertOk()->assertJsonPath('data.limit.setting', 'auto');
        $this->assertSame(0, DB::table('settings')->where('key', 'like', 'archive_check.%')->count());
        $this->assertCount(6, $audited());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusedSettings(): array
    {
        return [
            'time without a leading zero' => [['time' => '4:15'], 'time'],
            'hour 24' => [['time' => '24:00'], 'time'],
            'minute 60' => [['time' => '04:60'], 'time'],
            'time with seconds' => [['time' => '04:15:00'], 'time'],
            'time as a number' => [['time' => 415], 'time'],
            'time null' => [['time' => null], 'time'],
            'amount as a string' => [['limit_gb' => '3'], 'limit_gb'],
            'fractional amount' => [['limit_gb' => 2.5], 'limit_gb'],
            'amount null' => [['limit_gb' => null], 'limit_gb'],
            'amount zero' => [['limit_gb' => 0], 'limit_gb'],
            'amount over 1000' => [['limit_gb' => 1001], 'limit_gb'],
            'another word' => [['limit_gb' => 'automatic'], 'limit_gb'],
            'amount true' => [['limit_gb' => true], 'limit_gb'],
            'enabled as a word' => [['enabled' => 'yes'], 'enabled'],
            'enabled as a number' => [['enabled' => 1], 'enabled'],
            'enabled null' => [['enabled' => null], 'enabled'],
            'one bad value refuses the good ones' => [['enabled' => false, 'time' => '04:15', 'limit_gb' => 0], 'limit_gb'],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('refusedSettings')]
    public function test_a_value_out_of_range_is_refused_and_changes_nothing(array $body, string $field): void
    {
        Sanctum::actingAs($this->admin);

        $this->putJson('/api/admin/archive-check/settings', $body)->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertSame(0, DB::table('settings')->where('key', 'like', 'archive_check.%')->count());
        $this->assertSame(0, AuditEvent::query()->count());
        $this->assertSame(['enabled' => true, 'time' => '03:30', 'limit' => 'auto'], app(ArchiveCheckSettings::class)->values());
    }

    public function test_the_refusals_are_explained_in_the_language_of_the_user(): void
    {
        Sanctum::actingAs($this->admin);

        $this->putJson('/api/admin/archive-check/settings', ['time' => '4:15', 'limit_gb' => 0])->assertUnprocessable()
            ->assertJsonPath('errors.time.0', 'Zadejte čas ve tvaru HH:MM (00:00 až 23:59).')
            ->assertJsonPath('errors.limit_gb.0', 'Zvolte Automaticky nebo celé číslo od 1 do 1000 (GB).');
    }

    public function test_an_emptied_field_is_refused_with_the_same_explanation_in_both_languages(): void
    {
        Sanctum::actingAs($this->admin);

        foreach (['', null] as $empty) {
            $this->putJson('/api/admin/archive-check/settings', ['time' => $empty, 'limit_gb' => $empty])->assertUnprocessable()
                ->assertJsonPath('errors.time.0', 'Zadejte čas ve tvaru HH:MM (00:00 až 23:59).')
                ->assertJsonPath('errors.limit_gb.0', 'Zvolte Automaticky nebo celé číslo od 1 do 1000 (GB).');
        }

        $this->withCredentials()->withUnencryptedCookie(Locales::COOKIE, 'en');
        $this->putJson('/api/admin/archive-check/settings', ['time' => '', 'limit_gb' => ''])->assertUnprocessable()
            ->assertJsonPath('errors.time.0', 'Enter the time as HH:MM (00:00 to 23:59).')
            ->assertJsonPath('errors.limit_gb.0', 'Choose Automatic or a whole number from 1 to 1000 (GB).');

        $this->assertSame(['enabled' => true, 'time' => '03:30', 'limit' => 'auto'], app(ArchiveCheckSettings::class)->values());
    }

    /**
     * @return list<string> the queued thumbnails as kind:id in the order they were queued
     */
    private function queuedThumbnails(QueueFake $queue): array
    {
        return array_values($queue->pushed(GenerateThumbnail::class)->map(fn (GenerateThumbnail $job) => $job->kind.':'.$job->id)->all());
    }

    private function waitingJob(string $class, int $availableIn = 0): void
    {
        DB::table('jobs')->insert(['queue' => Queues::EXTRACTION, 'payload' => (string) json_encode(['displayName' => $class]), 'attempts' => 0, 'reserved_at' => null, 'available_at' => time() + $availableIn, 'created_at' => time()]);
    }

    public function test_missing_thumbnails_are_queued_on_the_attachment_queue_by_id_with_a_cap_and_only_the_count_is_audited(): void
    {
        config(['contexico.thumbnails.enabled' => true, 'contexico.extraction.retry_failed_limit' => 3]);
        $queue = Queue::fake();
        Storage::disk('thumbnails')->put('files/kept.png', 'png');
        $none = $this->attachment('none', ['mime_type' => 'application/pdf']);
        $kept = $this->attachment('kept', ['mime_type' => 'image/png', 'thumbnail' => 'files/kept.png']);
        $lost = $this->attachment('lost', ['mime_type' => 'image/jpeg', 'thumbnail' => 'files/lost.png']);
        $this->attachment('removed', ['mime_type' => 'application/pdf', 'removed_at' => Carbon::now()]);
        $this->attachment('text', ['mime_type' => 'text/plain']);
        $second = $this->attachment('second', ['mime_type' => 'application/pdf']);
        $item = $this->inboxItem('item', ['mime_type' => 'application/pdf']);
        $this->inboxItem('filed', ['mime_type' => 'application/pdf', 'status' => InboxItemStatus::Converted->value]);
        $this->inboxItem(null, ['mime_type' => 'application/pdf']);
        $discarded = $this->inboxItem('discarded', ['mime_type' => 'image/png', 'status' => InboxItemStatus::Discarded->value, 'thumbnail' => 'inbox/lost.png']);
        foreach ([new GenerateThumbnail(GenerateThumbnail::FILE, $none), new GenerateThumbnail(GenerateThumbnail::FILE, $kept)] as $job) {
            $this->assertTrue(Cache::lock(UniqueLock::getKey($job), 86400)->get(), 'A lock left by a job that disappeared from the queue by hand.');
        }
        Sanctum::actingAs($this->admin);

        $first = $this->postJson('/api/admin/archive-check/thumbnails')->assertStatus(202)->assertExactJson(['data' => ['queued' => 3, 'remaining' => 2]]);

        $this->assertSame(['file:'.$none, 'file:'.$lost, 'file:'.$second], $this->queuedThumbnails($queue), 'Attachments by id: no thumbnail, or a lost image; the lock of a queued job was released right before.');
        $queue->assertPushedOn(Queues::EXTRACTION, GenerateThumbnail::class, fn (GenerateThumbnail $job) => $job->id === $none);
        $this->assertFalse(Cache::lock(UniqueLock::getKey(new GenerateThumbnail(GenerateThumbnail::FILE, $kept)))->get(), 'The lock of a thumbnail that is not repaired stays.');
        $event = AuditEvent::query()->where('event', AuditEventType::SystemArchiveThumbnailsRequested->value)->sole();
        $this->assertSame([$this->admin->id, 'system', ['count' => 3]], [$event->actor_id, $event->subject_type, $event->context]);
        $this->assertStringContainsString('zařazení chybějících náhledů (3)', (string) $this->getJson('/api/audit?event=system.archive_thumbnails_requested')->assertOk()->json('data.0.sentence'));
        $this->assertSame(':actor – queued missing thumbnails (:count)', trans('dms.audit.events.system.archive_thumbnails_requested', [], 'en'));
        foreach ([(string) $first->getContent(), (string) json_encode($event->context)] as $json) {
            foreach ([...DB::table('document_files')->pluck('storage_key')->all(), ...DB::table('inbox_items')->whereNotNull('storage_key')->pluck('storage_key')->all(), 'storage_key', 'files/', 'inbox/', storage_path(), base_path()] as $secret) {
                $this->assertStringNotContainsString((string) $secret, $json);
            }
        }

        foreach ([$none, $lost, $second] as $file) {
            Storage::disk('thumbnails')->put("files/$file.png", 'png');
            DB::table('document_files')->where('id', $file)->update(['thumbnail' => "files/$file.png"]);
        }
        $this->postJson('/api/admin/archive-check/thumbnails')->assertStatus(202)->assertExactJson(['data' => ['queued' => 2, 'remaining' => 0]]);
        $this->assertSame(['inbox:'.$item, 'inbox:'.$discarded], array_slice($this->queuedThumbnails($queue), 3), 'Once the first ones are rendered, the next click takes the next ones: incoming items not filed yet.');
    }

    public function test_missing_thumbnails_wait_until_no_attachment_job_waits_and_are_refused_while_thumbnails_are_off(): void
    {
        $queue = Queue::fake();
        $file = $this->attachment('none', ['mime_type' => 'application/pdf']);
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/archive-check/thumbnails')->assertStatus(409)->assertExactJson(['message' => 'Náhledy jsou vypnuté (THUMBNAILS_ENABLED=false), nic se nezařadilo.', 'code' => 'thumbnails_off']);

        config(['contexico.thumbnails.enabled' => true]);
        $this->waitingJob(ExtractFileText::class);
        $this->waitingJob(ArchiveCheckBatch::class);
        $this->postJson('/api/admin/archive-check/thumbnails')->assertStatus(409)->assertJsonPath('code', 'queue_busy')
            ->assertJsonPath('message', 'Ve frontě příloh čekají úlohy. Počkejte, až fronta příloh doběhne, a klikněte znovu.');
        $queue->assertNothingPushed();
        $this->assertSame(0, AuditEvent::query()->count(), 'A refusal is not audited.');

        DB::table('jobs')->delete();
        $this->waitingJob(ArchiveCheckBatch::class, 60);
        $this->waitingJob(ArchiveCheckBatch::class);
        $this->postJson('/api/admin/archive-check/thumbnails')->assertStatus(202)->assertExactJson(['data' => ['queued' => 1, 'remaining' => 0]]);
        $this->assertSame(['file:'.$file], $this->queuedThumbnails($queue), 'Waiting batches of the archive check are no attachment jobs, not even two after a crash.');

        $this->actingAs($this->admin, 'web')->get('/system')->assertOk()->assertSee('id="archive-thumbnails"', false)->assertSee('Doplnit chybějící náhledy')
            ->assertSee("await dms.confirm(at.thumbnailsConfirm, 'warning')", false)->assertSee("'/admin/archive-check/thumbnails'", false);
    }

    public function test_on_the_database_cache_a_thumbnail_lock_left_by_a_cleared_queue_is_released_by_its_prefixed_key_and_the_job_reaches_the_queue(): void
    {
        config(['cache.default' => 'database', 'queue.default' => 'database', 'contexico.thumbnails.enabled' => true]);
        $this->app->forgetInstance('cache.store');
        Storage::disk('thumbnails')->put('files/kept.png', 'png');
        $none = $this->attachment('none', ['mime_type' => 'application/pdf']);
        $kept = $this->attachment('kept', ['mime_type' => 'image/png', 'thumbnail' => 'files/kept.png']);
        GenerateThumbnail::dispatch(GenerateThumbnail::FILE, $none);
        GenerateThumbnail::dispatch(GenerateThumbnail::FILE, $kept);
        DB::table('jobs')->delete();
        $prefix = (string) config('cache.prefix').'laravel_unique_job:App\Jobs\GenerateThumbnail:file:';
        $owners = DB::table('cache_locks')->pluck('owner', 'key')->all();
        $this->assertEqualsCanonicalizing([$prefix.$none, $prefix.$kept], array_keys($owners), 'The locks stay with the prefix of the cache after the queue was cleared by hand.');
        GenerateThumbnail::dispatch(GenerateThumbnail::FILE, $none);
        $this->assertSame(0, DB::table('jobs')->count(), 'A new dispatch is dropped silently while the lock hangs.');
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/archive-check/thumbnails')->assertStatus(202)->assertExactJson(['data' => ['queued' => 1, 'remaining' => 0]]);

        $queued = DB::table('jobs')->pluck('payload')->map(fn (string $payload) => unserialize(json_decode($payload, true)['data']['command']))->all();
        $this->assertCount(1, $queued, 'The repaired job reaches the attachment queue.');
        $this->assertInstanceOf(GenerateThumbnail::class, $queued[0]);
        $this->assertSame([GenerateThumbnail::FILE, $none], [$queued[0]->kind, $queued[0]->id]);
        $this->assertSame(Queues::EXTRACTION, DB::table('jobs')->value('queue'));
        $after = DB::table('cache_locks')->pluck('owner', 'key')->all();
        $this->assertSame($owners[$prefix.$kept], $after[$prefix.$kept], 'The lock of a thumbnail that is not repaired is left alone.');
        $this->assertNotSame($owners[$prefix.$none], $after[$prefix.$none], 'The queued job holds a new lock.');
    }
}
