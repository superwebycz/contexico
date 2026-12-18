<?php

namespace Tests\Feature;

use App\Enums\DeliveryStatus;
use App\Enums\ModuleStatus;
use App\Models\Department;
use App\Models\Module;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Webhooks\AddressGuard;
use App\Webhooks\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

/**
 * Deliveries over a real socket to a local PHP server (no Http::fake): the transport options, the signature,
 * retries and the SSRF guard are checked on the connection that is actually made.
 */
class WebhookTransportTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private const SECRET = 'whsec_skutecny-prenos';

    /**
     * Never resolvable in real DNS (RFC 6761), so a request arriving under this name proves the pinned address.
     */
    private const HOST = 'hook.contexico.invalid';

    private string $directory;

    private int $port;

    /**
     * @var resource
     */
    private $server;

    /**
     * @var list<string>
     */
    private array $resolved = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['contexico.modules.enabled' => true, 'contexico.modules.webhook_backoff_seconds' => [60, 300]]);
        $this->directory = sys_get_temp_dir().'/contexico-receiver-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->directory);
        File::put($this->directory.'/status', '204');
        File::put($this->directory.'/router.php', '<?php
            file_put_contents(__DIR__."/requests.jsonl", json_encode([
                "host" => $_SERVER["HTTP_HOST"] ?? "",
                "event" => $_SERVER["HTTP_X_CONTEXICO_EVENT"] ?? "",
                "signature" => $_SERVER["HTTP_X_CONTEXICO_SIGNATURE"] ?? "",
                "body" => file_get_contents("php://input"),
            ])."\n", FILE_APPEND);
            http_response_code((int) file_get_contents(__DIR__."/status"));
            if (is_file(__DIR__."/large")) { echo str_repeat("x", 200000); }');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$this->port, $this->directory.'/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertIsResource($server);
        $this->server = $server;

        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $this->port) === false; $i++) {
            usleep(100_000);
        }

        $this->app->instance(AddressGuard::class, new AddressGuard(function (string $host): array {
            $this->resolved[] = $host;

            return $host === self::HOST ? ['127.0.0.1'] : [];
        }));
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        File::deleteDirectory($this->directory);
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return list<array{host: string, event: string, signature: string, body: string}>
     */
    private function requests(): array
    {
        $file = $this->directory.'/requests.jsonl';

        return is_file($file) ? array_values(array_map(fn (string $line) => json_decode($line, true), array_filter(explode("\n", (string) file_get_contents($file))))) : [];
    }

    private function subscribe(string $url): void
    {
        (new Module)->forceFill(['slug' => 'prijemce', 'name' => 'Příjemce', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['documents:read'], 'granted_events' => ['document.created'], 'webhook_url' => $url, 'webhook_secret' => self::SECRET])->save();
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/documents', $this->documentPayload($this->makeType(), Department::factory()->create()))->assertCreated();
    }

    public function test_a_real_receiver_gets_a_signed_delivery_over_the_pinned_address(): void
    {
        config(['contexico.modules.allow_private_network' => true]);
        $this->subscribe('http://'.self::HOST.':'.$this->port.'/hook');

        $this->assertSame(1, app(WebhookDispatcher::class)->dispatchDue());

        $delivery = WebhookDelivery::query()->sole();
        $this->assertSame([DeliveryStatus::Delivered, 204, null], [$delivery->status, $delivery->last_status_code, $delivery->last_error]);
        $this->assertSame([self::HOST], $this->resolved, 'Resolved once, by the guard; the connection did not resolve again.');
        $requests = $this->requests();
        $this->assertCount(1, $requests);
        $this->assertSame([self::HOST.':'.$this->port, 'document.created'], [$requests[0]['host'], $requests[0]['event']], 'The name stays in the Host header while the socket goes to the checked address.');
        $this->assertSame(1, preg_match('/^t=(\d+),v1=[0-9a-f]{64}$/', $requests[0]['signature'], $match));
        $this->assertSame(WebhookDispatcher::signature(self::SECRET, (int) ($match[1] ?? 0), $requests[0]['body']), $requests[0]['signature']);
        $this->assertSame($delivery->event->uid, json_decode($requests[0]['body'], true)['id']);
    }

    public function test_a_failing_receiver_is_retried_with_backoff_and_then_delivered(): void
    {
        config(['contexico.modules.allow_private_network' => true]);
        File::put($this->directory.'/status', '500');
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        $this->subscribe('http://'.self::HOST.':'.$this->port.'/hook');
        $dispatcher = app(WebhookDispatcher::class);

        $dispatcher->dispatchDue();
        $delivery = WebhookDelivery::query()->sole();
        $this->assertSame([DeliveryStatus::Pending, 1, 500, 'non_2xx'], [$delivery->status, $delivery->attempts, $delivery->last_status_code, $delivery->last_error]);
        $this->assertSame(Carbon::now()->addSeconds(60)->toIso8601String(), $delivery->next_attempt_at?->toIso8601String());
        $this->assertSame(0, $dispatcher->dispatchDue(), 'Nothing is sent before the backoff elapses.');
        $this->assertCount(1, $this->requests());

        File::put($this->directory.'/status', '204');
        Carbon::setTestNow(Carbon::now()->addSeconds(60));
        $dispatcher->dispatchDue();

        $delivery->refresh();
        $this->assertSame([DeliveryStatus::Delivered, 2, 204, null], [$delivery->status, $delivery->attempts, $delivery->last_status_code, $delivery->last_error]);
        $requests = $this->requests();
        $this->assertCount(2, $requests);
        $this->assertSame(json_decode($requests[0]['body'], true)['id'], json_decode($requests[1]['body'], true)['id'], 'The retry carries the same event id (at least once).');
    }

    public function test_a_private_target_is_refused_before_any_connection(): void
    {
        config(['contexico.modules.allow_private_network' => false]);
        $this->subscribe('http://'.self::HOST.':'.$this->port.'/hook');

        app(WebhookDispatcher::class)->dispatchDue();

        $delivery = WebhookDelivery::query()->sole();
        $this->assertSame([DeliveryStatus::Pending, null, 'blocked_address'], [$delivery->status, $delivery->last_status_code, $delivery->last_error]);
        $this->assertSame([self::HOST], $this->resolved);
        $this->assertSame([], $this->requests(), 'The listening receiver got nothing.');
    }

    public function test_a_name_the_guard_cannot_resolve_is_never_connected(): void
    {
        config(['contexico.modules.allow_private_network' => true]);
        $this->subscribe('http://other.contexico.invalid:'.$this->port.'/hook');

        app(WebhookDispatcher::class)->dispatchDue();

        $this->assertSame('connect_failed', WebhookDelivery::query()->sole()->last_error);
        $this->assertSame([], $this->requests());
    }

    public function test_an_oversized_answer_is_cut_off_and_not_counted_as_delivered(): void
    {
        config(['contexico.modules.allow_private_network' => true]);
        File::put($this->directory.'/large', '1');
        File::put($this->directory.'/status', '200');
        $this->subscribe('http://'.self::HOST.':'.$this->port.'/hook');

        app(WebhookDispatcher::class)->dispatchDue();

        $delivery = WebhookDelivery::query()->sole();
        $this->assertSame([DeliveryStatus::Pending, 'response_too_large'], [$delivery->status, $delivery->last_error], 'A 200 answer with a body over 64 KB is aborted and retried later.');
        $this->assertCount(1, $this->requests());
    }
}
