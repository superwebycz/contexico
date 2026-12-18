<?php

namespace App\Reports;

use App\Models\Module;
use App\Models\User;
use App\Settings\AppSettings;
use App\Settings\Locales;

/**
 * The table of a report as CSV (milestone 20, part A5): read from the module page by page (100 rows, at most 100
 * questions and 10 000 rows — more is cut and the page warns beforehand), only from the state "ready" and the same
 * computed_at, within 30 s overall. Byte order mark; Czech with a semicolon and a decimal comma, English with a comma
 * and a decimal point; ISO dates; an amount in two columns (value, currency); the header from the labels of the core.
 * A text cell starting like a formula (=, +, -, @, tab, CR, LF, also their full-width forms) gets an apostrophe
 * (OWASP CSV injection); every cell is quoted and quotes are doubled.
 */
class ReportCsv
{
    public const FORMULA_STARTS = ['=', '+', '-', '@', "\t", "\r", "\n", '＝', '＋', '－', '＠'];

    public function __construct(private readonly Reports $reports, private readonly ReportNames $names, private readonly AppSettings $settings) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array{ok: true, csv: string, rows: int, truncated: bool}|array{ok: false, error: string, status: int}
     */
    public function build(Module $module, string $report, array $params, ?string $computedAt, User $admin, float $started): array
    {
        $seconds = (float) config('contexico.reports.csv_seconds');
        $questionSeconds = (float) config('contexico.modules.reports_timeout_seconds');
        $maxRows = (int) config('contexico.reports.csv_max_rows');
        $rows = [];
        $data = [];
        $stamp = null;
        $total = 0;

        for ($page = 1; $page <= ReportCatalog::maxPages(); $page++) {
            $remaining = $seconds - (microtime(true) - $started);
            $answer = $this->reports->page($module, $report, $params, $page, false, $remaining);
            if (! $answer['ok']) {
                $late = microtime(true) - $started >= $seconds || ($answer['error'] === 'timeout' && $remaining < $questionSeconds);

                return ['ok' => false, 'error' => $late ? 'export_timeout' : $answer['error'], 'status' => $late ? 503 : 502];
            }
            if (microtime(true) - $started >= $seconds) {
                return ['ok' => false, 'error' => 'export_timeout', 'status' => 503];
            }
            $result = $answer['answer'];
            if ($result['state'] === 'error') {
                return ['ok' => false, 'error' => $result['error'] ?? 'failed', 'status' => 409];
            }
            if ($result['state'] !== 'ready' || $result['data'] === null) {
                return ['ok' => false, 'error' => 'not_ready', 'status' => 409];
            }
            if (($page === 1 && $computedAt !== null && $computedAt !== $result['computed_at']) || ($page > 1 && $result['computed_at'] !== $stamp)) {
                return ['ok' => false, 'error' => 'changed', 'status' => 409];
            }
            if ($page === 1) {
                $stamp = $result['computed_at'];
                $data = $result['data'];
                $total = (int) $data['total_rows'];
            }
            /** @var list<array<string, mixed>> $pageRows */
            $pageRows = $result['data']['rows'];
            array_push($rows, ...$pageRows);
            if ($pageRows === [] || count($rows) >= min($total, $maxRows)) {
                break;
            }
        }
        $rows = array_slice($rows, 0, $maxRows);
        $names = $this->names->of($report, $data, $rows, $admin);
        $locale = $this->settings->defaultLocale();
        $separator = self::separator($locale);
        $decimal = self::decimalSeparator($locale);

        $lines = [self::line(self::header($report), $separator)];
        foreach ($rows as $row) {
            $lines[] = self::line(self::cells($report, $row, $names, $decimal), $separator);
        }

        return ['ok' => true, 'csv' => "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n", 'rows' => count($rows), 'truncated' => $total > count($rows)];
    }

    /**
     * A text cell that a spreadsheet would read as a formula gets an apostrophe in front.
     */
    public static function text(string $value): string
    {
        foreach (self::FORMULA_STARTS as $start) {
            if (str_starts_with($value, $start)) {
                return "'".$value;
            }
        }

        return $value;
    }

    /**
     * A decimal string of the module (four places) as a number of the CSV: at least two places, the separator of the
     * language.
     */
    public static function number(string $decimal, string $separator): string
    {
        $trimmed = (string) preg_replace('/(\.\d\d\d*?)0+$/', '$1', $decimal);

        return str_replace('.', $separator, $trimmed);
    }

    public static function separator(string $locale): string
    {
        return Locales::format('csv_separator', $locale);
    }

    private static function decimalSeparator(string $locale): string
    {
        return Locales::format('decimal', $locale);
    }

    /**
     * @param  list<array{0: string, 1: bool}>  $cells  value and whether it is text
     */
    private static function line(array $cells, string $separator): string
    {
        return implode($separator, array_map(fn (array $cell) => '"'.str_replace('"', '""', $cell[1] ? self::text($cell[0]) : $cell[0]).'"', $cells));
    }

    /**
     * @return list<array{0: string, 1: bool}>
     */
    private static function header(string $report): array
    {
        $columns = match ($report) {
            ReportCatalog::OVERDUE_INVOICES => ['document_id', 'document', 'department', 'status', 'waiting', 'due_date', 'days_overdue', 'amount', 'currency'],
            ReportCatalog::DOCUMENTS_CREATED => ['period', 'type', 'count'],
            default => ['approver', 'approved', 'rejected', 'total', 'avg_hours', 'max_hours'],
        };

        return array_map(fn (string $column) => [(string) __('dms.reports.columns.'.$column), true], $columns);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $names
     * @return list<array{0: string, 1: bool}>
     */
    private static function cells(string $report, array $row, array $names, string $decimal): array
    {
        $user = function (mixed $id) use ($names): string {
            $person = is_int($id) ? ($names['users'][$id] ?? null) : null;

            return $person === null ? (string) __('dms.reports.unknown_user') : $person['name'].($person['active'] ? '' : ' ('.__('dms.reports.deactivated').')');
        };
        $department = fn (mixed $id) => is_int($id) ? (string) ($names['departments'][$id] ?? __('dms.audit.deleted_record')) : '';

        if ($report === ReportCatalog::OVERDUE_INVOICES) {
            $document = $names['documents'][(int) $row['document_id']] ?? null;
            $approval = is_array($row['approval'] ?? null) ? $row['approval'] : [];
            $waiting = match ($row['status']) {
                'in_approval' => (string) __('dms.reports.waiting_at', ['level' => $approval['level_order'] ?? '?', 'levels' => $approval['levels'] ?? '?', 'names' => implode(', ', array_map($user, (array) ($approval['approver_ids'] ?? []))), 'since' => is_string($approval['activated_at'] ?? null) ? substr($approval['activated_at'], 0, 10) : '–']),
                'rejected' => (string) __('dms.reports.rejected_by', ['name' => $user($approval['decided_by_id'] ?? null), 'date' => is_string($approval['decided_at'] ?? null) ? substr($approval['decided_at'], 0, 10) : '–']),
                default => '',
            };
            $value = is_array($row['value'] ?? null) ? $row['value'] : null;

            return [
                [(string) $row['document_id'], false],
                [$document === null ? (string) __('dms.reports.not_available') : $document['name'], true],
                [$department($row['department_id']), true],
                [(string) __('dms.documents.statuses.'.$row['status']), true],
                [$waiting, true],
                [(string) $row['date'], false],
                [(string) $row['days_overdue'], false],
                [$value === null ? '' : self::number((string) $value['value'], $decimal), false],
                [$value === null ? '' : (string) ($value['currency'] ?? ''), true],
            ];
        }
        if ($report === ReportCatalog::DOCUMENTS_CREATED) {
            $type = $names['types'][(int) $row['document_type_id']] ?? null;

            return [[(string) $row['period'], false], [$type === null ? (string) __('dms.audit.deleted_record') : (string) $type['name'], true], [(string) $row['count'], false]];
        }
        $hours = fn (mixed $seconds) => is_int($seconds) || is_float($seconds) ? str_replace('.', $decimal, number_format($seconds / 3600, 2, '.', '')) : '';

        return [[$user($row['user_id']), true], [(string) $row['approved'], false], [(string) $row['rejected'], false], [(string) $row['total'], false], [$hours($row['avg_seconds']), false], [$hours($row['max_seconds']), false]];
    }
}
