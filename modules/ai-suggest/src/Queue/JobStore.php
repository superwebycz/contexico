<?php

namespace AiSuggest\Queue;

use PDO;

/**
 * The module's own job queue: a SQLite file in AI_DATA_DIR, separate from the Contexico database so that the
 * module never has access to core data. Only job metadata and usage counters are stored — never document
 * text, prompts or model answers. One job per webhook event (event_id is unique: a repeated delivery does
 * not create a second job).
 *
 * Statuses: queued → processing → done | skipped | failed; waiting_limit = a cost limit is exhausted, the job
 * waits for the next window (it is not cancelled).
 */
final class JobStore
{
    public const STATUSES = ['queued', 'processing', 'waiting_limit', 'done', 'skipped', 'failed'];

    public const INIT_ATTEMPTS = 20;

    private PDO $pdo;

    public function __construct(string $path)
    {
        if ($path !== ':memory:' && ! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        $this->pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        for ($attempt = 1; ; $attempt++) {
            try {
                $this->initialize($path !== ':memory:');

                break;
            } catch (\PDOException $e) {
                if ($attempt >= self::INIT_ATTEMPTS || preg_match('/locked|busy|duplicate column/i', $e->getMessage()) !== 1) {
                    throw $e;
                }
                usleep(50_000 * $attempt);
            }
        }
    }

    /**
     * Creates the schema (idempotent). serve and worker may start at the same moment on a new file: switching
     * the journal or adding a column can then meet the other process — the constructor repeats the step.
     */
    private function initialize(bool $file): void
    {
        if ($file) {
            $this->pdo->exec('PRAGMA journal_mode = WAL');
        }
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            event_id TEXT NOT NULL UNIQUE,
            item_id INTEGER NOT NULL,
            status TEXT NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 0,
            next_attempt_at INTEGER NOT NULL,
            result TEXT,
            provider TEXT,
            model TEXT,
            tokens INTEGER NOT NULL DEFAULT 0,
            duration_ms INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL,
            updated_at INTEGER NOT NULL,
            dropped TEXT
        )');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS jobs_due ON jobs (status, next_attempt_at)');
        $columns = array_column(($this->pdo->query('PRAGMA table_info(jobs)') ?: throw new \RuntimeException('jobs table missing'))->fetchAll(), 'name');
        if (! in_array('dropped', $columns, true)) {
            $this->pdo->exec('ALTER TABLE jobs ADD COLUMN dropped TEXT');
        }
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS model_calls (id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER NOT NULL, tokens INTEGER NOT NULL)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS model_calls_at ON model_calls (at)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS usage_daily (
            day TEXT NOT NULL,
            provider TEXT NOT NULL,
            model TEXT NOT NULL,
            requests INTEGER NOT NULL DEFAULT 0,
            succeeded INTEGER NOT NULL DEFAULT 0,
            failed INTEGER NOT NULL DEFAULT 0,
            input_tokens INTEGER NOT NULL DEFAULT 0,
            output_tokens INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (day, provider, model)
        )');
    }

    public static function inDirectory(string $directory): self
    {
        return new self(rtrim($directory, '/').'/ai-suggest.sqlite');
    }

    /**
     * @return bool false when the event is already known (duplicate delivery)
     */
    public function enqueue(string $eventId, int $itemId, int $now): bool
    {
        $statement = $this->pdo->prepare('INSERT OR IGNORE INTO jobs (event_id, item_id, status, next_attempt_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
        $statement->execute([$eventId, $itemId, 'queued', $now, $now, $now]);

        return $statement->rowCount() === 1;
    }

    /**
     * Takes the oldest due job and marks it processing (one worker at a time is expected; the update is guarded
     * by the status, so two workers never take the same job).
     */
    public function claim(int $now): ?Job
    {
        for ($try = 0; $try < 5; $try++) {
            $statement = $this->pdo->prepare("SELECT * FROM jobs WHERE status IN ('queued', 'waiting_limit') AND next_attempt_at <= ? ORDER BY next_attempt_at, id LIMIT 1");
            $statement->execute([$now]);
            $row = $statement->fetch();
            if (! is_array($row)) {
                return null;
            }
            $update = $this->pdo->prepare("UPDATE jobs SET status = 'processing', attempts = attempts + 1, updated_at = ? WHERE id = ? AND status = ?");
            $update->execute([$now, $row['id'], $row['status']]);
            if ($update->rowCount() === 1) {
                return $this->find((int) $row['id']);
            }
        }

        return null;
    }

    public function find(int $id): ?Job
    {
        $statement = $this->pdo->prepare('SELECT * FROM jobs WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return is_array($row) ? Job::fromRow($row) : null;
    }

    /**
     * @param  'done'|'skipped'|'failed'  $status
     * @param  array<string, string>  $dropped  field key (or "department", "#n") => reason code; never any text
     */
    public function finish(int $id, string $status, string $result, int $now, ?string $provider = null, ?string $model = null, int $tokens = 0, int $durationMs = 0, array $dropped = []): void
    {
        $this->pdo->prepare('UPDATE jobs SET status = ?, result = ?, provider = COALESCE(?, provider), model = COALESCE(?, model), tokens = tokens + ?, duration_ms = duration_ms + ?, updated_at = ?, dropped = ? WHERE id = ?')
            ->execute([$status, $result, $provider, $model, $tokens, $durationMs, $now, $dropped === [] ? null : json_encode($dropped), $id]);
    }

    /**
     * The latest finished jobs where the validator left values out (diagnostics without a new model call).
     *
     * @return list<Job>
     */
    public function recentDropped(int $limit = 5): array
    {
        $statement = $this->pdo->prepare("SELECT * FROM jobs WHERE dropped IS NOT NULL AND status IN ('done', 'skipped') ORDER BY updated_at DESC, id DESC LIMIT ?");
        $statement->execute([$limit]);

        return array_values(array_map(fn (array $row) => Job::fromRow($row), $statement->fetchAll()));
    }

    /**
     * Back to the queue: after a temporary failure (status queued) or when a limit is exhausted (waiting_limit;
     * the attempt does not count).
     *
     * @param  'queued'|'waiting_limit'  $status
     */
    public function later(int $id, string $status, string $result, int $at, int $now): void
    {
        $sql = $status === 'waiting_limit'
            ? 'UPDATE jobs SET status = ?, result = ?, next_attempt_at = ?, attempts = MAX(attempts - 1, 0), updated_at = ? WHERE id = ?'
            : 'UPDATE jobs SET status = ?, result = ?, next_attempt_at = ?, updated_at = ? WHERE id = ?';
        $this->pdo->prepare($sql)->execute([$status, $result, $at, $now, $id]);
    }

    /**
     * Jobs left in "processing" by a worker that stopped (crash, restart) go back to the queue.
     */
    public function recoverInterrupted(int $now): int
    {
        $statement = $this->pdo->prepare("UPDATE jobs SET status = 'queued', attempts = MAX(attempts - 1, 0), next_attempt_at = ?, updated_at = ? WHERE status = 'processing'");
        $statement->execute([$now, $now]);

        return $statement->rowCount();
    }

    public function retryFailed(int $now): int
    {
        $statement = $this->pdo->prepare("UPDATE jobs SET status = 'queued', attempts = 0, next_attempt_at = ?, updated_at = ? WHERE status = 'failed'");
        $statement->execute([$now, $now]);

        return $statement->rowCount();
    }

    /**
     * Removes finished jobs (done, skipped, failed) and usage counters older than the retention period.
     *
     * @return array{jobs: int, calls: int}
     */
    public function purge(int $now, int $days): array
    {
        $before = $now - $days * 86400;
        $jobs = $this->pdo->prepare("DELETE FROM jobs WHERE status IN ('done', 'skipped', 'failed') AND updated_at < ?");
        $jobs->execute([$before]);
        $calls = $this->pdo->prepare('DELETE FROM model_calls WHERE at < ?');
        $calls->execute([min($before, $now - 86400)]);
        $this->pdo->prepare('DELETE FROM usage_daily WHERE day < ?')->execute([gmdate('Y-m-d', min($before, $now - 3 * 86400))]);

        return ['jobs' => $jobs->rowCount(), 'calls' => $calls->rowCount()];
    }

    /**
     * Counts one model call for the usage report (milestone 13): per UTC day, provider and model; counts only.
     */
    public function countUsage(int $now, string $provider, string $model, bool $succeeded, int $inputTokens = 0, int $outputTokens = 0): void
    {
        $this->pdo->prepare('INSERT INTO usage_daily (day, provider, model, requests, succeeded, failed, input_tokens, output_tokens) VALUES (?, ?, ?, 1, ?, ?, ?, ?)
            ON CONFLICT (day, provider, model) DO UPDATE SET requests = requests + 1, succeeded = succeeded + excluded.succeeded, failed = failed + excluded.failed,
            input_tokens = input_tokens + excluded.input_tokens, output_tokens = output_tokens + excluded.output_tokens')
            ->execute([gmdate('Y-m-d', $now), $provider, $model, (int) $succeeded, (int) ! $succeeded, max(0, $inputTokens), max(0, $outputTokens)]);
    }

    /**
     * @return list<array{date: string, provider: string, model: string, requests: int, succeeded: int, failed: int, input_tokens: int, output_tokens: int}>
     */
    public function usageSince(string $day): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM usage_daily WHERE day >= ? ORDER BY day, provider, model');
        $statement->execute([$day]);
        $records = [];
        foreach ($statement->fetchAll() as $row) {
            $records[] = ['date' => (string) $row['day'], 'provider' => (string) $row['provider'], 'model' => (string) $row['model'], 'requests' => (int) $row['requests'], 'succeeded' => (int) $row['succeeded'],
                'failed' => (int) $row['failed'], 'input_tokens' => (int) $row['input_tokens'], 'output_tokens' => (int) $row['output_tokens']];
        }

        return $records;
    }

    public function recordCall(int $now, int $tokens): void
    {
        $this->pdo->prepare('INSERT INTO model_calls (at, tokens) VALUES (?, ?)')->execute([$now, $tokens]);
    }

    /**
     * Model calls in the last hour and the last 24 hours, tokens in the last 24 hours, and when the oldest call
     * of each window drops out of it.
     *
     * @return array{hour: int, day: int, tokens: int, hour_frees_at: int, day_frees_at: int}
     */
    public function usage(int $now): array
    {
        $window = function (int $seconds) use ($now): array {
            $statement = $this->pdo->prepare('SELECT COUNT(*) AS calls, COALESCE(SUM(tokens), 0) AS tokens, MIN(at) AS oldest FROM model_calls WHERE at > ?');
            $statement->execute([$now - $seconds]);
            $row = (array) $statement->fetch();

            return [(int) $row['calls'], (int) $row['tokens'], $row['oldest'] === null ? $now : (int) $row['oldest'] + $seconds];
        };
        [$hour, , $hourFrees] = $window(3600);
        [$day, $tokens, $dayFrees] = $window(86400);

        return ['hour' => $hour, 'day' => $day, 'tokens' => $tokens, 'hour_frees_at' => $hourFrees, 'day_frees_at' => $dayFrees];
    }

    /**
     * When the next model call is allowed again under the cost limits (Config::limits(), 0 = no limit), or null when
     * it is allowed now. The worker and the administrator's questions of serve share the same counters.
     *
     * @param  array{hour: int, day: int, tokens: int}  $limits
     */
    public function limitReachedUntil(array $limits, int $now): ?int
    {
        $usage = $this->usage($now);
        $until = [];
        if ($limits['hour'] > 0 && $usage['hour'] >= $limits['hour']) {
            $until[] = $usage['hour_frees_at'];
        }
        if (($limits['day'] > 0 && $usage['day'] >= $limits['day']) || ($limits['tokens'] > 0 && $usage['tokens'] >= $limits['tokens'])) {
            $until[] = $usage['day_frees_at'];
        }

        return $until === [] ? null : max($now + 1, ...$until);
    }

    /**
     * @return array<string, int> status => number of jobs (every status present)
     */
    public function counts(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->pdo->query('SELECT status, COUNT(*) AS n FROM jobs GROUP BY status') ?: [] as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * @return list<Job>
     */
    public function recent(string $status, int $limit = 10): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM jobs WHERE status = ? ORDER BY updated_at DESC, id DESC LIMIT ?');
        $statement->execute([$status, $limit]);

        return array_values(array_map(fn (array $row) => Job::fromRow($row), $statement->fetchAll()));
    }
}
