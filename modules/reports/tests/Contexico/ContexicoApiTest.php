<?php

namespace Reports\Tests\Contexico;

use PHPUnit\Framework\TestCase;
use Reports\Contexico\ContexicoApi;
use Reports\Contexico\ContexicoException;
use Reports\Contexico\Interrupted;
use Reports\Contexico\Pacer;
use Reports\Http\CurlTransport;
use Reports\Http\TransportException;
use Reports\Tests\Support\FakeTransport;
use Reports\Tests\Support\StubServer;

final class ContexicoApiTest extends TestCase
{
    private float $clock = 1000.0;

    /**
     * @var list<float>
     */
    private array $slept = [];

    private function pacer(?\Closure $stopped = null): Pacer
    {
        return new Pacer(1.0, fn (): float => $this->clock, function (float $seconds): void {
            $this->slept[] = round($seconds, 3);
            $this->clock += $seconds;
        }, $stopped);
    }

    public function test_at_most_one_request_per_second(): void
    {
        $transport = FakeTransport::paths(['/stats/decisions' => ['data' => [['user_id' => 1]]]]);
        $api = new ContexicoApi($transport, 'http://contexico.test/', 'token-1', $this->pacer());

        $api->decisions(['from' => '2026-11-01', 'to' => '2026-11-09', 'tz' => 'UTC']);
        $this->clock += 0.25;
        $api->decisions([]);
        $this->clock += 3.0;
        $api->decisions([]);

        $this->assertSame([0.75], $this->slept, 'The second request waits for the rest of the second, the third does not wait.');
        $this->assertSame(3, $api->requests());
        $this->assertSame(['from' => '2026-11-01', 'to' => '2026-11-09', 'tz' => 'UTC'], $transport->requests[0]['query']);
        $this->assertSame(['Authorization' => 'Bearer token-1', 'Accept' => 'application/json'], $transport->requests[0]['headers']);
    }

    public function test_429_waits_as_long_as_retry_after_and_asks_again(): void
    {
        $answers = [[429, ['error' => ['code' => 'too_many_requests']], ['Retry-After' => '7']], [429, [], []], [200, ['data' => [['period' => '2026-11-01']]]]];
        $transport = new FakeTransport(function () use (&$answers): array {
            return array_shift($answers) ?? [500, []];
        });
        $contacts = [];
        $api = new ContexicoApi($transport, 'http://contexico.test', 'token', $this->pacer(), function (bool $ok, ?string $error) use (&$contacts): void {
            $contacts[] = [$ok, $error];
        });

        $this->assertSame([['period' => '2026-11-01']], $api->documents(['bucket' => 'month']));
        $this->assertCount(3, $transport->requests);
        $this->assertSame(7 + ContexicoApi::DEFAULT_RETRY_AFTER, (int) array_sum(array_filter($this->slept, fn (float $s) => $s === 1.0)), 'Retry-After 7 s, then the default 60 s without the header.');
        $this->assertSame([[true, null], [true, null], [true, null]], $contacts);
    }

    public function test_retry_after_as_a_number_or_a_date(): void
    {
        $this->assertSame(30, ContexicoApi::retryAfter('30'));
        $this->assertSame(1, ContexicoApi::retryAfter('0'));
        $this->assertSame(ContexicoApi::MAX_RETRY_AFTER, ContexicoApi::retryAfter('86400'));
        $this->assertSame(ContexicoApi::DEFAULT_RETRY_AFTER, ContexicoApi::retryAfter(null));
        $this->assertSame(ContexicoApi::DEFAULT_RETRY_AFTER, ContexicoApi::retryAfter('soon'));
        $this->assertSame(120, ContexicoApi::retryAfter(gmdate('D, d M Y H:i:s', 1_800_000_120).' GMT', 1_800_000_000));
    }

    public function test_a_stop_ends_the_wait(): void
    {
        $stop = false;
        $transport = new FakeTransport(function () use (&$stop): array {
            $stop = true;

            return [429, [], ['Retry-After' => '600']];
        });
        $api = new ContexicoApi($transport, 'http://contexico.test', 'token', $this->pacer(function () use (&$stop): bool {
            return $stop;
        }));

        try {
            $api->decisions([]);
            $this->fail('Not interrupted.');
        } catch (Interrupted) {
            $this->assertSame([], $this->slept);
        }
        $this->expectException(Interrupted::class);
        $api->decisions([]);
    }

    public function test_errors_carry_the_status_the_code_and_the_invalid_fields(): void
    {
        $answers = [
            [401, ['error' => ['code' => 'unauthenticated', 'message' => 'A valid client token is required.']]],
            [422, ['error' => ['code' => 'validation_failed', 'message' => 'x', 'fields' => ['date_field' => ['Not a date.']]]]],
            [422, ['error' => ['code' => 'too_many_rows', 'message' => 'x']]],
            [503, '<html>maintenance</html>'],
            new TransportException('timeout'),
            [200, '<html>proxy login</html>'],
        ];
        $transport = new FakeTransport(function () use (&$answers): array|TransportException {
            return array_shift($answers) ?? [500, []];
        });
        $contacts = [];
        $api = new ContexicoApi($transport, 'http://contexico.test', 'token', new Pacer(0.0), function (bool $ok, ?string $error) use (&$contacts): void {
            $contacts[] = [$ok, $error];
        });

        $caught = [];
        for ($i = 0; $i < 6; $i++) {
            try {
                $api->datedDocuments([]);
            } catch (ContexicoException $e) {
                $caught[] = [$e->status, $e->errorCode, $e->fields, $e->unreachable()];
            }
        }

        $this->assertSame([[401, 'unauthenticated', [], false], [422, 'validation_failed', ['date_field'], false], [422, 'too_many_rows', [], false], [503, 'contexico_503', [], true], [0, 'timeout', [], true], [200, 'invalid_answer', [], false]], $caught);
        $this->assertSame([[false, 'unauthenticated'], [true, 'validation_failed'], [true, 'too_many_rows'], [false, 'contexico_503'], [false, 'timeout'], [false, 'invalid_answer']], $contacts);
    }

    public function test_answers_are_read_defensively(): void
    {
        $contacts = [];
        $api = new ContexicoApi(FakeTransport::paths([
            '/stats/dated-documents' => ['data' => [['document_id' => 1]], 'next_cursor' => 'abc', 'meta' => ['without_date' => ['draft' => 2, 'rejected' => 'x']]],
            '/catalog/document-types' => ['data' => 'nonsense'],
            '/stats/documents' => ['data' => ['period' => '2026-11-01']],
            '/stats/decisions' => ['data' => []],
            '/settings' => ['data' => ['values' => ['timezone' => 'UTC'], 'secrets' => []]],
        ]), 'http://contexico.test', 'token', new Pacer(0.0), function (bool $ok, ?string $error) use (&$contacts): void {
            $contacts[] = [$ok, $error];
        });

        $this->assertSame(['data' => [['document_id' => 1]], 'next_cursor' => 'abc', 'without_date' => ['draft' => 2]], $api->datedDocuments([]));
        $this->assertSame([], $api->decisions([]), 'An empty list is a valid answer.');
        $this->assertSame(['timezone' => 'UTC'], $api->settings());
        foreach (['documentTypes' => fn () => $api->documentTypes(), 'documents' => fn () => $api->documents([])] as $call => $ask) {
            try {
                $ask();
                $this->fail($call.': an answer without a list became a result.');
            } catch (ContexicoException $e) {
                $this->assertSame([200, 'invalid_answer', false], [$e->status, $e->errorCode, $e->unreachable()]);
            }
        }
        $this->assertSame([false, 'invalid_answer'], end($contacts));
    }

    public function test_the_pacer_ticks_while_it_waits_and_settles_before_another_process_asks(): void
    {
        $ticks = 0;
        $pacer = new Pacer(1.0, fn (): float => $this->clock, function (float $seconds): void {
            $this->slept[] = round($seconds, 3);
            $this->clock += $seconds;
        }, null, function () use (&$ticks): void {
            $ticks++;
        });
        $pacer->settle();
        $this->assertSame([], $this->slept, 'Nothing asked yet, nothing to wait for.');
        $pacer->beforeRequest();
        $pacer->pause(3);
        $pacer->beforeRequest();
        $this->assertSame(5, $ticks, 'Before every request and every second of the wait.');
        $this->clock += 0.4;
        $pacer->settle();
        $this->assertSame([1.0, 1.0, 1.0, 0.6], $this->slept);
    }

    public function test_the_curl_transport_talks_only_to_contexico(): void
    {
        $server = new StubServer;
        try {
            $server->respond([['status' => 429, 'body' => ['error' => ['code' => 'too_many_requests']], 'headers' => ['Retry-After' => '3']], ['status' => 200, 'body' => ['data' => []]]]);
            $transport = new CurlTransport([$server->url], 5);
            $answer = $transport->get($server->url.'/api/ext/v1/stats/decisions?from=2026-11-01', ['Accept' => 'application/json']);
            $this->assertSame([429, '3'], [$answer->status, $answer->header('Retry-After')]);
            $this->assertSame(200, $transport->get($server->url.'/api/ext/v1/catalog/document-types', [])->status);
            $this->assertSame(['/api/ext/v1/stats/decisions?from=2026-11-01', '/api/ext/v1/catalog/document-types'], array_column($server->requests(), 'path'));

            try {
                $transport->get('http://127.0.0.2:9/api/ext/v1/me', []);
                $this->fail('Another origin was allowed.');
            } catch (TransportException $e) {
                $this->assertSame('blocked_target', $e->kind);
            }
            $this->assertNull(CurlTransport::origin('ftp://127.0.0.1/x'));
            $this->assertSame('https://contexico.example:443', CurlTransport::origin('https://Contexico.example/app'));
        } finally {
            $server->stop();
        }

        try {
            (new CurlTransport([$server->url], 2))->get($server->url.'/api/ext/v1/me', []);
            $this->fail('A stopped server answered.');
        } catch (TransportException $e) {
            $this->assertSame('connect_failed', $e->kind);
        }
    }
}
