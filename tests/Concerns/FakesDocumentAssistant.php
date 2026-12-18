<?php

namespace Tests\Concerns;

use App\Models\Document;
use App\Models\User;
use Closure;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The module of the document assistant (milestone 25) answering through Http::fake: the answer is written into the
 * bounded body of ModuleClient, as the socket would write it. By default a summary or an answer of the fake provider;
 * a reply may be an array (JSON), a raw body, "timeout" (cURL "timed out"), "unreachable", or a closure of the decoded
 * request. Every request is kept with its body, signature and timeout.
 */
trait FakesDocumentAssistant
{
    /**
     * @var array<array-key, mixed>|string|Closure(array<string, mixed>): (array<array-key, mixed>|string)|null
     */
    protected array|string|Closure|null $assistantReply = null;

    protected int $assistantStatus = 200;

    /**
     * @var list<array{url: string, body: string, signature: string, timeout: mixed}>
     */
    protected array $assistantSent = [];

    protected function fakeDocumentAssistant(): void
    {
        Http::fake(function (ClientRequest $request, array $options) {
            $this->assistantSent[] = ['url' => $request->url(), 'body' => $request->body(), 'signature' => $request->header('X-Contexico-Signature')[0] ?? '', 'timeout' => $options['timeout'] ?? null];
            $reply = $this->assistantReply ?? fn (array $body) => self::fakeAnswer($body);
            $reply = $reply instanceof Closure ? $reply((array) json_decode($request->body(), true)) : $reply;
            if ($reply === 'timeout' || $reply === 'unreachable') {
                return (Http::failedConnection($reply === 'timeout' ? 'cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received' : 'cURL error 7: Failed to connect to 127.0.0.1 port 9311'))($request);
            }
            $body = is_string($reply) ? $reply : (string) json_encode($reply, JSON_UNESCAPED_UNICODE);
            if ($this->assistantStatus === 200) {
                $options['sink']->write($body);
            }

            return Http::response($body, $this->assistantStatus);
        });
    }

    /**
     * What the fake provider of the AI module answers: a summary, or an answer without citations.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    protected static function fakeAnswer(array $body): array
    {
        return ($body['task'] ?? null) === 'summary'
            ? ['status' => 'ok', 'summary' => 'Faktura za kancelářské potřeby k úhradě do 14. 4.', 'complete' => true, 'leaves' => 'fake']
            : ['status' => 'ok', 'answer' => 'K úhradě je 48 400 Kč.', 'found' => true, 'citations' => [], 'complete' => true, 'leaves' => 'fake'];
    }

    /**
     * @return TestResponse<Response>
     */
    protected function proposeSummary(User $user, Document $document): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/documents/'.$document->id.'/summary-proposal');
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    protected function askAbout(User $user, Document $document, array $body = []): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/documents/'.$document->id.'/questions', ['question' => 'Kolik je k úhradě?', ...$body]);
    }

    /**
     * The request the module got last, decoded.
     *
     * @return array<string, mixed>
     */
    protected function lastAssistantRequest(): array
    {
        $last = array_slice($this->assistantSent, -1)[0] ?? null;
        $this->assertNotNull($last, 'The module was asked.');

        return (array) json_decode($last['body'], true);
    }

    protected function assertNothingLogged(MockInterface $log): void
    {
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log', 'write', 'channel', 'stack', 'build'] as $method) {
            $log->shouldNotHaveReceived($method);
        }
    }

    /**
     * The text is in no row of any table.
     */
    protected function assertNowhereInTheDatabase(string $text): void
    {
        foreach (DB::select('SHOW TABLES') as $row) {
            $table = (string) array_values((array) $row)[0];
            $rows = (string) json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $this->assertStringNotContainsString($text, $rows, "The table $table keeps it.");
        }
    }

    /**
     * The number of rows of every table, to tell that nothing but the audit grew.
     *
     * @return array<string, int>
     */
    protected function rowCounts(): array
    {
        $counts = [];
        foreach (DB::select('SHOW TABLES') as $row) {
            $table = (string) array_values((array) $row)[0];
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
