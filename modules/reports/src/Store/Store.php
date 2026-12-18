<?php

namespace Reports\Store;

use PDO;

/**
 * The module's own SQLite file (REPORTS_DATA_DIR/reports.sqlite, WAL), separate from the Contexico database. It holds
 * only ids, dates, amounts and counts of the computed results, a copy of the document types (names and fields, for
 * the choices of the settings), the queue of jobs and a few states — never names, texts or e-mails of documents or
 * people. "serve" reads results and adds jobs; the worker computes them. Deleted on a 401 of Contexico and by
 * "bin/reports purge".
 *
 * Jobs: queued → running → done | failed. One queued job per fingerprint (deduplication) and never two running; Obnovit
 * while a job of the same fingerprint runs queues one more after it. The file and its -wal and -shm files are readable
 * only by the module's user (0600), also in a directory that others may read.
 */
final class Store
{
    public const CATALOG = 'catalog';

    public const INIT_ATTEMPTS = 20;

    /**
     * Results and finished jobs are kept this long (the results of a slot are replaced by every new one).
     */
    public const RESULT_RETENTION_DAYS = 7;

    public const JOB_RETENTION_DAYS = 1;

    private PDO $pdo;

    public function __construct(string $path, int $busyMilliseconds = 5000)
    {
        if ($path !== ':memory:' && ! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        if ($path !== ':memory:' && ! is_file($path)) {
            touch($path);
            chmod($path, 0600);
        }
        $this->pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->pdo->exec('PRAGMA busy_timeout = '.max(1, $busyMilliseconds));
        for ($attempt = 1; ; $attempt++) {
            try {
                $this->initialize($path !== ':memory:');

                break;
            } catch (\PDOException $e) {
                if ($attempt >= self::INIT_ATTEMPTS || preg_match('/locked|busy/i', $e->getMessage()) !== 1) {
                    throw $e;
                }
                usleep(50_000 * $attempt);
            }
        }
    }

    public static function inDirectory(string $directory, int $busyMilliseconds = 5000): self
    {
        return new self(rtrim($directory, '/').'/reports.sqlite', $busyMilliseconds);
    }

    /**
     * Creates the schema (idempotent); serve and worker may start at the same moment on a new file.
     */
    private function initialize(bool $file): void
    {
        if ($file) {
            $this->pdo->exec('PRAGMA journal_mode = WAL');
        }
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kind TEXT NOT NULL,
            fingerprint TEXT NOT NULL,
            slot TEXT NOT NULL,
            report TEXT NOT NULL,
            params TEXT NOT NULL,
            settings TEXT NOT NULL,
            as_of TEXT NOT NULL,
            status TEXT NOT NULL,
            error TEXT,
            created_at INTEGER NOT NULL,
            started_at INTEGER,
            finished_at INTEGER
        )');
        $this->pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS jobs_queued ON jobs (fingerprint) WHERE status = 'queued'");
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS jobs_queue ON jobs (status, id)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS results (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            slot TEXT NOT NULL,
            fingerprint TEXT NOT NULL,
            report TEXT NOT NULL,
            as_of TEXT NOT NULL,
            computed_at INTEGER NOT NULL,
            head TEXT NOT NULL
        )');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS results_fingerprint ON results (fingerprint, computed_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS results_slot ON results (slot, computed_at)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS result_rows (
            result_id INTEGER NOT NULL,
            position INTEGER NOT NULL,
            grp TEXT NOT NULL,
            row TEXT NOT NULL,
            PRIMARY KEY (result_id, position)
        )');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS result_rows_group ON result_rows (result_id, grp, position)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS catalog (id INTEGER PRIMARY KEY CHECK (id = 1), types TEXT NOT NULL, fetched_at INTEGER NOT NULL)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS state (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    }

    /**
     * Adds a job unless the same fingerprint is already queued (a running one does not count: its data may be older).
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $settings
     * @return bool false = deduplicated
     */
    public function enqueue(string $kind, string $fingerprint, string $slot, string $report, array $params, array $settings, string $asOf, int $now): bool
    {
        $statement = $this->pdo->prepare("INSERT OR IGNORE INTO jobs (kind, fingerprint, slot, report, params, settings, as_of, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'queued', ?)");
        $statement->execute([$kind, $fingerprint, $slot, $report, self::json($params), self::json($settings), $asOf, $now]);

        return $statement->rowCount() === 1;
    }

    public function pending(string $fingerprint): bool
    {
        $statement = $this->pdo->prepare("SELECT 1 FROM jobs WHERE fingerprint = ? AND status IN ('queued', 'running') LIMIT 1");
        $statement->execute([$fingerprint]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * The newest job of a fingerprint (to tell a failure).
     */
    public function lastJob(string $fingerprint): ?Job
    {
        $statement = $this->pdo->prepare('SELECT * FROM jobs WHERE fingerprint = ? ORDER BY id DESC LIMIT 1');
        $statement->execute([$fingerprint]);
        $row = $statement->fetch();

        return is_array($row) ? Job::fromRow($row) : null;
    }

    /**
     * Takes the oldest queued job — only when no job is running (one job at a time, also with two workers).
     */
    public function claim(int $now): ?Job
    {
        $queued = $this->pdo->query("SELECT 1 FROM jobs WHERE status = 'queued' LIMIT 1");
        if ($queued === false || $queued->fetchColumn() === false) {
            return null;
        }
        $queued->closeCursor();
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $running = $this->pdo->query("SELECT 1 FROM jobs WHERE status = 'running' LIMIT 1");
            $row = $running !== false && $running->fetchColumn() !== false ? null : ($this->pdo->query("SELECT * FROM jobs WHERE status = 'queued' ORDER BY id LIMIT 1") ?: null)?->fetch();
            if (is_array($row)) {
                $this->pdo->prepare("UPDATE jobs SET status = 'running', started_at = ? WHERE id = ?")->execute([$now, $row['id']]);
                $row['status'] = 'running';
            }
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');

            throw $e;
        }

        return is_array($row) ? Job::fromRow($row) : null;
    }

    /**
     * @param  'done'|'failed'  $status
     */
    public function finish(int $id, string $status, ?string $error, int $now): void
    {
        $this->pdo->prepare('UPDATE jobs SET status = ?, error = ?, finished_at = ? WHERE id = ?')->execute([$status, $error, $now, $id]);
    }

    /**
     * Back to the queue (the worker stopped in the middle).
     */
    public function requeue(int $id): void
    {
        $this->pdo->prepare("UPDATE jobs SET status = 'queued', started_at = NULL WHERE id = ?")->execute([$id]);
    }

    /**
     * Jobs left running by a worker that stopped (crash, restart) go back to the queue; called by the worker that holds
     * the lock.
     */
    public function recoverInterrupted(): int
    {
        return (int) $this->pdo->exec("UPDATE jobs SET status = 'queued', started_at = NULL WHERE status = 'running'");
    }

    /**
     * Stores the result of a report job and closes the job; older results of the same slot are replaced.
     *
     * @param  array<string, mixed>  $head  the data of the result without its rows
     * @param  list<array{group: string, row: array<string, mixed>}>  $rows
     * @param  int  $computedAt  when the job started to read Contexico (the data are at least this new)
     * @param  int|null  $finishedAt  when the job ended (default: $computedAt)
     */
    public function saveResult(Job $job, array $head, array $rows, int $computedAt, ?int $finishedAt = null): void
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $this->pdo->prepare('INSERT INTO results (slot, fingerprint, report, as_of, computed_at, head) VALUES (?, ?, ?, ?, ?, ?)')->execute([$job->slot, $job->fingerprint, $job->report, $job->asOf, $computedAt, self::json($head)]);
            $id = (int) $this->pdo->lastInsertId();
            $insert = $this->pdo->prepare('INSERT INTO result_rows (result_id, position, grp, row) VALUES (?, ?, ?, ?)');
            foreach ($rows as $position => $row) {
                $insert->execute([$id, $position, $row['group'], self::json($row['row'])]);
            }
            $old = $this->pdo->prepare('SELECT id FROM results WHERE slot = ? AND id <> ?');
            $old->execute([$job->slot, $id]);
            $this->deleteResults(array_values(array_map('intval', $old->fetchAll(PDO::FETCH_COLUMN))));
            $this->pdo->prepare("UPDATE jobs SET status = 'done', error = NULL, finished_at = ? WHERE id = ?")->execute([$finishedAt ?? $computedAt, $job->id]);
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');

            throw $e;
        }
    }

    /**
     * The newest result of a fingerprint.
     *
     * @return array{id: int, as_of: string, computed_at: int, head: array<string, mixed>}|null
     */
    public function result(string $fingerprint): ?array
    {
        return $this->newest('fingerprint', $fingerprint);
    }

    /**
     * The newest result of a slot (any day, any settings version of the same report and parameters).
     *
     * @return array{id: int, as_of: string, computed_at: int, head: array<string, mixed>}|null
     */
    public function latest(string $slot): ?array
    {
        return $this->newest('slot', $slot);
    }

    /**
     * @param  'fingerprint'|'slot'  $column
     * @return array{id: int, as_of: string, computed_at: int, head: array<string, mixed>}|null
     */
    private function newest(string $column, string $value): ?array
    {
        $statement = $this->pdo->prepare("SELECT id, as_of, computed_at, head FROM results WHERE $column = ? ORDER BY computed_at DESC, id DESC LIMIT 1");
        $statement->execute([$value]);
        $row = $statement->fetch();
        if (! is_array($row)) {
            return null;
        }
        $head = json_decode((string) $row['head'], true);

        return ['id' => (int) $row['id'], 'as_of' => (string) $row['as_of'], 'computed_at' => (int) $row['computed_at'], 'head' => is_array($head) ? $head : []];
    }

    /**
     * Rows of a result in their order, optionally of one group only.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(int $resultId, ?string $group, int $offset, int $limit): array
    {
        $statement = $this->pdo->prepare('SELECT row FROM result_rows WHERE result_id = ? AND (? IS NULL OR grp = ?) ORDER BY position LIMIT ? OFFSET ?');
        $statement->execute([$resultId, $group, $group, $limit, $offset]);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $row = json_decode((string) $json, true);
            $rows[] = is_array($row) ? $row : [];
        }

        return $rows;
    }

    public function countRows(int $resultId, ?string $group): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM result_rows WHERE result_id = ? AND (? IS NULL OR grp = ?)');
        $statement->execute([$resultId, $group, $group]);

        return (int) $statement->fetchColumn();
    }

    /**
     * @param  list<array<string, mixed>>  $types
     */
    public function saveCatalog(array $types, int $now): void
    {
        $this->pdo->prepare('INSERT INTO catalog (id, types, fetched_at) VALUES (1, ?, ?) ON CONFLICT (id) DO UPDATE SET types = excluded.types, fetched_at = excluded.fetched_at')->execute([self::json($types), $now]);
    }

    /**
     * The copy of the document types, or null when there is none.
     *
     * @return array{types: list<array<string, mixed>>, fetched_at: int}|null
     */
    public function catalog(): ?array
    {
        $row = ($this->pdo->query('SELECT types, fetched_at FROM catalog WHERE id = 1') ?: null)?->fetch();
        if (! is_array($row)) {
            return null;
        }
        $types = json_decode((string) $row['types'], true);

        return ['types' => is_array($types) ? array_values(array_filter($types, 'is_array')) : [], 'fetched_at' => (int) $row['fetched_at']];
    }

    public function setState(string $key, string $value): void
    {
        $this->pdo->prepare('INSERT INTO state (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
    }

    public function state(string $key): ?string
    {
        $statement = $this->pdo->prepare('SELECT value FROM state WHERE key = ?');
        $statement->execute([$key]);
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : null;
    }

    /**
     * Until when the worker waits after a 401 of Contexico (the token is not valid), or null.
     */
    public function authPausedUntil(int $now): ?int
    {
        $until = (int) ($this->state('auth_pause_until') ?? 0);

        return $until > $now ? $until : null;
    }

    /**
     * Removes the results and the catalogue copy (Contexico answered 401: the token is no longer valid).
     */
    public function forgetData(): void
    {
        $this->pdo->exec('DELETE FROM result_rows');
        $this->pdo->exec('DELETE FROM results');
        $this->pdo->exec('DELETE FROM catalog');
    }

    /**
     * bin/reports purge: results, the catalogue copy and all jobs that are not running.
     *
     * @return array{results: int, jobs: int}
     */
    public function purge(): array
    {
        $results = (int) ($this->pdo->query('SELECT COUNT(*) FROM results') ?: null)?->fetchColumn();
        $this->forgetData();
        $jobs = (int) $this->pdo->exec("DELETE FROM jobs WHERE status <> 'running'");

        return ['results' => $results, 'jobs' => $jobs];
    }

    /**
     * Regular cleaning by the worker: results older than RESULT_RETENTION_DAYS, finished jobs older than
     * JOB_RETENTION_DAYS.
     */
    public function housekeeping(int $now): void
    {
        $old = $this->pdo->prepare('SELECT id FROM results WHERE computed_at < ?');
        $old->execute([$now - self::RESULT_RETENTION_DAYS * 86400]);
        $this->deleteResults(array_values(array_map('intval', $old->fetchAll(PDO::FETCH_COLUMN))));
        $this->pdo->prepare("DELETE FROM jobs WHERE status IN ('done', 'failed') AND finished_at < ?")->execute([$now - self::JOB_RETENTION_DAYS * 86400]);
    }

    /**
     * @param  list<int>  $ids
     */
    private function deleteResults(array $ids): void
    {
        foreach ($ids as $id) {
            $this->pdo->prepare('DELETE FROM result_rows WHERE result_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM results WHERE id = ?')->execute([$id]);
        }
    }

    /**
     * @param  array<mixed>  $value
     */
    private static function json(array $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
