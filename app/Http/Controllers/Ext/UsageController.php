<?php

namespace App\Http\Controllers\Ext;

use App\ExtApi\ClientContext;
use App\ExtApi\ExtApiException;
use App\Http\Controllers\Controller;
use App\Modules\ModuleUsage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * PUT /api/ext/v1/usage (scope usage:write, milestone 13): the module reports its own token usage — absolute
 * counts per day (UTC, at most 2 days back), provider and model; a repeated report replaces the previous one.
 * Counts only: no content, item ids, prices or other fields.
 */
class UsageController extends Controller
{
    public const NAME = '/^[A-Za-z0-9._:\/-]+$/';

    public function __construct(private readonly ModuleUsage $usage) {}

    public function update(Request $request): JsonResponse
    {
        $module = ClientContext::of($request)->module;
        if ($module === null) {
            throw new ExtApiException(404, 'not_found', 'This client has no module.');
        }
        $today = Carbon::now('UTC')->toDateString();
        $number = ['required', 'integer', 'min:0', 'max:1000000000000'];
        $data = $request->validate([
            'records' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'records.*' => ['array:date,provider,model,requests,succeeded,failed,input_tokens,output_tokens'],
            'records.*.date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.Carbon::now('UTC')->subDays(2)->toDateString(), 'before_or_equal:'.$today],
            'records.*.provider' => ['required', 'string', 'max:80', 'regex:'.self::NAME],
            'records.*.model' => ['required', 'string', 'max:80', 'regex:'.self::NAME],
            'records.*.requests' => $number, 'records.*.succeeded' => $number, 'records.*.failed' => $number,
            'records.*.input_tokens' => $number, 'records.*.output_tokens' => $number,
        ]);
        $records = array_values((array) $data['records']);
        $keys = array_map(fn (array $record) => $record['date'].'|'.$record['provider'].'|'.$record['model'], $records);
        if (count($keys) !== count(array_unique($keys))) {
            throw ValidationException::withMessages(['records' => ['Each day, provider and model may appear only once.']]);
        }

        return response()->json(['data' => ['stored' => $this->usage->store($module, $records)]]);
    }
}
