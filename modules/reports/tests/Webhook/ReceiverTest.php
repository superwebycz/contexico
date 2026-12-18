<?php

namespace Reports\Tests\Webhook;

use PHPUnit\Framework\TestCase;
use Reports\Webhook\Receiver;
use Reports\Webhook\Signature;

final class ReceiverTest extends TestCase
{
    private const SECRET = 'whsec_reports_test';

    private const NOW = 1_800_000_000;

    /**
     * @var list<array{0: string, 1: array<mixed>, 2: int}>
     */
    private array $asked = [];

    private function receiver(): Receiver
    {
        return new Receiver(self::SECRET, function (string $route, array $payload, int $now): array {
            $this->asked[] = [$route, $payload, $now];

            return ['route' => $route, 'text' => 'Účtárna'];
        });
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function post(string $path, string $body, ?string $signature = null, string $method = 'POST'): array
    {
        return $this->receiver()->handle($method, $path, ['x-contexico-signature' => $signature ?? Signature::sign(self::SECRET, self::NOW, $body)], $body, self::NOW);
    }

    public function test_signed_questions_reach_their_handler(): void
    {
        foreach (Receiver::QUESTIONS as $route) {
            $answer = $this->post($route.'?x=1', '{"report":"overdue_invoices"}');
            $this->assertSame([200, 'application/json', ['route' => $route, 'text' => 'Účtárna']], [$answer['status'], $answer['headers']['Content-Type'], json_decode($answer['body'], true)]);
            $this->assertStringContainsString('Účtárna', $answer['body']);
        }
        $this->assertSame([['/reports', ['report' => 'overdue_invoices'], self::NOW]], array_slice($this->asked, 0, 1));
        $this->assertSame(200, $this->post('/check', 'not json')['status']);
        $this->assertSame([], $this->asked[count($this->asked) - 1][1], 'A body that is not JSON is an empty question.');
    }

    public function test_everything_else_is_refused_before_any_handler(): void
    {
        $this->assertSame(404, $this->post('/webhook', '{}')['status']);
        $this->assertSame([405, 'POST'], [$this->post('/reports', '', null, 'GET')['status'], $this->post('/reports', '', null, 'GET')['headers']['Allow']]);
        $this->assertSame(413, $this->post('/reports/result', str_repeat('x', Receiver::MAX_BODY + 1))['status']);
        $this->assertSame(401, $this->post('/reports', '{}', 't=1,v1='.str_repeat('0', 64))['status']);
        $this->assertSame(401, $this->post('/reports', '{"report":"x"}', Signature::sign(self::SECRET, self::NOW, '{}'))['status'], 'The signature covers the body.');
        $this->assertSame(401, $this->post('/reports', '{}', Signature::sign(self::SECRET, self::NOW - Signature::TOLERANCE - 1, '{}'))['status'], 'Too old.');
        $this->assertSame(401, (new Receiver('', fn () => []))->handle('POST', '/reports', ['x-contexico-signature' => Signature::sign('', self::NOW, '{}')], '{}', self::NOW)['status'], 'No secret, no answer.');
        $this->assertSame([], $this->asked);
        $this->assertSame(['status' => 204, 'headers' => [], 'body' => ''], $this->post('/hook', '{"type":"document.created"}'), 'No events are subscribed; a delivery is acknowledged.');
        $this->assertSame([], $this->asked);
    }

    public function test_the_signature_format(): void
    {
        $header = Signature::sign('s', 1_700_000_000, 'body');
        $this->assertMatchesRegularExpression('/^t=1700000000,v1=[0-9a-f]{64}$/', $header);
        $this->assertTrue(Signature::valid($header, 'body', 's', 1_700_000_000 + Signature::TOLERANCE));
        $this->assertFalse(Signature::valid($header, 'body', 's', 1_700_000_000 - Signature::TOLERANCE - 1), 'From the future.');
        $this->assertFalse(Signature::valid(null, 'body', 's', 1_700_000_000));
        $this->assertFalse(Signature::valid('v1='.str_repeat('a', 64), 'body', 's', 1_700_000_000));
    }
}
