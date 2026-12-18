<?php

namespace AiSuggest\Tests\Webhook;

use AiSuggest\Queue\JobStore;
use AiSuggest\Webhook\Receiver;
use AiSuggest\Webhook\Signature;
use PHPUnit\Framework\TestCase;

final class ReceiverTest extends TestCase
{
    private const SECRET = 'whsec_test';

    private const NOW = 1_800_000_000;

    /**
     * @param  array<string, mixed>  $event
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function post(Receiver $receiver, array|string $event, ?string $signature = null, string $path = '/webhook', string $method = 'POST'): array
    {
        $body = is_string($event) ? $event : (string) json_encode($event);

        return $receiver->handle($method, $path, ['x-contexico-signature' => $signature ?? Signature::sign(self::SECRET, self::NOW, $body)], $body, self::NOW);
    }

    /**
     * @return array<string, mixed>
     */
    private static function event(string $id = 'evt_1', mixed $item = 42, string $type = 'inbox.item_text_ready'): array
    {
        return ['id' => $id, 'type' => $type, 'api_version' => 'v1', 'occurred_at' => '2027-01-15T08:00:00Z', 'subject' => ['type' => 'inbox_item', 'id' => $item], 'data' => ['inbox_item_id' => $item]];
    }

    public function test_a_signed_text_ready_event_is_queued_once(): void
    {
        $store = new JobStore(':memory:');
        $receiver = new Receiver($store, self::SECRET);

        $response = $this->post($receiver, self::event());
        $this->assertSame([202, '{"status":"queued"}', 'application/json'], [$response['status'], $response['body'], $response['headers']['Content-Type']]);
        $this->assertSame('{"status":"duplicate"}', $this->post($receiver, self::event())['body']);

        $job = $store->claim(self::NOW);
        $this->assertSame(['evt_1', 42], [$job?->eventId, $job?->itemId]);
        $this->assertNull($store->claim(self::NOW));
    }

    public function test_everything_else_is_refused_without_touching_the_queue(): void
    {
        $store = new JobStore(':memory:');
        $receiver = new Receiver($store, self::SECRET);
        $body = (string) json_encode(self::event());

        $this->assertSame(404, $this->post($receiver, self::event(), path: '/other')['status']);
        $wrongMethod = $this->post($receiver, self::event(), method: 'GET');
        $this->assertSame([405, 'POST'], [$wrongMethod['status'], $wrongMethod['headers']['Allow']]);
        $this->assertSame(413, $this->post($receiver, str_repeat('x', Receiver::MAX_BODY + 1))['status']);
        $this->assertSame(401, $this->post($receiver, self::event(), 'garbage')['status']);
        $this->assertSame(401, $this->post($receiver, self::event(), Signature::sign('whsec_other', self::NOW, $body))['status']);
        $this->assertSame(401, $this->post($receiver, self::event(), Signature::sign(self::SECRET, self::NOW - 301, $body))['status'], 'Older than five minutes.');
        $this->assertSame(401, (new Receiver($store, ''))->handle('POST', '/webhook', ['x-contexico-signature' => Signature::sign('', self::NOW, $body)], $body, self::NOW)['status'], 'No secret = nothing is accepted.');
        $this->assertSame(204, $this->post($receiver, '{not json')['status'], 'Signed but unusable: ignored, not repeated by Contexico.');
        $ignored = $this->post($receiver, self::event(type: 'document.approved'));
        $this->assertSame([204, ''], [$ignored['status'], $ignored['body']]);
        foreach ([self::event(''), self::event(item: '42'), self::event(item: 0), self::event(str_repeat('e', 101))] as $invalid) {
            $this->assertSame(204, $this->post($receiver, $invalid)['status']);
        }

        $this->assertSame(0, array_sum($store->counts()));
        $this->assertSame(202, $this->post($receiver, self::event(), path: '/webhook?x=1')['status'], 'A query string does not change the path.');
    }

    public function test_signed_questions_for_the_filter_assistant_reach_only_its_handler(): void
    {
        $store = new JobStore(':memory:');
        $seen = [];
        $assistant = function (array $payload, int $now) use (&$seen) {
            $seen[] = [$payload['question'] ?? null, $now];

            return ['status' => 'ok', 'filters' => ['partner' => 'Netkraj'], 'dropped' => 0];
        };
        $words = fn (array $payload, int $now) => ['status' => 'words'];
        $receiver = new Receiver($store, self::SECRET, null, $words, $assistant);
        $question = ['question' => 'faktury od Netkraje', 'locale' => 'cs', 'today' => '2026-11-18', 'catalog' => ['document_types' => []]];

        $answer = $this->post($receiver, $question, path: '/filter-assistant');
        $this->assertSame([200, '{"status":"ok","filters":{"partner":"Netkraj"},"dropped":0}', 'application/json'], [$answer['status'], $answer['body'], $answer['headers']['Content-Type']]);
        $this->assertSame([['faktury od Netkraje', self::NOW]], $seen);
        $this->assertSame('{"status":"words"}', $this->post($receiver, $question, path: '/linking-words')['body'], 'Each question has its own handler.');
        $this->assertSame(200, $this->post($receiver, '{not json', path: '/filter-assistant?x=1')['status'], 'A signed body that is not JSON reaches the handler as an empty question.');
        $this->assertSame([['faktury od Netkraje', self::NOW], [null, self::NOW]], $seen);

        $body = (string) json_encode($question);
        $this->assertSame(401, $this->post($receiver, $question, 'garbage', '/filter-assistant')['status']);
        $this->assertSame(401, $this->post($receiver, $question, Signature::sign('whsec_other', self::NOW, $body), '/filter-assistant')['status']);
        $this->assertSame(401, $this->post($receiver, $question, Signature::sign(self::SECRET, self::NOW - 301, $body), '/filter-assistant')['status'], 'Older than five minutes.');
        $this->assertSame(413, $this->post($receiver, str_repeat('x', Receiver::MAX_BODY + 1), path: '/filter-assistant')['status'], 'At most 64 KB.');
        $this->assertSame(200, $this->post($receiver, str_pad('{}', Receiver::MAX_BODY), path: '/filter-assistant')['status'], 'Exactly 64 KB is accepted.');
        $wrongMethod = $this->post($receiver, $question, path: '/filter-assistant', method: 'GET');
        $this->assertSame([405, 'POST'], [$wrongMethod['status'], $wrongMethod['headers']['Allow']]);
        $this->assertSame(404, $this->post(new Receiver($store, self::SECRET, null, $words), $question, path: '/filter-assistant')['status'], 'Without the handler there is no route.');
        $this->assertSame(404, $this->post(new Receiver($store, self::SECRET, null, null, $assistant), $question, path: '/linking-words')['status']);
        $this->assertCount(3, $seen);
        $this->assertSame(0, array_sum($store->counts()), 'The queue of the worker is not touched.');
    }

    public function test_signed_questions_about_a_document_reach_only_their_handler(): void
    {
        $store = new JobStore(':memory:');
        $seen = [];
        $documents = function (array $payload, int $now) use (&$seen) {
            $seen[] = [$payload['task'] ?? null, $now];

            return ['status' => 'ok', 'summary' => 'Purchase contract.', 'complete' => true, 'leaves' => 'fake'];
        };
        $other = fn (array $payload, int $now) => ['status' => 'other'];
        $receiver = new Receiver($store, self::SECRET, null, $other, $other, $documents);
        $question = ['task' => 'summary', 'question' => '', 'document' => ['data' => 'Název: Smlouva']];

        $answer = $this->post($receiver, $question, path: '/document-assistant');
        $this->assertSame([200, '{"status":"ok","summary":"Purchase contract.","complete":true,"leaves":"fake"}', 'application/json'], [$answer['status'], $answer['body'], $answer['headers']['Content-Type']]);
        $this->assertSame([['summary', self::NOW]], $seen);
        $this->assertSame('{"status":"other"}', $this->post($receiver, $question, path: '/filter-assistant')['body'], 'Each question has its own handler.');
        $this->assertSame(200, $this->post($receiver, '{not json', path: '/document-assistant?x=1')['status'], 'A signed body that is not JSON reaches the handler as an empty request.');
        $this->assertSame([['summary', self::NOW], [null, self::NOW]], $seen);

        $body = (string) json_encode($question);
        $this->assertSame(401, $this->post($receiver, $question, 'garbage', '/document-assistant')['status']);
        $this->assertSame(401, $this->post($receiver, $question, Signature::sign('whsec_other', self::NOW, $body), '/document-assistant')['status']);
        $this->assertSame(401, $this->post($receiver, $question, Signature::sign(self::SECRET, self::NOW - 301, $body), '/document-assistant')['status'], 'Older than five minutes.');
        $wrongMethod = $this->post($receiver, $question, path: '/document-assistant', method: 'GET');
        $this->assertSame([405, 'POST'], [$wrongMethod['status'], $wrongMethod['headers']['Allow']]);
        $this->assertSame(404, $this->post(new Receiver($store, self::SECRET, null, $other, $other), $question, path: '/document-assistant')['status'], 'Without the handler there is no route.');
        $this->assertSame(404, $this->post(new Receiver($store, self::SECRET, null, null, null, $documents), $question, path: '/filter-assistant')['status']);
        $this->assertCount(2, $seen);
        $this->assertSame(0, array_sum($store->counts()), 'The queue of the worker is not touched.');
    }

    public function test_the_body_limit_is_decided_by_the_route(): void
    {
        $store = new JobStore(':memory:');
        $documents = fn (array $payload, int $now) => ['status' => 'document'];
        $other = fn (array $payload, int $now) => ['status' => 'other'];
        $receiver = new Receiver($store, self::SECRET, fn (string $route, array $payload) => ['status' => 'settings'], $other, $other, $documents);
        $padded = fn (int $bytes) => str_pad('{}', $bytes);

        $this->assertSame([65536, 262144, 262144], [Receiver::MAX_BODY, Receiver::DOCUMENT_BODY, Receiver::LARGEST_BODY]);
        $this->assertSame([200, '{"status":"document"}'], array_values(array_intersect_key($this->post($receiver, $padded(Receiver::DOCUMENT_BODY), path: '/document-assistant'), ['status' => 0, 'body' => 0])), 'Exactly 256 KB reaches the handler.');
        $this->assertSame(413, $this->post($receiver, $padded(Receiver::DOCUMENT_BODY + 1), path: '/document-assistant')['status']);
        $this->assertSame(200, $this->post($receiver, $padded(Receiver::MAX_BODY + 1), path: '/document-assistant')['status'], 'More than the other routes accept.');
        foreach (['/webhook' => 204, '/options' => 200, '/check' => 200, '/linking-words' => 200, '/filter-assistant' => 200] as $path => $status) {
            $this->assertSame($status, $this->post($receiver, $padded(Receiver::MAX_BODY), path: $path)['status'], "$path: exactly 64 KB is accepted.");
            $this->assertSame(413, $this->post($receiver, $padded(Receiver::MAX_BODY + 1), path: $path)['status'], "$path: one byte more is refused.");
            $this->assertSame(413, $this->post($receiver, $padded(Receiver::DOCUMENT_BODY), path: $path)['status'], "$path: the larger limit belongs to /document-assistant only.");
        }
        $this->assertSame(413, $this->post(new Receiver($store, self::SECRET), $padded(Receiver::MAX_BODY + 1), path: '/webhook')['status']);
        $this->assertSame(404, $this->post(new Receiver($store, self::SECRET), $padded(Receiver::MAX_BODY + 1), path: '/document-assistant')['status'], 'Without the handler the route does not exist and keeps no limit of its own.');
        $this->assertSame(0, array_sum($store->counts()));
    }
}
