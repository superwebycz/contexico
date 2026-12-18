<?php

namespace Tests\Feature;

use App\Enums\AuditEventType;
use App\Enums\InboxItemStatus;
use App\Enums\ModuleStatus;
use App\Jobs\Queues;
use App\Models\ArchiveCheckRun;
use App\Models\AuditEvent;
use App\Models\Module;
use App\Models\User;
use App\System\QueueHealth;
use App\System\StartupServices;
use App\System\SystemStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class SystemStatusTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
    }

    private function failedJob(string $job = 'App\\Jobs\\ExtractFileText', string $exception = "RuntimeException: Cannot read /srv/contexico/storage/app/secret.pdf in /var/www/app/Extraction/ToolExtractor.php:88\nStack trace:\n#0 /var/www/vendor/x.php(12)"): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => (string) json_encode(['uuid' => (string) Str::uuid(), 'displayName' => $job, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => ['commandName' => $job, 'command' => 'O:8:"stdClass":1:{s:6:"secret";s:9:"tajemstvi";}']]),
            'exception' => $exception, 'failed_at' => now(),
        ]);
    }

    public function test_only_an_admin_sees_the_status_and_wrong_methods_are_refused(): void
    {
        $this->getJson('/api/admin/system-status')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/system-status')->assertForbidden();
        $this->postJson('/api/admin/system-status/retry-failed')->assertForbidden();
        $this->actingAs(User::factory()->create(), 'web')->get('/system')->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->putJson('/api/admin/system-status')->assertStatus(405);
        $this->getJson('/api/admin/system-status/retry-failed')->assertStatus(405);
        $this->getJson('/api/admin/system-status')->assertOk()->assertJsonStructure(['data' => ['version', 'checks', 'heartbeat' => ['scheduler', 'queue'], 'queues' => ['default' => ['waiting', 'running', 'oldest_wait_seconds'], 'extraction' => ['waiting', 'running', 'oldest_wait_seconds', 'last_started_at']], 'counts', 'last_inbox_scan', 'last_module_scan', 'failed_jobs']]);
        $this->actingAs($this->admin, 'web')->get('/system')->assertOk()->assertSee("'/admin/system-status'", false)->assertSee('id="nav-system"', false);
    }

    public function test_counts_match_the_data(): void
    {
        $document = $this->makeDocument($this->admin);
        $this->makeDocument($this->admin);
        DB::table('document_files')->insert([
            ['document_id' => $document->id, 'original_name' => 'a.pdf', 'storage_key' => 'a', 'mime_type' => 'application/pdf', 'size' => 1, 'sha256' => str_repeat('a', 64), 'uploaded_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now(), 'removed_at' => null],
            ['document_id' => $document->id, 'original_name' => 'b.pdf', 'storage_key' => 'b', 'mime_type' => 'application/pdf', 'size' => 1, 'sha256' => str_repeat('b', 64), 'uploaded_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now(), 'removed_at' => now()],
        ]);
        $this->failedJob();
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
        (new Module)->forceFill(['slug' => 'aktivni', 'name' => 'Aktivní', 'status' => ModuleStatus::Active, 'manifest' => []])->save();
        (new Module)->forceFill(['slug' => 'neaktivni', 'name' => 'Neaktivní', 'status' => ModuleStatus::Inactive, 'manifest' => []])->save();
        DB::table('inbox_items')->insert(['original_name' => 'x.pdf', 'source_name' => 'x.pdf', 'source_fingerprint' => str_repeat('f', 64), 'status' => InboxItemStatus::New->value, 'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/system-status')->assertOk()->assertJsonPath('data.counts', [
            'documents' => 2, 'files' => 1, 'queued_jobs' => 1, 'failed_jobs' => 1, 'inbox_new' => 1, 'active_modules' => 1,
        ])->assertJsonPath('data.version', config('contexico.version'));
    }

    public function test_failed_jobs_show_type_time_and_a_short_code_without_payload_paths_or_secrets(): void
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32)), 'database.connections.mariadb.password' => 'db-secret-value']);
        $this->failedJob('App\\Jobs\\<script>alert(1)</script>', '<img src=x onerror=alert(1)>: boom /srv/x');
        for ($i = 0; $i < 21; $i++) {
            $this->failedJob();
        }
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/admin/system-status')->assertOk();
        $jobs = $response->json('data.failed_jobs');

        $this->assertCount(SystemStatus::FAILED_LIST, $jobs);
        $this->assertSame(['id', 'job', 'failed_at', 'error'], array_keys($jobs[0]));
        $this->assertSame(['ExtractFileText', 'RuntimeException'], [$jobs[0]['job'], $jobs[0]['error']]);
        $content = (string) $response->getContent();
        foreach (['/srv/', '/var/www', 'Stack trace', 'tajemstvi', 'secret.pdf', 'db-secret-value', base64_encode(str_repeat('k', 32)), '<script>', 'onerror'] as $needle) {
            $this->assertStringNotContainsString($needle, $content);
        }

        DB::table('failed_jobs')->where('id', '>', DB::table('failed_jobs')->min('id'))->delete();
        $only = $this->getJson('/api/admin/system-status')->json('data.failed_jobs.0');
        $this->assertSame(['script', 'imgsrcxonerroralert1'], [$only['job'], $only['error']], 'Markup is reduced to plain characters.');
    }

    public function test_retrying_puts_failed_jobs_back_on_the_queue_with_a_limit_and_an_audit_record(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->failedJob();
        }
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/system-status/retry-failed')->assertOk()->assertJsonPath('data.retried', 3)->assertJsonPath('data.limit', 500);

        $this->assertSame([0, 3], [DB::table('failed_jobs')->count(), DB::table('jobs')->count()]);
        $event = AuditEvent::query()->where('event', AuditEventType::SystemFailedJobsRetried->value)->sole();
        $this->assertSame([$this->admin->id, ['count' => 3]], [$event->actor_id, $event->context]);
        $rows = $this->getJson('/api/audit?event=system.')->assertOk()->json('data');
        $this->assertStringContainsString('3 neúspěšných úloh', $rows[0]['sentence']);

        $this->postJson('/api/admin/system-status/retry-failed')->assertOk()->assertJsonPath('data.retried', 0);
    }

    public function test_at_most_the_limit_is_retried_at_once(): void
    {
        $rows = [];
        for ($i = 0; $i < SystemStatus::RETRY_LIMIT + 2; $i++) {
            $rows[] = ['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => (string) json_encode(['displayName' => 'App\\Jobs\\X', 'job' => 'x', 'data' => []]), 'exception' => 'E', 'failed_at' => now()];
        }
        DB::table('failed_jobs')->insert($rows);
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/system-status/retry-failed')->assertOk()->assertJsonPath('data.retried', SystemStatus::RETRY_LIMIT);
        $this->assertSame(2, DB::table('failed_jobs')->count());
    }

    public function test_heartbeat_and_last_scans_are_reported(): void
    {
        $this->travelTo(now()->startOfMinute());
        Queue::fake();
        $this->artisan('contexico:heartbeat');
        Sanctum::actingAs($this->admin);

        $data = $this->getJson('/api/admin/system-status')->assertOk()->json('data');

        $this->assertSame(['ok', 'error'], [$data['heartbeat']['scheduler']['status'], $data['heartbeat']['queue']['status']]);
        $this->assertNull($data['last_inbox_scan']);
        $checks = array_column($data['checks'], null, 'key');
        $check = $checks['heartbeat_queue'] ?? null;
        $this->assertIsArray($check);
        $this->assertSame('error', $check['status']);
        $this->assertNotNull($check['advice']);
        $this->assertArrayNotHasKey('caches', $checks, 'Terminal-only checks are left out.');
    }

    public function test_the_queues_are_shown_one_by_one_and_the_counts_stay_as_they_were(): void
    {
        $this->travelTo(now()->startOfSecond());
        $now = now()->getTimestamp();
        $retryAfter = (int) config('queue.connections.database.retry_after');
        DB::table('jobs')->insert([
            ['queue' => Queues::DEFAULT, 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now - 40, 'created_at' => $now - 40],
            ['queue' => Queues::EXTRACTION, 'payload' => '{}', 'attempts' => 1, 'reserved_at' => $now - 30, 'available_at' => $now - 90, 'created_at' => $now - 90],
            ['queue' => Queues::EXTRACTION, 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now - 240, 'created_at' => $now - 240],
            ['queue' => Queues::EXTRACTION, 'payload' => '{}', 'attempts' => 1, 'reserved_at' => $now - $retryAfter - 60, 'available_at' => $now - 900, 'created_at' => $now - 900],
            ['queue' => 'custom', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now, 'created_at' => $now],
        ]);
        app(QueueHealth::class)->recordStart();
        Sanctum::actingAs($this->admin);

        $data = $this->getJson('/api/admin/system-status')->assertOk()->json('data');

        $this->assertSame([
            'default' => ['waiting' => 1, 'running' => 0, 'oldest_wait_seconds' => 40],
            'extraction' => ['waiting' => 2, 'running' => 1, 'oldest_wait_seconds' => 240, 'last_started_at' => now()->toIso8601String()],
        ], $data['queues'], 'The reservation of a crashed worker waits again.');
        $this->assertSame(5, $data['counts']['queued_jobs'], 'counts stay: every job of every queue.');
        $this->assertSame(['documents', 'files', 'queued_jobs', 'failed_jobs', 'inbox_new', 'active_modules'], array_keys($data['counts']));
        $this->assertSame(['area' => 'runtime', 'key' => 'queue_extraction', 'status' => 'ok', 'message' => 'Fronta příloh se zpracovává, nebo je prázdná.', 'advice' => null], collect((array) $data['checks'])->firstWhere('key', 'queue_extraction'));
    }

    public function test_a_stuck_attachment_queue_shows_as_a_warning_with_advice_in_both_languages(): void
    {
        DB::table('jobs')->insert(['queue' => Queues::EXTRACTION, 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => time() - 11 * 60, 'created_at' => time() - 11 * 60]);
        Sanctum::actingAs($this->admin);
        $check = fn () => collect((array) $this->getJson('/api/admin/system-status')->assertOk()->json('data.checks'))->firstWhere('key', 'queue_extraction');

        $this->assertSame(['area' => 'runtime', 'key' => 'queue_extraction', 'status' => 'warning', 'message' => 'Fronta příloh stojí: 1 úloha čeká déle než 10 minut a žádná nezačala.', 'advice' => 'Běží worker pro přílohy? Vestavěné služby: po aktualizaci na 0.28 restartujte dohled (contexico:services). systemd nebo supervisor: přidejte workery pro přílohy podle příručky (Aktualizace na 0.28).'], $check());

        $this->admin->forceFill(['locale' => 'en'])->save();
        $this->assertSame(['status' => 'warning', 'message' => 'The attachment queue is stuck: 1 job has been waiting for more than 10 minutes and none has started.'], array_intersect_key((array) $check(), ['status' => true, 'message' => true]));
    }

    public function test_an_outdated_running_supervisor_shows_as_a_warning_with_advice(): void
    {
        Sanctum::actingAs($this->admin);
        $check = fn () => collect((array) $this->getJson('/api/admin/system-status')->assertOk()->json('data.checks'))->firstWhere('key', 'supervisor_generation');

        $this->assertSame(['area' => 'runtime', 'key' => 'supervisor_generation', 'status' => 'ok', 'message' => 'Dohled služeb je aktuální, nebo neběží.', 'advice' => null], $check());

        file_put_contents(StartupServices::statusFile(), (string) json_encode(['heartbeat' => time(), 'services' => []]));
        $this->assertSame(['area' => 'runtime', 'key' => 'supervisor_generation', 'status' => 'warning', 'message' => 'Dohled služeb běží se starší verzí, která nezná nové volby fronty.', 'advice' => 'Restartujte ho (příručka, Aktualizace na 0.28).'], $check());
    }

    public function test_the_snapshot_has_the_summary_of_the_archive_check_without_findings(): void
    {
        $this->freezeSecond();
        Sanctum::actingAs($this->admin);
        $this->assertSame(['status' => 'ok', 'last_finished_at' => null, 'errors' => 0, 'warnings' => 0], $this->getJson('/api/admin/system-status')->assertOk()->json('data.archive'));

        $run = new ArchiveCheckRun;
        $run->forceFill(['kind' => 'full', 'source' => 'terminal', 'status' => ArchiveCheckRun::DONE, 'phase' => 'done', 'started_at' => now(), 'finished_at' => now(),
            'counts' => ['kinds' => ['file_missing' => ['error' => 1], 'orphan_files' => ['warning' => 3], 'thumbnail_none' => ['info' => 2]], 'orphan_bytes' => 10, 'skipped' => []]])->save();
        $data = $this->getJson('/api/admin/system-status')->assertOk()->json('data');

        $this->assertSame(['status' => 'error', 'last_finished_at' => now()->toIso8601String(), 'errors' => 1, 'warnings' => 3], $data['archive']);
        $this->assertSame(['documents', 'files', 'queued_jobs', 'failed_jobs', 'inbox_new', 'active_modules'], array_keys($data['counts']), 'The summary is outside counts.');
        $this->assertSame(['area' => 'archive', 'key' => 'archive_check', 'status' => 'error'], array_intersect_key((array) collect((array) $data['checks'])->last(), ['area' => true, 'key' => true, 'status' => true]));
        $this->actingAs($this->admin, 'web')->get('/system')->assertOk();
    }
}
