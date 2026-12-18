<?php

namespace App\ExtApi\Stats;

use App\ExtApi\ExtApiException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Runs a summary query of the statistics under the server's limit of the statement time (MariaDB
 * SET STATEMENT max_statement_time … FOR SELECT, milestone 20). A query that runs out of time answers 503 stats_timeout
 * and holds the database no longer.
 */
class StatementCap
{
    /**
     * MariaDB: the statement ran out of max_statement_time.
     */
    private const INTERRUPTED = 1969;

    /**
     * @param  Builder|EloquentBuilder<*>  $query
     * @return list<array<string, mixed>>
     */
    public function select(Builder|EloquentBuilder $query): array
    {
        $base = $query instanceof EloquentBuilder ? $query->toBase() : $query;
        $seconds = max(0.001, (float) config('contexico.stats.statement_seconds'));

        try {
            return array_values(array_map(fn (object $row) => (array) $row, DB::select('SET STATEMENT max_statement_time='.sprintf('%.3F', $seconds).' FOR '.$base->toSql(), $base->getBindings())));
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === self::INTERRUPTED) {
                throw new ExtApiException(503, 'stats_timeout', 'The summary took too long; ask for a shorter range.');
            }

            throw $e;
        }
    }
}
