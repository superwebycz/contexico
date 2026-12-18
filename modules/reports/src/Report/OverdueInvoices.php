<?php

namespace Reports\Report;

/**
 * R1 Neschválené faktury po splatnosti (milestone 20). The set: documents of the invoice type in draft, in approval
 * or rejected — never approved. as_of = today in the module's zone; overdue ⇔ due date < as_of (not yet on the due
 * day); days overdue = as_of − due date (≥ 1). Groups: not submitted (draft), in approval, rejected. The main tile and
 * the age bands count not submitted + in approval; rejected has its own sum. "Due within N days" = as_of ≤ due date ≤
 * as_of + N (draft and in approval); "without due date" counts all three states (the core gives only the number).
 * Rows: overdue documents of all three states, by days overdue descending, then id.
 */
final class OverdueInvoices
{
    public const STATUSES = ['draft', 'in_approval', 'rejected'];

    public const GROUP = ['draft' => 'not_submitted', 'in_approval' => 'in_approval', 'rejected' => 'rejected'];

    public const MAX_APPROVERS = 50;

    /**
     * The tiles of the page, in its order, and the age bands (lowest and highest days, null = no upper bound).
     */
    public const AGES = ['age_1_30' => [1, 30], 'age_31_60' => [31, 60], 'age_61_90' => [61, 90], 'age_over_90' => [91, null]];

    /**
     * @param  list<array<string, mixed>>  $documents  rows of /stats/dated-documents with due date before as_of + N + 1
     * @param  array<string, int>  $withoutDate  meta.without_date of the first page
     * @param  array{document_type_id: int, date_field: string, value_field: string|null, days_ahead: int, timezone: string}  $config
     * @return array{head: array<string, mixed>, rows: list<array{group: string, row: array<string, mixed>}>}
     */
    public static function compute(array $documents, array $withoutDate, string $asOf, array $config): array
    {
        $tiles = [];
        foreach (['overdue', 'not_submitted', 'in_approval', 'rejected', 'due_soon', ...array_keys(self::AGES)] as $tile) {
            $tiles[$tile] = new Sums;
        }
        $until = Calendar::addDays($asOf, $config['days_ahead']);
        $rows = [];
        foreach ($documents as $document) {
            $status = $document['status'] ?? null;
            $date = $document['date'] ?? null;
            if (! in_array($status, self::STATUSES, true) || ! Calendar::valid($date) || ! is_int($document['document_id'] ?? null) || ! is_int($document['department_id'] ?? null)) {
                continue;
            }
            $value = self::value($document['value'] ?? null);
            $days = Calendar::diff((string) $date, $asOf);
            if ($days < 1) {
                if ($status !== 'rejected' && $date <= $until) {
                    $tiles['due_soon']->add($value);
                }

                continue;
            }
            $group = self::GROUP[$status];
            $tiles[$group]->add($value);
            if ($status !== 'rejected') {
                $tiles['overdue']->add($value);
                foreach (self::AGES as $tile => [$lowest, $highest]) {
                    if ($days >= $lowest && ($highest === null || $days <= $highest)) {
                        $tiles[$tile]->add($value);
                    }
                }
            }
            $rows[] = ['group' => $group, 'row' => [
                'document_id' => $document['document_id'],
                'department_id' => $document['department_id'],
                'status' => $status,
                'date' => $date,
                'days_overdue' => $days,
                'value' => $value === null ? null : ['value' => Decimal::format($value['value']), 'currency' => $value['currency']],
                'approval' => self::approval($document['approval'] ?? null),
            ]];
        }
        usort($rows, fn (array $a, array $b) => $b['row']['days_overdue'] <=> $a['row']['days_overdue'] ?: $a['row']['document_id'] <=> $b['row']['document_id']);

        $out = [];
        foreach (['overdue', 'not_submitted', 'in_approval', 'rejected', 'due_soon'] as $tile) {
            $out[$tile] = $tiles[$tile]->tile();
        }
        $out['without_date'] = ['count' => array_sum(array_intersect_key($withoutDate, array_flip(self::STATUSES))), 'sums' => [], 'without_amount' => 0];
        foreach (array_keys(self::AGES) as $tile) {
            $out[$tile] = $tiles[$tile]->tile();
        }

        return ['head' => ['config' => $config, 'tiles' => $out], 'rows' => $rows];
    }

    /**
     * @return array{value: int, currency: string|null}|null
     */
    private static function value(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $units = Decimal::units($value['value'] ?? null);
        $currency = $value['currency'] ?? null;

        return $units === null ? null : ['value' => $units, 'currency' => is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : null];
    }

    /**
     * Who the invoice waits for (in approval) or who rejected it (rejected), as the core gave it.
     *
     * @return array<string, mixed>|null
     */
    private static function approval(mixed $approval): ?array
    {
        if (! is_array($approval) || $approval === []) {
            return null;
        }
        $kept = array_intersect_key($approval, array_flip(['level_order', 'levels', 'activated_at', 'approver_ids', 'decided_by_id', 'decided_at']));
        if (isset($kept['approver_ids'])) {
            $kept['approver_ids'] = array_slice(array_values(array_filter((array) $kept['approver_ids'], fn ($id) => is_int($id) && $id > 0)), 0, self::MAX_APPROVERS);
        }

        return $kept;
    }
}
