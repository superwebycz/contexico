<?php

namespace App\System;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Read-only questions about the environment, in one place so that the checks of contexico:doctor can be tested
 * against a simulated environment. Nothing here changes anything.
 */
class SystemProbe
{
    public function phpVersion(): string
    {
        return PHP_VERSION;
    }

    public function extensionLoaded(string $name): bool
    {
        return extension_loaded($name);
    }

    public function ini(string $name): string
    {
        return (string) ini_get($name);
    }

    /**
     * @return array{ok: bool, version: string|null, error: string|null}
     */
    public function database(): array
    {
        try {
            return ['ok' => true, 'version' => self::column(DB::selectOne('select version() as v'), 'v'), 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'version' => null, 'error' => class_basename($e)];
        }
    }

    public function databaseVariable(string $name): ?string
    {
        if (preg_match('/^[a-z_]+$/', $name) !== 1) {
            return null;
        }

        return self::column(DB::selectOne('select @@'.$name.' as v'), 'v');
    }

    public function databaseCollation(): ?string
    {
        return self::column(DB::selectOne('select default_collation_name as c from information_schema.schemata where schema_name = database()'), 'c');
    }

    /**
     * Tables of this database that carry a FULLTEXT index.
     *
     * @return list<string>
     */
    public function fulltextTables(): array
    {
        return array_values(array_unique(array_map(fn (mixed $row) => (string) self::column($row, 't'), DB::select("select table_name as t from information_schema.statistics where table_schema = database() and index_type = 'FULLTEXT'"))));
    }

    /**
     * Sampled rows the FULLTEXT indexes do not find (an index left stale after a crash of the database server).
     *
     * @return array{sampled: int, missing: int, tables: list<string>}
     */
    public function fulltextMisses(): array
    {
        return app(FulltextFreshness::class)->check();
    }

    /**
     * @return list<string>
     */
    public function pendingMigrations(): array
    {
        $migrator = app('migrator');
        $files = array_keys($migrator->getMigrationFiles([database_path('migrations')]));

        if (! $migrator->repositoryExists()) {
            return $files;
        }

        return array_values(array_diff($files, $migrator->getRepository()->getRan()));
    }

    public function isWritable(string $path): bool
    {
        return is_dir($path) && is_writable($path);
    }

    public function isReadableDirectory(string $path): bool
    {
        return is_dir($path) && is_readable($path);
    }

    public function freeBytes(string $path): ?float
    {
        $free = is_dir($path) ? @disk_free_space($path) : false;

        return $free === false ? null : (float) $free;
    }

    public function binaryAvailable(string $binary): bool
    {
        return str_contains($binary, '/') ? is_executable($binary) : (new ExecutableFinder)->find($binary) !== null;
    }

    /**
     * @return list<string>
     */
    public function tesseractLanguages(string $binary): array
    {
        $process = new Process([$binary, '--list-langs']);
        $process->setTimeout(10);

        try {
            $process->run();
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode("\n", $process->getOutput().$process->getErrorOutput())), fn (string $line) => preg_match('/^[a-z_]{3,}$/', $line) === 1));
    }

    public function configurationCached(): bool
    {
        return app()->configurationIsCached();
    }

    public function routesCached(): bool
    {
        return app()->routesAreCached();
    }

    private static function column(mixed $row, string $name): ?string
    {
        $data = is_object($row) ? get_object_vars($row) : [];

        return isset($data[$name]) && is_scalar($data[$name]) ? (string) $data[$name] : null;
    }
}
