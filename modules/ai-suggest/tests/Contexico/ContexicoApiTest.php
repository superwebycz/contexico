<?php

namespace AiSuggest\Tests\Contexico;

use AiSuggest\Contexico\ContexicoApi;
use AiSuggest\Contexico\ContexicoException;
use AiSuggest\Http\CurlTransport;
use AiSuggest\Tests\Support\StubServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContexicoApiTest extends TestCase
{
    private StubServer $stub;

    protected function setUp(): void
    {
        $this->stub = new StubServer;
    }

    protected function tearDown(): void
    {
        $this->stub->stop();
    }

    private function api(): ContexicoApi
    {
        return new ContexicoApi(new CurlTransport([$this->stub->url], 5), $this->stub->url, 'ctx_module-token');
    }

    public function test_reads_catalogue_item_and_text_and_puts_the_suggestion(): void
    {
        $this->stub->respond([
            ['status' => 200, 'body' => ['data' => [['id' => 1, 'code' => 'faktura', 'name' => 'Faktura', 'fields' => []]]]],
            ['status' => 200, 'body' => ['data' => [['id' => 10, 'name' => 'Finanční']]]],
            ['status' => 200, 'body' => ['data' => ['id' => 7, 'status' => 'new', 'rule_suggestion' => null]]],
            ['status' => 200, 'body' => ['data' => ['inbox_item_id' => 7, 'text' => 'Faktura FV-1']]],
            ['status' => 200, 'body' => ['data' => ['inbox_item_id' => 7]]],
            ['status' => 200, 'body' => ['data' => ['scopes' => ['inbox:read']]]],
        ]);
        $api = $this->api();

        $catalog = $api->catalog();
        $this->assertSame(['faktura', 'Finanční'], [$catalog->types[0]['code'], $catalog->departments[0]['name']]);
        $this->assertSame(['id' => 7, 'status' => 'new', 'rule_suggestion' => null], $api->item(7));
        $this->assertSame('Faktura FV-1', $api->text(7));
        $api->putSuggestion(7, ['document_type_id' => 1, 'fields' => []]);
        $this->assertSame(['scopes' => ['inbox:read']], $api->me());

        $requests = $this->stub->requests();
        $this->assertSame(['/api/ext/v1/catalog/document-types', '/api/ext/v1/catalog/departments', '/api/ext/v1/inbox/7', '/api/ext/v1/inbox/7/text', '/api/ext/v1/inbox/7/suggestion', '/api/ext/v1/me'], array_column($requests, 'path'));
        $this->assertSame(['GET', 'GET', 'GET', 'GET', 'PUT', 'GET'], array_column($requests, 'method'));
        $this->assertSame('Bearer ctx_module-token', $requests[0]['headers']['authorization']);
        $this->assertSame(['document_type_id' => 1, 'fields' => []], json_decode($requests[4]['body'], true));
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: bool, 3: bool, 4?: string}>
     */
    public static function statuses(): array
    {
        return [
            'item gone' => [404, 'stale_404', false, true],
            'item no longer new' => [409, 'stale_409', false, true],
            'rate limited' => [429, 'contexico_429', true, false],
            'server error' => [503, 'contexico_503', true, false],
            'token revoked' => [401, 'contexico_401', false, false],
            'invalid suggestion' => [422, 'contexico_422', false, false],
            'text refused by the exclusions' => [403, 'excluded_by_core', false, true, 'item_excluded'],
            'text refused, the rules do not place the item' => [403, 'unclassified_by_core', false, true, 'item_unclassified'],
            'scope missing' => [403, 'contexico_403', false, false, 'scope_missing'],
            'a refusal code with another status' => [422, 'contexico_422', false, false, 'item_excluded'],
        ];
    }

    #[DataProvider('statuses')]
    public function test_errors_are_stale_temporary_or_permanent(int $status, string $code, bool $temporary, bool $stale, string $error = 'x'): void
    {
        $this->stub->respond([['status' => $status, 'body' => ['error' => ['code' => $error]]]]);

        try {
            $this->api()->putSuggestion(7, []);
            $this->fail('Expected an error.');
        } catch (ContexicoException $e) {
            $this->assertSame([$code, $temporary, $stale], [$e->code_, $e->temporary, $e->stale]);
            $this->assertStringNotContainsString('ctx_', $e->getMessage());
        }
    }

    public function test_a_403_without_a_readable_error_code_stays_a_permanent_failure(): void
    {
        foreach (['<html><body>403 Forbidden</body></html>', '', [], ['error' => 'item_excluded'], ['error' => ['code' => 5]], ['code' => 'item_unclassified']] as $body) {
            $this->stub->respond([['status' => 403, 'body' => $body]]);

            try {
                $this->api()->text(7);
                $this->fail('Expected an error.');
            } catch (ContexicoException $e) {
                $this->assertSame(['contexico_403', false, false], [$e->code_, $e->temporary, $e->stale], (string) json_encode($body));
            }
        }
    }

    public function test_unreachable_or_other_addresses(): void
    {
        $down = new ContexicoApi(new CurlTransport(['http://127.0.0.1:9'], 2), 'http://127.0.0.1:9', 't');
        try {
            $down->text(1);
            $this->fail('down');
        } catch (ContexicoException $e) {
            $this->assertSame(['connect_failed', true], [$e->code_, $e->temporary]);
        }

        $elsewhere = new ContexicoApi(new CurlTransport([$this->stub->url], 2), 'https://contexico.example.org', 't');
        try {
            $elsewhere->item(1);
            $this->fail('blocked');
        } catch (ContexicoException $e) {
            $this->assertSame(['blocked_target', false], [$e->code_, $e->temporary]);
        }

        $this->stub->respond([['status' => 200, 'body' => 'not json'], ['status' => 200, 'body' => ['data' => 'x']]]);
        $this->assertSame([], $this->api()->item(1));
        $this->assertSame('', $this->api()->text(1));
    }
}
