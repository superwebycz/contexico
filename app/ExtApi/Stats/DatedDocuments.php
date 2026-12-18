<?php

namespace App\ExtApi\Stats;

use App\Documents\DocumentAccess;
use App\Enums\FieldType;
use App\Models\Currency;
use App\Models\Document;
use App\Models\DocumentTypeField;
use App\Reports\Decimal;
use App\Reports\TimeBuckets;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * GET /api/ext/v1/stats/dated-documents (scope stats:read, milestone 20): documents of one type by the date in one of
 * their fields — only ids, the state, the department, the date, an amount or a number and the progress of the approval;
 * never names, texts, e-mails or attachments. A value counts only in the versions of the type where the key has that
 * type (P-11): the date from a version where the field is a date, the value from a version where it is an amount or a
 * number. A missing, empty or impossible date is "without a date" (meta.without_date on the first page, by state).
 *
 * @phpstan-type Row array{document_id: int, status: string, department_id: int, date: string, value: array{value: string, currency: string|null}|null, approval: array<string, mixed>|null}
 */
class DatedDocuments
{
    public const MAX_LIMIT = 1000;

    public const STATUSES = ['draft', 'in_approval', 'approved', 'rejected'];

    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    private const DATE = 'JSON_UNQUOTE(JSON_EXTRACT(documents.metadata, ?))';

    public function __construct(private readonly DocumentAccess $access, private readonly StatementCap $cap) {}

    /**
     * @param  array{before: string|null, from: string|null, to: string|null}  $dates
     * @param  list<string>  $statuses
     * @return array{rows: list<Row>, next: int|null, without_date: array<string, int>|null}
     */
    public function rows(int $type, string $dateField, array $dates, array $statuses, ?string $valueField, ?int $after, int $limit, bool $firstPage): array
    {
        $fields = DocumentTypeField::query()->where('document_type_id', $type)->whereIn('key', array_values(array_filter([$dateField, $valueField])))->get(['version', 'key', 'data_type']);
        $dateVersions = $fields->filter(fn (DocumentTypeField $field) => $field->key === $dateField && $field->data_type === FieldType::Date)->pluck('version')->map(fn ($version) => (int) $version)->values()->all();
        $dateVersions = array_values($dateVersions);
        if ($dateVersions === []) {
            throw ValidationException::withMessages(['date_field' => 'The field is not a date in any version of the type.']);
        }
        $valueTypes = [];
        if ($valueField !== null) {
            foreach ($fields as $field) {
                if ($field->key === $valueField && in_array($field->data_type, [FieldType::Amount, FieldType::Number], true)) {
                    $valueTypes[(int) $field->version] = $field->data_type;
                }
            }
            if ($valueTypes === []) {
                throw ValidationException::withMessages(['value_field' => 'The field is not an amount or a number in any version of the type.']);
            }
        }

        $path = '$.'.$dateField;
        $valid = '('.self::DATE." REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' AND CAST(".self::DATE.' AS DATE) IS NOT NULL)';
        $query = $this->access->forModule(Document::query())->toBase()
            ->select(['documents.id', 'documents.status', 'documents.department_id', 'documents.type_version'])
            ->selectRaw(self::DATE.' AS date_value', [$path])
            ->when($valueField !== null, fn ($q) => $q->selectRaw('JSON_EXTRACT(documents.metadata, ?) AS value_json, JSON_EXTRACT(documents.metadata, ?) AS amount_value, JSON_EXTRACT(documents.metadata, ?) AS amount_currency', ['$.'.$valueField, '$.'.$valueField.'.value', '$.'.$valueField.'.currency']))
            ->where('documents.document_type_id', $type)
            ->whereIn('documents.status', $statuses)
            ->whereIn('documents.type_version', $dateVersions)
            ->whereRaw($valid, [$path, $path])
            ->when($dates['before'] !== null, fn ($q) => $q->whereRaw(self::DATE.' < ?', [$path, $dates['before']]))
            ->when($dates['before'] === null, fn ($q) => $q->whereRaw(self::DATE.' BETWEEN ? AND ?', [$path, $dates['from'], $dates['to']]))
            ->when($after !== null, fn ($q) => $q->where('documents.id', '>', $after))
            ->orderBy('documents.id')
            ->limit($limit + 1);

        $found = $this->cap->select($query);
        $page = array_slice($found, 0, $limit);
        $currencies = $valueField === null ? [] : array_values(array_map('strval', Currency::query()->pluck('code')->all()));
        $approvals = $this->approvals($page);

        $rows = [];
        foreach ($page as $row) {
            $id = (int) $row['id'];
            $rows[] = [
                'document_id' => $id,
                'status' => (string) $row['status'],
                'department_id' => (int) $row['department_id'],
                'date' => (string) $row['date_value'],
                'value' => $valueField === null ? null : self::value($row, $valueTypes[(int) $row['type_version']] ?? null, $currencies),
                'approval' => $approvals[$id] ?? null,
            ];
        }
        $last = end($rows);

        return [
            'rows' => $rows,
            'next' => count($found) > $limit && $last !== false ? $last['document_id'] : null,
            'without_date' => $firstPage ? $this->withoutDate($type, $statuses, $dateVersions, $valid, $path) : null,
        ];
    }

    /**
     * @param  list<string>  $statuses
     * @param  list<int>  $dateVersions
     * @return array<string, int>
     */
    private function withoutDate(int $type, array $statuses, array $dateVersions, string $valid, string $path): array
    {
        $query = $this->access->forModule(Document::query())->toBase()
            ->selectRaw('documents.status AS status, COUNT(*) AS documents_count')
            ->where('documents.document_type_id', $type)
            ->whereIn('documents.status', $statuses)
            ->where(fn ($q) => $q->whereNotIn('documents.type_version', $dateVersions)->orWhereRaw('NOT COALESCE('.$valid.', FALSE)', [$path, $path]))
            ->groupBy('documents.status');
        $counts = array_fill_keys($statuses, 0);
        foreach ($this->cap->select($query) as $row) {
            $counts[(string) $row['status']] = (int) $row['documents_count'];
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $currencies
     * @return array{value: string, currency: string|null}|null
     */
    private static function value(array $row, ?FieldType $type, array $currencies): ?array
    {
        $number = match ($type) {
            FieldType::Number => is_string($row['value_json'] ?? null) ? Decimal::fromJson($row['value_json']) : null,
            FieldType::Amount => is_string($row['amount_value'] ?? null) ? Decimal::fromJson($row['amount_value']) : null,
            default => null,
        };
        if ($number === null) {
            return null;
        }
        $currency = $type === FieldType::Amount && is_string($row['amount_currency'] ?? null) ? json_decode($row['amount_currency']) : null;

        return ['value' => $number, 'currency' => is_string($currency) && in_array($currency, $currencies, true) ? $currency : null];
    }

    /**
     * The progress of the approval of the page: in approval the active level with its approvers, rejected who rejected
     * and when in the last round.
     *
     * @param  list<array<string, mixed>>  $page
     * @return array<int, array<string, mixed>>
     */
    private function approvals(array $page): array
    {
        $byStatus = fn (string $status) => array_values(array_map(fn (array $row) => (int) $row['id'], array_filter($page, fn (array $row) => $row['status'] === $status)));
        $result = [];

        $waiting = $byStatus('in_approval');
        if ($waiting !== []) {
            $steps = $this->cap->select(DB::table('approval_instances as i')
                ->join('approval_steps as s', 's.approval_instance_id', '=', 'i.id')
                ->selectRaw('i.document_id, s.id AS step_id, s.level_order, s.activated_at, (SELECT COUNT(*) FROM approval_steps AS c WHERE c.approval_instance_id = i.id) AS levels')
                ->whereIn('i.document_id', $waiting)
                ->where('i.status', 'in_progress')
                ->where('s.status', 'active')
                ->orderBy('s.level_order'));
            $approvers = [];
            if ($steps !== []) {
                foreach ($this->cap->select(DB::table('approval_step_approvers')->select(['approval_step_id', 'user_id'])->whereIn('approval_step_id', array_map(fn (array $step) => (int) $step['step_id'], $steps))->orderBy('user_id')) as $approver) {
                    $approvers[(int) $approver['approval_step_id']][] = (int) $approver['user_id'];
                }
            }
            foreach ($steps as $step) {
                $result[(int) $step['document_id']] ??= [
                    'level_order' => (int) $step['level_order'],
                    'levels' => (int) $step['levels'],
                    'activated_at' => self::time($step['activated_at']),
                    'approver_ids' => $approvers[(int) $step['step_id']] ?? [],
                ];
            }
        }

        $rejected = $byStatus('rejected');
        if ($rejected !== []) {
            $steps = $this->cap->select(DB::table('approval_instances as i')
                ->join('approval_steps as s', 's.approval_instance_id', '=', 'i.id')
                ->select(['i.document_id', 's.decided_by', 's.decided_at'])
                ->whereIn('i.document_id', $rejected)
                ->where('i.status', 'rejected')
                ->where('s.status', 'rejected')
                ->orderByDesc('i.round'));
            foreach ($steps as $step) {
                $result[(int) $step['document_id']] ??= ['decided_by_id' => $step['decided_by'] === null ? null : (int) $step['decided_by'], 'decided_at' => self::time($step['decided_at'])];
            }
        }

        return $result;
    }

    private static function time(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value, 'UTC')->toJSON() : null;
    }

    /**
     * The dates of the question: before a day, or from–to (both included).
     *
     * @return array{before: string|null, from: string|null, to: string|null}
     */
    public static function dates(?string $before, ?string $from, ?string $to): array
    {
        $valid = fn (?string $date) => $date === null || TimeBuckets::validDate($date);
        if (! $valid($before) || ! $valid($from) || ! $valid($to) || ($before === null) === ($from === null && $to === null) || ($before === null && ($from === null || $to === null || $from > $to))) {
            throw ValidationException::withMessages(['date_before' => 'Give date_before, or date_from and date_to (YYYY-MM-DD, from not after to).']);
        }

        return ['before' => $before, 'from' => $from, 'to' => $to];
    }
}
