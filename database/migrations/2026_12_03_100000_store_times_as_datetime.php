<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mariadb', 'mysql'], true)) {
            return;
        }
        $columns = collect(DB::select("SELECT c.TABLE_NAME AS name, c.COLUMN_NAME AS col, c.IS_NULLABLE AS nullable, c.DATETIME_PRECISION AS `precision`, c.COLUMN_DEFAULT AS `default`, c.COLUMN_COMMENT AS comment FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE' WHERE c.TABLE_SCHEMA = DATABASE() AND (c.DATA_TYPE = 'timestamp' OR (c.DATA_TYPE = 'datetime' AND (LOWER(COALESCE(c.COLUMN_DEFAULT, '')) LIKE 'current_timestamp%' OR LOWER(c.EXTRA) LIKE '%on update%'))) ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION"));
        if ($columns->isEmpty()) {
            return;
        }
        $session = DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS seconds, @@SESSION.time_zone AS zone');
        DB::statement('SET SESSION lock_wait_timeout = 60');
        try {
            foreach ($columns->groupBy('name') as $table => $list) {
                DB::statement('SET time_zone = @@GLOBAL.time_zone');
                try {
                    DB::statement('ALTER TABLE '.$this->quote((string) $table).' '.$list->map(fn (stdClass $column) => 'MODIFY '.$this->quote((string) $column->col).' '.$this->definition($column))->implode(', '));
                } catch (QueryException $e) {
                    if ((int) ($e->errorInfo[1] ?? 0) === 1205) {
                        throw new RuntimeException("Converting the times stopped: the table {$table} is in use. Stop the Contexico services (queue workers, scheduler, AI worker) and run php artisan migrate again; the tables converted so far stay converted.", 0, $e);
                    }
                    throw $e;
                }
            }
        } finally {
            DB::statement('SET SESSION lock_wait_timeout = '.(int) $session->seconds);
            DB::statement('SET time_zone = '.DB::getPdo()->quote((string) $session->zone));
        }
    }

    public function down(): void {}

    private function quote(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    private function definition(stdClass $column): string
    {
        $precision = (int) $column->precision;
        $nullable = $column->nullable === 'YES';
        $literal = is_string($column->default) ? $column->default : null;
        $sql = ($precision > 0 ? "DATETIME({$precision})" : 'DATETIME').($nullable ? ' NULL' : ' NOT NULL');
        if ($literal !== null && str_starts_with(strtolower($literal), 'current_timestamp')) {
            $sql .= ' DEFAULT (UTC_TIMESTAMP('.($precision > 0 ? $precision : '').'))';
        } elseif ($literal !== null && strtolower($literal) !== 'null') {
            $sql .= ' DEFAULT '.(str_starts_with($literal, "'") ? $literal : DB::getPdo()->quote($literal));
        } elseif ($nullable) {
            $sql .= ' DEFAULT NULL';
        }
        $comment = (string) $column->comment;

        return $comment === '' ? $sql : $sql.' COMMENT '.DB::getPdo()->quote($comment);
    }
};
