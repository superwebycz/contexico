<?php

namespace App\Webhooks;

use App\Models\Module;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * Asks an active module about its settings (milestone 12): the options of a field (e.g. the models a key may
 * use) and a check of a connector. Only on an administrator's action, never in the background. Same rules as
 * webhooks (P-22): only the origin of the approved webhook URL, the address checked and pinned, signed with
 * the webhook secret, no redirects, short timeout, answer at most 64 KB. The settings sent may contain a
 * secret; it travels only to the module that owns it and is never logged.
 *
 * Milestone 13: a question that carries a secret goes to a public address only over https. The decision is
 * made on the one address the name was resolved to and the connection is pinned to — the name is resolved
 * once per question, so it cannot be switched between the check and the connection.
 *
 * Milestone 19: the proposals of words and labels for a document type (POST /linking-words) — the module asks a model,
 * so this question alone has a longer limit, which it carries for the module to stop the model sooner. A question
 * larger than the module accepts (64 KB) is not sent.
 *
 * Milestone 20: the reports for the administrator (POST /reports, POST /reports/result) — the module answers only from
 * results it stored and never asks the core while answering, so these questions have a short limit of their own (10 s).
 * They carry the stored settings of the module without secrets.
 *
 * Milestone 23: the filter assistant of the Dokumenty list (POST /filter-assistant) — the first question to a module from
 * an action of an ordinary user, not of an administrator (any user of the list, within a limit per minute). It carries
 * the question of the user and the catalog of the list, never documents, and a limit of its own (20 s), which it carries
 * for the module to stop the model sooner.
 */
class ModuleClient
{
    public const MAX_RESPONSE_BYTES = 65536;

    public const TIMEOUT_SECONDS = 15;

    public const MAX_REQUEST_BYTES = 65536;

    /**
     * The cap of the body of POST <base>/document-assistant (milestone 25): the data and the texts of one document; the
     * module's Receiver accepts this much on that route only.
     */
    public const MAX_DOCUMENT_ASSISTANT_BYTES = 262144;

    /**
     * How a question is encoded: invalid UTF-8 is replaced, so a question is never sent as an empty body.
     */
    public const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(private readonly AddressGuard $guard) {}

    /**
     * @param  array<string, mixed>  $settings
     * @return array{ok: true, data: array<mixed>}|array{ok: false, error: string}
     */
    public function options(Module $module, string $field, array $settings, bool $carriesSecret = false): array
    {
        return $this->post($module, '/options', ['field' => $field, 'settings' => $settings, 'locale' => App::getLocale()], $carriesSecret);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{ok: true, data: array<mixed>}|array{ok: false, error: string}
     */
    public function check(Module $module, ?string $group, array $settings, bool $carriesSecret = false): array
    {
        return $this->post($module, '/check', ['group' => $group, 'settings' => $settings, 'locale' => App::getLocale()], $carriesSecret);
    }

    /**
     * Proposals of search words and labels for the Propojení of a document type (milestone 19, part B1): only the type,
     * its fields, today's words and labels and the target types — never documents.
     *
     * @param  array<string, mixed>  $question
     * @param  array<string, mixed>  $settings
     * @return array{ok: true, data: array<mixed>}|array{ok: false, error: string}
     */
    public function linkingWords(Module $module, array $question, array $settings, bool $carriesSecret = false): array
    {
        $seconds = (int) config('contexico.modules.linking_words_timeout_seconds');

        return $this->post($module, '/linking-words', [...$question, 'limits' => ['seconds' => $seconds, 'bytes' => self::MAX_RESPONSE_BYTES], 'settings' => $settings], $carriesSecret, $seconds);
    }

    /**
     * Filters of the Dokumenty list proposed from a question of the user (milestone 23, part C2): the question, today and
     * the catalog of the list (types, their fields and options, departments, statuses, periods, currencies) — never
     * documents.
     *
     * @param  array{question: string, today: string, catalog: array<string, mixed>}  $question
     * @param  array<string, mixed>  $settings
     * @return array{ok: true, data: array<mixed>}|array{ok: false, error: string}
     */
    public function filterAssistant(Module $module, array $question, array $settings, bool $carriesSecret = false): array
    {
        $seconds = (int) config('contexico.modules.filter_assistant_timeout_seconds');

        return $this->post($module, '/filter-assistant', [
            'question' => $question['question'],
            'locale' => App::getLocale(),
            'today' => $question['today'],
            'catalog' => $question['catalog'],
            'limits' => ['seconds' => $seconds, 'bytes' => self::MAX_RESPONSE_BYTES],
            'settings' => $settings,
        ], $carriesSecret, $seconds);
    }

    /**
     * What the core adds to a question of the document assistant (milestone 25): how long it waits, the largest answer it
     * accepts and its absolute deadline (a unix time in seconds: now + seconds), then the stored settings of the module.
     * DocumentAssistantText measures the body with exactly these keys, so documentAssistant() sends what was measured.
     *
     * @param  array<string, mixed>  $settings
     * @return array{limits: array{seconds: int, bytes: int, deadline: float}, settings: array<string, mixed>}
     */
    public function documentAssistantEnvelope(array $settings): array
    {
        $seconds = (int) config('contexico.modules.document_assistant_timeout_seconds');

        return ['limits' => ['seconds' => $seconds, 'bytes' => self::MAX_RESPONSE_BYTES, 'deadline' => round(Carbon::now()->getTimestampMs() / 1000 + $seconds, 3)], 'settings' => $settings];
    }

    /**
     * A summary of one document or a question about it (milestone 25): the body DocumentAssistantText composed with the
     * envelope of documentAssistantEnvelope(), sent unchanged, at most MAX_DOCUMENT_ASSISTANT_BYTES, waiting at most
     * document_assistant_timeout_seconds.
     *
     * @param  array<string, mixed>  $body
     * @return array{ok: true, data: array<mixed>}|array{ok: false, error: string}
     */
    public function documentAssistant(Module $module, array $body): array
    {
        return $this->post($module, '/document-assistant', $body, true, (int) config('contexico.modules.document_assistant_timeout_seconds'), self::MAX_DOCUMENT_ASSISTANT_BYTES);
    }

    /**
     * The reports the module offers and whether each is configured (milestone 20).
     *
     * @param  array<string, mixed>  $settings
     * @return array{ok: true, data: array<mixed>}|array{ok: false, error: string}
     */
    public function reports(Module $module, array $settings): array
    {
        return $this->post($module, '/reports', ['settings' => $settings], false, (int) config('contexico.modules.reports_timeout_seconds'));
    }

    /**
     * One page of a report from the results the module stored; refresh asks it to compute again (milestone 20).
     *
     * @param  array{report: string, params: object, page: int, page_size: int, refresh: bool}  $question  params as an object, so that none are sent as {}
     * @param  array<string, mixed>  $settings
     * @return array{ok: true, data: array<mixed>}|array{ok: false, error: string}
     */
    public function reportResult(Module $module, array $question, array $settings, int|float|null $seconds = null): array
    {
        $limit = (int) config('contexico.modules.reports_timeout_seconds');

        return $this->post($module, '/reports/result', [...$question, 'settings' => $settings], false, max(1, min($limit, $seconds ?? $limit)));
    }

    /**
     * The module's base address: the approved webhook URL without its last path segment
     * (http://127.0.0.1:9301/webhook → http://127.0.0.1:9301).
     */
    public static function base(string $webhookUrl): string
    {
        $parts = parse_url($webhookUrl);
        $path = rtrim(dirname('/'.ltrim((string) ($parts['path'] ?? '/'), '/')), '/');

        return ($parts['scheme'] ?? 'http').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '').($path === '.' ? '' : $path);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{ok: true, data: array<mixed>}|array{ok: false, error: string}
     */
    private function post(Module $module, string $path, array $payload, bool $carriesSecret, int|float $timeout = self::TIMEOUT_SECONDS, int $maxBytes = self::MAX_REQUEST_BYTES): array
    {
        if ($module->webhook_url === null || $module->webhook_secret === null) {
            return ['ok' => false, 'error' => 'module_not_active'];
        }
        $body = (string) json_encode($payload, self::JSON_FLAGS);
        if (strlen($body) > $maxBytes) {
            return ['ok' => false, 'error' => 'request_too_large'];
        }

        $url = self::base($module->webhook_url).$path;
        $target = $this->guard->check($url);
        if (! $target['ok']) {
            return ['ok' => false, 'error' => $target['error']];
        }
        if ($carriesSecret && strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https' && AddressGuard::isPublic($target['ip'])) {
            return ['ok' => false, 'error' => 'insecure_remote'];
        }

        $limit = new BoundedBody(self::MAX_RESPONSE_BYTES);
        $buffer = Utils::streamFor('');
        $sink = new class($buffer, $limit) implements StreamInterface
        {
            use StreamDecoratorTrait;

            public function __construct(private StreamInterface $stream, private readonly BoundedBody $limit) {}

            public function write(string $string): int
            {
                return $this->limit->accept(strlen($string)) ? $this->stream->write($string) : 0;
            }
        };

        try {
            $response = Http::withOptions([
                'allow_redirects' => false,
                'curl' => [CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.(str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'])]],
                'sink' => $sink,
            ])->timeout($timeout)->withHeaders([
                'User-Agent' => 'Contexico-Module-Client/'.config('contexico.version'),
                'Accept' => 'application/json',
                'X-Contexico-Signature' => WebhookDispatcher::signature($module->webhook_secret, Carbon::now()->getTimestamp(), $body),
            ])->withBody($body, 'application/json')->post($url);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'error' => $limit->exceeded ? 'response_too_large' : (str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'module_unreachable')];
        } catch (Throwable) {
            return ['ok' => false, 'error' => $limit->exceeded ? 'response_too_large' : 'unexpected'];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'error' => $response->status() === 401 ? 'module_rejected_signature' : 'module_error'];
        }
        $buffer->rewind();
        $decoded = json_decode($buffer->getContents(), true);

        return is_array($decoded) ? ['ok' => true, 'data' => $decoded] : ['ok' => false, 'error' => 'invalid_answer'];
    }
}
