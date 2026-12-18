<?php

namespace Reports\Tests\Report;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Reports\Contexico\ContexicoApi;
use Reports\Contexico\Pacer;
use Reports\Report\Computer;
use Reports\Settings\SystemZone;
use Reports\Store\Store;
use Reports\Tests\Support\FakeTransport;
use Reports\Tests\Support\Fixtures;
use Reports\Webhook\ReportsEndpoint;
use Reports\Worker\Worker;

/**
 * The module computes what the core expects (tests/Fixtures/reports/expected.json): the core's answers of the summary
 * statistics go in, the whole way of a question goes through — the page asks, serve queues the job, the worker
 * computes and stores it, serve answers — and the data of the answer equals the expected result R1–R3. The questions
 * the module asks are the ones the core's ExtStatsTest checks: every case of the set for R2 and R3 (months in two
 * zones, both clock changes, clipped weeks, a department), the case of R1 (the other one asks date_from and date_to,
 * which the module does not use).
 */
final class ExpectedResultsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function reports(): array
    {
        return ['R1' => ['overdue_invoices', 'dated_documents', 0], 'R2' => ['documents_created', 'documents', 0], 'R3' => ['approvals_by_person', 'decisions', 0]];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function questions(): array
    {
        $questions = [];
        foreach (['documents' => 'documents_created', 'decisions' => 'approvals_by_person'] as $stats => $report) {
            foreach (Fixtures::expected()['stats'][$stats] as $case => $answer) {
                $questions[$stats.' '.$case.': '.$answer['case']] = [$report, $stats, $case];
            }
        }

        return $questions;
    }

    #[DataProvider('reports')]
    public function test_the_module_computes_the_expected_result(string $report, string $stats, int $case): void
    {
        $expected = Fixtures::expected();
        [$ready, $asked] = $this->ask($report, $stats, $case, $expected['reports'][$report]['params'], Fixtures::settings());

        $this->assertSame(['ready', null, $expected['as_of']], [$ready['state'], $ready['error'], $ready['as_of']]);
        $this->assertSame($expected['reports'][$report]['data'], $ready['data']);
        $query = array_map('strval', $expected['stats'][$stats][$case]['query']);
        $this->assertSame($query, array_intersect_key($asked, $query), 'The module asks exactly the question of the set.');
        $this->assertSame([], array_diff_key($asked, $query, ['limit' => true]));
    }

    #[DataProvider('questions')]
    public function test_the_module_asks_every_question_of_the_set(string $report, string $stats, int $case): void
    {
        $answer = Fixtures::expected()['stats'][$stats][$case];
        $params = array_diff_key($answer['query'], ['tz' => true]);
        [$ready, $asked] = $this->ask($report, $stats, $case, $params, [...Fixtures::settings(), 'timezone' => $answer['query']['tz']]);

        $query = array_map('strval', $answer['query']);
        ksort($query);
        ksort($asked);
        $this->assertSame($query, $asked, 'The module asks exactly the question of the set.');
        $this->assertSame('ready', $ready['state']);
        $keys = $report === 'documents_created' ? ['from' => null, 'to' => null, 'bucket' => null, 'department_id' => null] : ['from' => null, 'to' => null, 'department_id' => null];
        $this->assertSame([...$keys, ...$params], $ready['data']['params']);
        $this->assertSame($answer['query']['tz'], $ready['data']['timezone']);
        $this->assertSame(array_sum(array_column($answer['data'], 'count')), $ready['data']['tiles'][$report === 'documents_created' ? 'total' : 'decisions']);
    }

    /**
     * The whole way of one question; the answer of serve and the query of the one /stats request.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $settings
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function ask(string $report, string $stats, int $case, array $params, array $settings): array
    {
        $answer = Fixtures::expected()['stats'][$stats][$case];
        $transport = new FakeTransport(fn (string $path, array $query): array => match ($path) {
            '/catalog/document-types' => [200, Fixtures::catalog()],
            '/stats/'.str_replace('_', '-', $stats) => [200, ['data' => $answer['data'], ...($stats === 'dated_documents' ? ['next_cursor' => null, 'meta' => ['without_date' => $answer['without_date']]] : [])]],
            default => [404, ['error' => ['code' => 'not_found']]],
        });
        $store = new Store(':memory:');
        $endpoint = new ReportsEndpoint($store, new SystemZone);
        $worker = new Worker($store, fn () => new Computer(new ContexicoApi($transport, 'http://contexico.test', 'token', new Pacer(0.0)), $store));
        $question = ['report' => $report, 'params' => $params, 'page' => 1, 'page_size' => 100, 'refresh' => false, 'settings' => $settings];

        $this->assertSame('computing', $endpoint->result($question, Fixtures::NOW)['state']);
        $this->assertNotNull($worker->runOnce(Fixtures::NOW + 1));
        $ready = $endpoint->result($question, Fixtures::NOW + 2);
        $asked = array_values(array_filter($transport->requests, fn (array $request) => str_starts_with($request['path'], '/stats/')));
        $this->assertCount(1, $asked);
        $this->assertSame('/catalog/document-types', $transport->requests[0]['path'], 'Every job starts with the catalogue.');

        return [$ready, $asked[0]['query']];
    }
}
