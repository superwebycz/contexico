<?php

namespace App\Reports;

/**
 * The closed catalogue of reports (milestone 20): what a module computes for the Reporty page, with fixed parameters
 * and the closed schema of its result. The module returns only ids, counts, dates, amounts and states; names, links,
 * labels (cs/en) and the format of numbers, currencies and dates come from the core. A new report is a change of the
 * core, like a new scope.
 *
 * Schema: a string is a scalar type (a trailing "?" allows null), ['object' => [key => schema]] requires exactly these
 * keys ('partial' => true lets them be left out), ['list' => schema, 'max' => n], ['enum' => [...]] (optionally
 * 'nullable' => true), ['nullable' => schema].
 */
final class ReportCatalog
{
    public const OVERDUE_INVOICES = 'overdue_invoices';

    public const DOCUMENTS_CREATED = 'documents_created';

    public const APPROVALS_BY_PERSON = 'approvals_by_person';

    public const KEYS = [self::OVERDUE_INVOICES, self::DOCUMENTS_CREATED, self::APPROVALS_BY_PERSON];

    /**
     * Filter of the table of overdue invoices.
     */
    public const GROUPS = ['all', 'not_submitted', 'in_approval', 'rejected'];

    public const BUCKETS = ['month', 'week', 'day'];

    public const STATES = ['ready', 'computing', 'error'];

    /**
     * Rows of a page of the table (and of one question of the CSV).
     */
    public const PAGE_SIZE = 100;

    /**
     * Errors a module reports in state "error".
     */
    public const ERRORS = ['not_configured', 'core_unreachable', 'failed', 'too_many_rows'];

    /**
     * Tiles of the overdue invoices, in the order of the page.
     */
    public const OVERDUE_TILES = ['overdue', 'not_submitted', 'in_approval', 'rejected', 'due_soon', 'without_date', 'age_1_30', 'age_31_60', 'age_61_90', 'age_over_90'];

    /**
     * Pages of the table the administrator may open: as many as the CSV reads.
     */
    public static function maxPages(): int
    {
        return max(1, (int) ceil((int) config('contexico.reports.csv_max_rows') / self::PAGE_SIZE));
    }

    /**
     * Rules of the parameters the administrator may choose (validated by the core before the module is asked).
     *
     * @return array<string, list<string>>
     */
    public static function rules(string $report): array
    {
        return match ($report) {
            self::OVERDUE_INVOICES => ['group' => ['nullable', 'string', 'in:'.implode(',', self::GROUPS)]],
            self::DOCUMENTS_CREATED => [
                'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
                'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
                'bucket' => ['nullable', 'string', 'in:'.implode(',', self::BUCKETS)],
                'department_id' => ['nullable', 'integer', 'min:1'],
            ],
            default => [
                'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
                'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
                'department_id' => ['nullable', 'integer', 'min:1'],
            ],
        };
    }

    /**
     * The closed schema of the data of a result.
     *
     * @return array<string, mixed>
     */
    public static function schema(string $report): array
    {
        $rows = fn (array $row) => ['list' => ['object' => $row], 'max' => self::PAGE_SIZE];

        return match ($report) {
            self::OVERDUE_INVOICES => ['object' => [
                'config' => ['object' => ['document_type_id' => 'id', 'date_field' => 'key', 'value_field' => 'key?', 'days_ahead' => 'id', 'timezone' => 'timezone']],
                'tiles' => ['object' => array_fill_keys(self::OVERDUE_TILES, ['object' => [
                    'count' => 'count',
                    'sums' => ['list' => ['object' => ['currency' => 'currency?', 'value' => 'decimal']], 'max' => 40],
                    'without_amount' => 'count',
                ]])],
                'rows' => $rows([
                    'document_id' => 'id',
                    'department_id' => 'id',
                    'status' => ['enum' => ['draft', 'in_approval', 'rejected']],
                    'date' => 'date',
                    'days_overdue' => 'id',
                    'value' => ['nullable' => ['object' => ['value' => 'decimal', 'currency' => 'currency?']]],
                    'approval' => ['nullable' => ['object' => [
                        'level_order' => 'id', 'levels' => 'id', 'activated_at' => 'datetime?', 'approver_ids' => ['list' => 'id', 'max' => 50],
                        'decided_by_id' => 'id?', 'decided_at' => 'datetime?',
                    ], 'partial' => true]],
                ]),
                'total_rows' => 'count',
            ]],
            self::DOCUMENTS_CREATED => ['object' => [
                'params' => ['object' => ['from' => 'date', 'to' => 'date', 'bucket' => ['enum' => self::BUCKETS], 'department_id' => 'id?']],
                'timezone' => 'timezone',
                'tiles' => ['object' => ['total' => 'count']],
                'rows' => $rows(['period' => 'date', 'document_type_id' => 'id', 'count' => 'count']),
                'total_rows' => 'count',
            ]],
            default => ['object' => [
                'params' => ['object' => ['from' => 'date', 'to' => 'date', 'department_id' => 'id?']],
                'timezone' => 'timezone',
                'tiles' => ['object' => ['decisions' => 'count', 'approved' => 'count', 'rejected' => 'count', 'avg_seconds' => 'seconds?']],
                'rows' => $rows(['user_id' => 'id', 'approved' => 'count', 'rejected' => 'count', 'total' => 'count', 'avg_seconds' => 'seconds?', 'max_seconds' => 'seconds?']),
                'total_rows' => 'count',
            ]],
        };
    }
}
