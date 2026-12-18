<?php

namespace Reports\Report;

use Reports\Contexico\ContexicoApi;
use Reports\Contexico\ContexicoException;
use Reports\Store\Store;

/**
 * Computes a report from the summary statistics of Contexico — the one service of the worker and of "bin/reports run"
 * (the CLI shows exactly what the page shows). Every computation starts by refreshing the copy of the catalogue.
 * Errors of the core become the errors of the page: 422 too_many_rows → too_many_rows, a due date or amount field
 * that is not a date / amount or number in any version → not_configured, 503 stats_timeout (Contexico answered, the
 * query was too slow) → failed, no answer or another 5xx → core_unreachable, the rest → failed. 401 is left to the
 * caller (it deletes the stored data).
 */
final class Computer
{
    public const PAGE = 1000;

    public function __construct(private readonly ContexicoApi $api, private readonly Store $store) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function refreshCatalog(int $now): array
    {
        $types = CatalogCopy::fromApi($this->api->documentTypes());
        $this->store->saveCatalog($types, $now);

        return $types;
    }

    /**
     * @param  array<string, mixed>  $params  resolved parameters (Params::resolve)
     * @param  array<string, mixed>  $settings  ReportSettings::relevant()
     * @return array{head: array<string, mixed>, rows: list<array{group: string, row: array<string, mixed>}>}
     *
     * @throws ReportError
     * @throws ContexicoException with status 401
     */
    public function compute(string $report, array $params, array $settings, string $asOf, int $now): array
    {
        try {
            $types = $this->refreshCatalog($now);
            $zone = (string) ($settings['timezone'] ?? 'UTC');

            return match ($report) {
                Params::OVERDUE => $this->overdue($types, $settings, $asOf, $zone),
                Params::CREATED => DocumentsCreated::compute($this->api->documents(self::query(['from' => $params['from'], 'to' => $params['to'], 'tz' => $zone, 'bucket' => $params['bucket'], 'department_id' => $params['department_id'] ?? null])), self::shape($params, ['from', 'to', 'bucket', 'department_id']), $zone),
                default => ApprovalsByPerson::compute($this->api->decisions(self::query(['from' => $params['from'], 'to' => $params['to'], 'tz' => $zone, 'department_id' => $params['department_id'] ?? null])), self::shape($params, ['from', 'to', 'department_id']), $zone),
            };
        } catch (ContexicoException $e) {
            if ($e->status === 401) {
                throw $e;
            }

            throw new ReportError(match (true) {
                $e->errorCode === 'too_many_rows' => 'too_many_rows',
                $e->status === 422 && $report === Params::OVERDUE && array_intersect($e->fields, ['date_field', 'value_field']) !== [] => 'not_configured',
                $e->errorCode === 'stats_timeout' => 'failed',
                $e->unreachable() => 'core_unreachable',
                default => 'failed',
            }, 'contexico '.$e->status.' '.$e->errorCode);
        } catch (\OverflowException) {
            throw new ReportError('failed', 'amount_overflow');
        }
    }

    /**
     * @param  list<array<string, mixed>>  $types
     * @param  array<string, mixed>  $settings
     * @return array{head: array<string, mixed>, rows: list<array{group: string, row: array<string, mixed>}>}
     */
    private function overdue(array $types, array $settings, string $asOf, string $zone): array
    {
        $type = CatalogCopy::type($types, is_string($settings['invoice_type'] ?? null) ? $settings['invoice_type'] : null);
        $dateField = $settings['date_field'] ?? null;
        $valueField = is_string($settings['value_field'] ?? null) ? $settings['value_field'] : null;
        if ($type === null || ! is_string($dateField)) {
            throw new ReportError('not_configured', 'invoice type not in the catalogue');
        }
        $days = (int) ($settings['days_ahead'] ?? 7);
        $query = self::query(['type_id' => $type['id'], 'date_field' => $dateField, 'date_before' => Calendar::addDays($asOf, $days + 1), 'status' => implode(',', OverdueInvoices::STATUSES), 'value_field' => $valueField, 'limit' => self::PAGE]);

        $documents = [];
        $withoutDate = null;
        $cursor = null;
        do {
            $page = $this->api->datedDocuments($cursor === null ? $query : [...$query, 'cursor' => $cursor]);
            $withoutDate ??= $page['without_date'];
            array_push($documents, ...array_values(array_filter($page['data'], 'is_array')));
            $cursor = $page['next_cursor'];
        } while ($cursor !== null);

        return OverdueInvoices::compute($documents, $withoutDate ?? [], $asOf, ['document_type_id' => $type['id'], 'date_field' => $dateField, 'value_field' => $valueField, 'days_ahead' => $days, 'timezone' => $zone]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string|int>
     */
    private static function query(array $values): array
    {
        return array_filter($values, fn ($value) => is_string($value) || is_int($value));
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function shape(array $params, array $keys): array
    {
        $shaped = [];
        foreach ($keys as $key) {
            $shaped[$key] = $params[$key] ?? null;
        }

        return $shaped;
    }
}
