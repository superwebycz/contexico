<?php

namespace App\ExtApi\Stats;

use App\Documents\DocumentAccess;
use App\ExtApi\ExtApiException;
use App\Models\Document;
use App\Reports\TimeBuckets;

/**
 * GET /api/ext/v1/stats/documents (scope stats:read, milestone 20): documents created per period and document type,
 * counted over the live table by created_at (the time a document entered the system), never over the audit. Only ids
 * and counts; more than contexico.stats.max_rows (1 000) rows answer 422 too_many_rows and nothing is cut.
 */
class DocumentCounts
{
    public function __construct(private readonly DocumentAccess $access, private readonly StatementCap $cap) {}

    /**
     * @return list<array{period: string, document_type_id: int, count: int}>
     */
    public function count(string $from, string $to, string $zone, string $bucket, ?int $department): array
    {
        $buckets = TimeBuckets::buckets($from, $to, $zone, $bucket);
        $range = TimeBuckets::range($from, $to, $zone);
        $max = (int) config('contexico.stats.max_rows');
        $bindings = [];
        foreach ($buckets as $index => $bucketRange) {
            array_push($bindings, $bucketRange['to'], $index);
        }

        $query = $this->access->forModule(Document::query())->toBase()
            ->selectRaw('CASE'.str_repeat(' WHEN documents.created_at < ? THEN ?', count($buckets)).' ELSE ? END AS bucket', [...$bindings, count($buckets) - 1])
            ->selectRaw('documents.document_type_id AS document_type_id, COUNT(*) AS documents_count')
            ->where('documents.created_at', '>=', $range['from'])
            ->where('documents.created_at', '<', $range['to'])
            ->when($department !== null, fn ($q) => $q->where('documents.department_id', $department))
            ->groupByRaw('bucket, documents.document_type_id')
            ->orderByRaw('bucket, documents.document_type_id')
            ->limit($max + 1);

        $rows = $this->cap->select($query);
        if (count($rows) > $max) {
            throw new ExtApiException(422, 'too_many_rows', 'More than '.$max.' rows; choose a longer period or a shorter range.');
        }

        return array_map(fn (array $row) => [
            'period' => $buckets[(int) $row['bucket']]['period'],
            'document_type_id' => (int) $row['document_type_id'],
            'count' => (int) $row['documents_count'],
        ], $rows);
    }
}
