<?php

namespace Reports\Tests\Report;

use PHPUnit\Framework\TestCase;
use Reports\Contexico\ContexicoApi;
use Reports\Contexico\ContexicoException;
use Reports\Contexico\Pacer;
use Reports\Http\TransportException;
use Reports\Report\Computer;
use Reports\Report\ReportError;
use Reports\Store\Store;
use Reports\Tests\Support\FakeTransport;
use Reports\Tests\Support\Fixtures;

final class ComputerTest extends TestCase
{
    private const SETTINGS = ['invoice_type' => Fixtures::INVOICE_CODE, 'date_field' => 'due_date', 'value_field' => 'amount_due', 'days_ahead' => 7, 'timezone' => 'Europe/Prague'];

    private Store $store;

    protected function setUp(): void
    {
        $this->store = new Store(':memory:');
    }

    private function computer(FakeTransport $transport): Computer
    {
        return new Computer(new ContexicoApi($transport, 'http://contexico.test', 'token', new Pacer(0.0)), $this->store);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function error(FakeTransport $transport, string $report = 'overdue_invoices', array $settings = self::SETTINGS): string
    {
        try {
            $this->computer($transport)->compute($report, ['from' => '2026-11-01', 'to' => '2026-11-09', 'bucket' => 'day', 'department_id' => null], $settings, '2026-11-09', Fixtures::NOW);
        } catch (ReportError $e) {
            return $e->error;
        }

        return 'no error';
    }

    public function test_all_pages_of_dated_documents_and_the_catalogue_copy(): void
    {
        $row = fn (int $id, string $date) => ['document_id' => $id, 'status' => 'draft', 'department_id' => 3, 'date' => $date, 'value' => null, 'approval' => null];
        $transport = new FakeTransport(fn (string $path, array $query): array => match (true) {
            $path === '/catalog/document-types' => [200, Fixtures::catalog()],
            ! isset($query['cursor']) => [200, ['data' => [$row(1, '2026-11-01')], 'next_cursor' => 'c2', 'meta' => ['without_date' => ['draft' => 4, 'in_approval' => 0, 'rejected' => 1]]]],
            default => [200, ['data' => [$row(2, '2026-10-01')], 'next_cursor' => null]],
        });

        $result = $this->computer($transport)->compute('overdue_invoices', [], self::SETTINGS, '2026-11-09', Fixtures::NOW);

        $this->assertSame([2, 1], array_map(fn (array $item) => $item['row']['document_id'], $result['rows']));
        $this->assertSame(5, $result['head']['tiles']['without_date']['count']);
        $this->assertSame(['type_id' => '1', 'date_field' => 'due_date', 'date_before' => '2026-11-17', 'status' => 'draft,in_approval,rejected', 'value_field' => 'amount_due', 'limit' => '1000', 'cursor' => 'c2'], $transport->requests[2]['query']);
        $this->assertSame(['fa_sada_reportu', 'sml_sada_reportu'], array_column($this->store->catalog()['types'] ?? [], 'code'));
        $this->assertSame(['key' => 'due_date', 'name' => 'Datum splatnosti', 'data_type' => 'date'], $this->store->catalog()['types'][0]['fields'][1] ?? null);
    }

    public function test_without_an_amount_field_only_counts(): void
    {
        $transport = new FakeTransport(fn (string $path): array => $path === '/catalog/document-types' ? [200, Fixtures::catalog()] : [200, ['data' => [], 'next_cursor' => null, 'meta' => ['without_date' => []]]]);
        $result = $this->computer($transport)->compute('overdue_invoices', [], [...self::SETTINGS, 'value_field' => null], '2026-11-09', Fixtures::NOW);

        $this->assertArrayNotHasKey('value_field', $transport->requests[1]['query']);
        $this->assertNull($result['head']['config']['value_field']);
    }

    public function test_errors_of_the_core_become_errors_of_the_page(): void
    {
        $catalogThen = fn (array $answer) => new FakeTransport(fn (string $path): array => $path === '/catalog/document-types' ? [200, Fixtures::catalog()] : $answer);

        $this->assertSame('not_configured', $this->error($catalogThen([200, []]), 'overdue_invoices', [...self::SETTINGS, 'invoice_type' => 'gone']), 'The invoice type is not in the catalogue.');
        $this->assertSame('not_configured', $this->error($catalogThen([422, ['error' => ['code' => 'validation_failed', 'fields' => ['date_field' => ['x']]]]])));
        $this->assertSame('failed', $this->error($catalogThen([422, ['error' => ['code' => 'validation_failed', 'fields' => ['status' => ['x']]]]])));
        $this->assertSame('too_many_rows', $this->error($catalogThen([422, ['error' => ['code' => 'too_many_rows']]]), 'documents_created'));
        $this->assertSame('failed', $this->error($catalogThen([503, ['error' => ['code' => 'stats_timeout']]]), 'approvals_by_person'), 'Contexico answered; the query was too slow.');
        $this->assertSame('core_unreachable', $this->error($catalogThen([503, '<html>maintenance</html>']), 'approvals_by_person'));
        $this->assertSame('failed', $this->error($catalogThen([403, ['error' => ['code' => 'scope_missing']]]), 'approvals_by_person'));
        $this->assertSame('core_unreachable', $this->error(new FakeTransport(fn () => new TransportException('connect_failed'))));
        $this->assertSame('failed', $this->error($catalogThen([200, ['data' => [['document_id' => 1, 'status' => 'draft', 'department_id' => 1, 'date' => '2026-11-01', 'value' => ['value' => '999999999999999.9999', 'currency' => 'CZK']]], 'next_cursor' => null]])), 'An amount beyond an integer fails, it is never rounded.');
    }

    public function test_an_answer_without_a_list_fails_and_keeps_the_catalogue_copy(): void
    {
        $this->store->saveCatalog([['id' => 1, 'code' => 'fa']], Fixtures::NOW - 60);
        $this->assertSame('failed', $this->error(FakeTransport::paths(['/catalog/document-types' => ['data' => 'nonsense']]), 'documents_created'));
        $this->assertSame(['types' => [['id' => 1, 'code' => 'fa']], 'fetched_at' => Fixtures::NOW - 60], $this->store->catalog(), 'Never replaced by an answer that could not be read.');
        $this->assertSame('failed', $this->error(FakeTransport::paths(['/catalog/document-types' => Fixtures::catalog(), '/stats/documents' => ['maintenance' => true]]), 'documents_created'), 'Never zero totals.');
    }

    public function test_401_is_left_to_the_worker(): void
    {
        $this->expectException(ContexicoException::class);
        $this->error(new FakeTransport(fn () => [401, ['error' => ['code' => 'unauthenticated']]]));
    }
}
