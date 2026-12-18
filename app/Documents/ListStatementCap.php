<?php

namespace App\Documents;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The cap of the statement time of the Dokumenty list with a filter of a field (milestone 23, part A5, U9): a filter of
 * a field is the one condition without an index, so every statement of the answer — the COUNT, the page, the loading of
 * with() and the summaries — runs under the MariaDB session variable max_statement_time, which is put back afterwards
 * (CP-148: SET STATEMENT … FOR covers only one statement). A statement out of time answers 503 filter_timeout and holds
 * the database no longer. M24 (q through narrow()) and M31 use the same run().
 */
class ListStatementCap
{
    /**
     * MariaDB: the statement ran out of max_statement_time.
     */
    private const INTERRUPTED = 1969;

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws FilterTimeoutException
     */
    public function run(Closure $work): mixed
    {
        $connection = DB::connection();
        $previous = (float) ($connection->selectOne('SELECT @@SESSION.max_statement_time AS seconds')->seconds ?? 0);
        $connection->statement('SET SESSION max_statement_time = '.sprintf('%.3F', max(0.001, (float) config('contexico.documents.filter_statement_seconds'))));

        try {
            return $work();
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === self::INTERRUPTED) {
                throw new FilterTimeoutException(previous: $e);
            }

            throw $e;
        } finally {
            $connection->statement('SET SESSION max_statement_time = '.sprintf('%.6F', $previous));
        }
    }
}
