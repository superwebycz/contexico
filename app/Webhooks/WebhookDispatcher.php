<?php

namespace App\Webhooks;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Enums\DeliveryStatus;
use App\Enums\ModuleStatus;
use App\Models\WebhookDelivery;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * One of the outbound paths listed in P-22: signed POSTs of catalogue events to the approved webhook URL of a
 * module. At least once, no ordering; redirects are not followed and the body of the answer
 * is never read. The address is checked on every attempt and the connection pinned to the checked IP.
 */
class WebhookDispatcher
{
    private const MAX_RESPONSE_BYTES = 65536;

    public const LOCK = 'contexico:webhooks-dispatch';

    public const BATCH = 50;

    public function __construct(private readonly AddressGuard $guard, private readonly AuditLog $audit) {}

    public function dispatchDue(): int
    {
        $lock = Cache::lock(self::LOCK, 600);

        if (! $lock->get()) {
            return 0;
        }

        try {
            $sent = 0;
            $due = WebhookDelivery::query()->with(['module', 'event'])->where('status', DeliveryStatus::Pending->value)
                ->where('next_attempt_at', '<=', Carbon::now())->orderBy('next_attempt_at')->orderBy('id')->limit(self::BATCH)->get();

            foreach ($due as $delivery) {
                $this->attempt($delivery);
                $sent++;
            }

            return $sent;
        } finally {
            $lock->release();
        }
    }

    public function attempt(WebhookDelivery $delivery): void
    {
        $module = $delivery->module;

        if (! in_array($module->status, [ModuleStatus::Active, ModuleStatus::NeedsReview, ModuleStatus::Missing], true) || $module->webhook_url === null || $module->webhook_secret === null) {
            $delivery->forceFill(['status' => DeliveryStatus::Cancelled, 'next_attempt_at' => null])->save();

            return;
        }

        $body = (string) json_encode($delivery->event->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        [$status, $error] = strlen($body) > 4096 ? [null, 'too_large'] : $this->send($module->webhook_url, $module->webhook_secret, $delivery, $body);

        DB::transaction(function () use ($delivery, $status, $error) {
            $attempts = $delivery->attempts + 1;

            if ($error === null) {
                $delivery->forceFill(['status' => DeliveryStatus::Delivered, 'attempts' => $attempts, 'last_status_code' => $status, 'last_error' => null, 'delivered_at' => Carbon::now(), 'next_attempt_at' => null])->save();

                return;
            }

            $backoff = (array) config('contexico.modules.webhook_backoff_seconds');
            $next = $backoff[$attempts - 1] ?? null;
            $delivery->forceFill([
                'attempts' => $attempts, 'last_status_code' => $status, 'last_error' => $error,
                'status' => $next === null ? DeliveryStatus::Failed : DeliveryStatus::Pending,
                'next_attempt_at' => $next === null ? null : Carbon::now()->addSeconds((int) $next),
            ])->save();

            if ($next === null) {
                $this->audit->recordModule(null, AuditEventType::WebhookDeliveryFailed, $delivery->module, ['delivery_id' => $delivery->id, 'event' => $delivery->event->uid, 'type' => $delivery->event->type, 'error' => $error, 'attempts' => $attempts]);
            }
        });
    }

    public static function signature(string $secret, int $timestamp, string $body): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * @return array{0: int|null, 1: string|null} status code, error code (null = delivered)
     */
    private function send(string $url, string $secret, WebhookDelivery $delivery, string $body): array
    {
        $target = $this->guard->check($url);

        if (! $target['ok']) {
            return [null, $target['error']];
        }

        $limit = new BoundedBody(self::MAX_RESPONSE_BYTES);
        $sink = self::boundedSink($limit);

        try {
            $response = Http::withOptions([
                'allow_redirects' => false,
                'curl' => [CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.(str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'])]],
                'sink' => $sink,
            ])->timeout((int) config('contexico.modules.webhook_timeout_seconds'))->withHeaders([
                'User-Agent' => 'Contexico-Webhook/'.config('contexico.version'),
                'X-Contexico-Event' => $delivery->event->type,
                'X-Contexico-Delivery' => (string) $delivery->id,
                'X-Contexico-Signature' => self::signature($secret, Carbon::now()->getTimestamp(), $body),
            ])->withBody($body, 'application/json')->post($url);
        } catch (ConnectionException $e) {
            return [null, $limit->exceeded ? 'response_too_large' : (str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'connect_failed')];
        } catch (Throwable) {
            return [null, $limit->exceeded ? 'response_too_large' : 'unexpected'];
        }

        return $response->successful() ? [$response->status(), null] : [$response->status(), 'non_2xx'];
    }

    /**
     * Where the answer body goes: refusing a write past the limit makes cURL abort the transfer.
     */
    private static function boundedSink(BoundedBody $limit): StreamInterface
    {
        return new class(Utils::streamFor(''), $limit) implements StreamInterface
        {
            use StreamDecoratorTrait;

            public function __construct(private StreamInterface $stream, private readonly BoundedBody $limit) {}

            public function write(string $string): int
            {
                return $this->limit->accept(strlen($string)) ? $this->stream->write($string) : 0;
            }
        };
    }
}
