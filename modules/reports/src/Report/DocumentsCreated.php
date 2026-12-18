<?php

namespace Reports\Report;

/**
 * R2 Založené doklady (milestone 20): documents of all states by the time they entered Contexico (created_at) in the
 * periods of the module's zone; type and department as they are now. Rows by period, then type id; tile Celkem.
 */
final class DocumentsCreated
{
    /**
     * @param  array<mixed>  $counts  rows of /stats/documents
     * @param  array<string, mixed>  $params  from, to, bucket, department_id
     * @return array{head: array<string, mixed>, rows: list<array{group: string, row: array<string, mixed>}>}
     */
    public static function compute(array $counts, array $params, string $zone): array
    {
        $rows = [];
        $total = 0;
        foreach ($counts as $count) {
            if (is_array($count) && Calendar::valid($count['period'] ?? null) && is_int($count['document_type_id'] ?? null) && is_int($count['count'] ?? null)) {
                $rows[] = ['period' => $count['period'], 'document_type_id' => $count['document_type_id'], 'count' => $count['count']];
                $total += $count['count'];
            }
        }
        usort($rows, fn (array $a, array $b) => strcmp($a['period'], $b['period']) ?: $a['document_type_id'] <=> $b['document_type_id']);

        return ['head' => ['params' => $params, 'timezone' => $zone, 'tiles' => ['total' => $total]], 'rows' => array_map(fn (array $row) => ['group' => '', 'row' => $row], $rows)];
    }
}
