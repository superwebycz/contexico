<?php

namespace App\Modules;

use App\Models\Module;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Token usage a module reports about itself (milestone 13): per day (UTC), provider and model, absolute
 * counts that replace the previous report of the same day — the core does not measure or verify them and
 * stores no content, prices or item ids. Kept for RETENTION_DAYS.
 */
class ModuleUsage
{
    public const RETENTION_DAYS = 400;

    public const COUNTERS = ['requests', 'succeeded', 'failed', 'input_tokens', 'output_tokens'];

    /**
     * @param  list<array{date: string, provider: string, model: string, requests: int, succeeded: int, failed: int, input_tokens: int, output_tokens: int}>  $records
     */
    public function store(Module $module, array $records): int
    {
        $now = Carbon::now();
        $rows = array_map(fn (array $record) => ['module_id' => $module->id, 'date' => $record['date'], 'provider' => $record['provider'], 'model' => $record['model'],
            ...array_map('intval', array_intersect_key($record, array_flip(self::COUNTERS))), 'updated_at' => $now], $records);
        DB::table('module_usage')->upsert($rows, ['module_id', 'date', 'provider', 'model'], [...self::COUNTERS, 'updated_at']);

        return count($rows);
    }

    /**
     * Totals for today, the last 7 and 30 days (UTC, today included) and the rows of the chosen period.
     *
     * @return array{reported_at: string|null, totals: array<string, array<string, int>>, rows: list<array<string, mixed>>, from: string, to: string}
     */
    public function summary(Module $module, string $from, string $to): array
    {
        $today = Carbon::now('UTC')->startOfDay();
        $totals = [];
        foreach (['today' => 0, 'last_7_days' => 6, 'last_30_days' => 29] as $name => $days) {
            $sums = DB::table('module_usage')->where('module_id', $module->id)->whereBetween('date', [$today->copy()->subDays($days)->toDateString(), $today->toDateString()])
                ->selectRaw(implode(', ', array_map(fn (string $counter) => "COALESCE(SUM($counter), 0) AS $counter", self::COUNTERS)))->first();
            $totals[$name] = array_map(fn ($value) => (int) $value, array_combine(self::COUNTERS, array_map(fn (string $counter) => ((array) $sums)[$counter] ?? 0, self::COUNTERS)));
        }
        $rows = DB::table('module_usage')->where('module_id', $module->id)->whereBetween('date', [$from, $to])
            ->orderByDesc('date')->orderBy('provider')->orderBy('model')->get(['date', 'provider', 'model', ...self::COUNTERS])
            ->map(fn ($row) => [...(array) $row, ...array_map('intval', array_intersect_key((array) $row, array_flip(self::COUNTERS)))])->all();
        $rows = array_values($rows);
        $reported = DB::table('module_usage')->where('module_id', $module->id)->max('updated_at');

        return ['reported_at' => is_string($reported) ? Carbon::parse($reported)->toJSON() : null, 'totals' => $totals, 'rows' => $rows, 'from' => $from, 'to' => $to];
    }

    public function prune(): int
    {
        return DB::table('module_usage')->where('date', '<', Carbon::now('UTC')->subDays(self::RETENTION_DAYS)->toDateString())->delete();
    }
}
