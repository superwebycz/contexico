<?php

namespace App\Http\Controllers\Ext;

use App\ExtApi\Cursor;
use App\ExtApi\ExtApiException;
use App\ExtApi\Stats\DatedDocuments;
use App\ExtApi\Stats\Decisions;
use App\ExtApi\Stats\DocumentCounts;
use App\Http\Controllers\Controller;
use App\Reports\TimeBuckets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Summary statistics for modules with stats:read (milestone 20): three narrow questions over the live tables, answered
 * only with ids, counts, dates and amounts — never names, texts, e-mails or attachments. The module that asks them
 * shows the results only to the administrator (Reporty), which is why a client sees the whole system here.
 */
class StatsController extends Controller
{
    public function documents(Request $request, DocumentCounts $counts): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'tz' => ['required', 'string', 'max:64'],
            'bucket' => ['required', Rule::in(array_keys(TimeBuckets::LIMITS))],
            'department_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $zone = self::zone($data['tz']);
        $bucket = (string) $data['bucket'];
        if (TimeBuckets::count($data['from'], $data['to'], $bucket) > TimeBuckets::LIMITS[$bucket]) {
            throw ValidationException::withMessages(['to' => 'At most '.TimeBuckets::LIMITS[$bucket].' periods of a '.$bucket.'.']);
        }

        return response()->json(['data' => $counts->count($data['from'], $data['to'], $zone, $bucket, isset($data['department_id']) ? (int) $data['department_id'] : null)]);
    }

    public function decisions(Request $request, Decisions $decisions): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'tz' => ['required', 'string', 'max:64'],
            'department_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $zone = self::zone($data['tz']);
        if (TimeBuckets::days($data['from'], $data['to']) > TimeBuckets::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => 'At most '.TimeBuckets::MAX_DAYS.' days.']);
        }

        return response()->json(['data' => $decisions->count($data['from'], $data['to'], $zone, isset($data['department_id']) ? (int) $data['department_id'] : null)]);
    }

    public function datedDocuments(Request $request, DatedDocuments $documents): JsonResponse
    {
        $data = $request->validate([
            'type_id' => ['required', 'integer', 'min:1'],
            'date_field' => ['required', 'string', 'regex:'.DatedDocuments::KEY_PATTERN],
            'date_before' => ['nullable', 'string', 'max:10'],
            'date_from' => ['nullable', 'string', 'max:10'],
            'date_to' => ['nullable', 'string', 'max:10'],
            'status' => ['nullable', 'string', 'max:100'],
            'value_field' => ['nullable', 'string', 'regex:'.DatedDocuments::KEY_PATTERN],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.DatedDocuments::MAX_LIMIT],
            'cursor' => ['nullable', 'string', 'max:40'],
        ]);
        $statuses = isset($data['status']) ? array_values(array_unique(explode(',', (string) $data['status']))) : DatedDocuments::STATUSES;
        if (array_diff($statuses, DatedDocuments::STATUSES) !== []) {
            throw ValidationException::withMessages(['status' => 'A comma-separated list of draft, in_approval, approved, rejected.']);
        }
        $dates = DatedDocuments::dates($data['date_before'] ?? null, $data['date_from'] ?? null, $data['date_to'] ?? null);
        $after = Cursor::decode($data['cursor'] ?? null);

        $page = $documents->rows((int) $data['type_id'], (string) $data['date_field'], $dates, $statuses, isset($data['value_field']) ? (string) $data['value_field'] : null, $after, (int) ($data['limit'] ?? DatedDocuments::MAX_LIMIT), $after === null);

        return response()->json([
            'data' => $page['rows'],
            'next_cursor' => $page['next'] === null ? null : Cursor::encode($page['next']),
            ...($page['without_date'] === null ? [] : ['meta' => ['without_date' => $page['without_date']]]),
        ]);
    }

    private static function zone(mixed $zone): string
    {
        if (! TimeBuckets::validZone($zone)) {
            throw new ExtApiException(422, 'invalid_timezone', 'tz must be an IANA time zone, e.g. Europe/Prague.');
        }

        return (string) $zone;
    }
}
