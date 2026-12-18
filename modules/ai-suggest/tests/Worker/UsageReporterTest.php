<?php

namespace AiSuggest\Tests\Worker;

use AiSuggest\Contexico\ContexicoApi;
use AiSuggest\Http\CurlTransport;
use AiSuggest\Queue\JobStore;
use AiSuggest\Tests\Support\StubServer;
use AiSuggest\Worker\UsageReporter;
use PHPUnit\Framework\TestCase;

final class UsageReporterTest extends TestCase
{
    private const NOW = 1_792_324_800;

    public function test_counters_are_kept_per_day_provider_and_model_and_reported_for_today_and_yesterday(): void
    {
        $store = new JobStore(':memory:');
        $store->countUsage(self::NOW, 'anthropic', 'claude-opus-5-5', true, 1000, 50);
        $store->countUsage(self::NOW + 60, 'anthropic', 'claude-opus-5-5', true, 500, 20);
        $store->countUsage(self::NOW + 120, 'anthropic', 'claude-opus-5-5', false);
        $store->countUsage(self::NOW - 86400, 'ollama', 'llama3.1 8b <instruct>', true, 10, 5);
        $store->countUsage(self::NOW - 86400, 'ollama', 'llama3.1 8b >instruct<', true, 10, 5);
        $store->countUsage(self::NOW - 3 * 86400, 'ollama', 'old', true, 1, 1);

        $stub = new StubServer;
        try {
            $reporter = new UsageReporter($store, new ContexicoApi(new CurlTransport([$stub->url], 5), $stub->url, 'ctx_t'));
            $today = gmdate('Y-m-d', self::NOW);
            $yesterday = gmdate('Y-m-d', self::NOW - 86400);
            $this->assertSame([
                ['date' => $yesterday, 'provider' => 'ollama', 'model' => 'llama3.1-8b-instruct-', 'requests' => 2, 'succeeded' => 2, 'failed' => 0, 'input_tokens' => 20, 'output_tokens' => 10],
                ['date' => $today, 'provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'requests' => 3, 'succeeded' => 2, 'failed' => 1, 'input_tokens' => 1500, 'output_tokens' => 70],
            ], $reporter->records(self::NOW), 'Names cleaned for Contexico; the same cleaned name is merged; older days are not sent.');

            $stub->respond([['status' => 503, 'body' => []], ['status' => 200, 'body' => ['data' => ['stored' => 2]]]]);
            $this->assertSame('contexico_503', $reporter->report(self::NOW), 'An outage of Contexico does not throw.');
            $this->assertSame('reported', $reporter->report(self::NOW + 60), 'The next pass catches up.');
            $requests = $stub->requests();
            $this->assertSame(['PUT', '/api/ext/v1/usage', 'Bearer ctx_t'], [$requests[1]['method'], $requests[1]['path'], $requests[1]['headers']['authorization']]);
            $this->assertSame($requests[0]['body'], $requests[1]['body'], 'Absolute counts: a repeated report is the same report.');
            $this->assertSame(['records'], array_keys((array) json_decode($requests[1]['body'], true)));

            $this->assertSame('nothing', (new UsageReporter(new JobStore(':memory:'), new ContexicoApi(new CurlTransport([$stub->url], 5), $stub->url, 'ctx_t')))->report(self::NOW));
            $this->assertCount(2, $stub->requests(), 'Nothing to report, nothing sent.');
        } finally {
            $stub->stop();
        }

        $this->assertSame(['x', 'unknown', str_repeat('m', 80)], [UsageReporter::name('x'), UsageReporter::name(''), UsageReporter::name(str_repeat('m', 90))]);
        $store->purge(self::NOW + 86400 * 31, 30);
        $this->assertSame([], $store->usageSince('2000-01-01'), 'Retention removes old counters.');
    }

    public function test_a_refused_report_is_not_repeated_every_few_seconds_and_the_pause_grows_up_to_an_hour(): void
    {
        $store = new JobStore(':memory:');
        $store->countUsage(self::NOW, 'anthropic', 'claude-opus-5-5', true, 10, 5);

        $stub = new StubServer;
        try {
            $reporter = new UsageReporter($store, new ContexicoApi(new CurlTransport([$stub->url], 5), $stub->url, 'ctx_t'));
            $stub->respond([['status' => 403, 'body' => ['error' => ['code' => 'scope_missing']]]]);
            $this->assertTrue($reporter->due(self::NOW), 'The first pass reports.');
            $this->assertSame('contexico_403', $reporter->report(self::NOW));
            $reporter->touch();
            $this->assertFalse($reporter->due(self::NOW + 4));
            $this->assertTrue($reporter->due(self::NOW + 5), 'New model calls are reported within seconds, once.');
            $this->assertSame('contexico_403', $reporter->report(self::NOW + 5));
            $this->assertSame(240, $reporter->pause(), 'Each failed report doubles the pause.');
            $this->assertFalse($reporter->due(self::NOW + 11), 'A refused report is not repeated on the next pass of the worker.');
            $this->assertFalse($reporter->due(self::NOW + 244));
            $this->assertTrue($reporter->due(self::NOW + 245));

            $now = self::NOW + 245;
            for ($i = 0; $i < 6; $i++) {
                $reporter->report($now);
                $now += $reporter->pause();
            }
            $this->assertSame(UsageReporter::MAX_PAUSE, $reporter->pause(), 'At most an hour.');
            $this->assertCount(8, $stub->requests());

            $stub->respond([['status' => 200, 'body' => ['data' => ['stored' => 1]]]]);
            $this->assertSame('reported', $reporter->report($now));
            $this->assertSame(UsageReporter::PAUSE, $reporter->pause(), 'A delivered report returns to once a minute.');
            $this->assertFalse($reporter->due($now + 59));
            $this->assertTrue($reporter->due($now + 60));
        } finally {
            $stub->stop();
        }
    }
}
