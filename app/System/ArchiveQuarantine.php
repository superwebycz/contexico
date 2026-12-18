<?php

namespace App\System;

use App\Storage\DocumentStorage;
use App\Storage\StorageUnavailableException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * The quarantine of orphan files (milestone 29, decision 1, refinement 2, T10), called only by the command
 * contexico:archive-check --quarantine, never from the web: files of the document storage that nothing refers to and
 * that are older than an hour move to _quarantine/YYYY-MM-DD/<key> on the same disk (a rename; the quarantine stays in
 * the backups, a move back restores a file, the administrator deletes it). At most $max files a run. Right before each
 * move the database is asked again whether any attachment (removed ones included) or incoming item (every state)
 * refers to the key, and the age is read again; otherwise the file stays. The database is never changed and the log
 * gets only counts, never a key (P-19).
 */
final class ArchiveQuarantine
{
    public const DEFAULT_MAX = 1000;

    public function __construct(private readonly DocumentStorage $storage, private readonly ArchiveKeys $keys) {}

    /**
     * @return array{moved: int, skipped: int, remaining: int, date: string}
     *
     * @throws StorageUnavailableException when the root of the storage cannot be listed (nothing moves)
     */
    public function run(int $max): array
    {
        $date = Carbon::now()->format('Y-m-d');
        $result = ['moved' => 0, 'skipped' => 0, 'remaining' => 0, 'date' => $date];
        if (! $this->storage->exists('')) {
            throw new StorageUnavailableException;
        }
        $directories = [...$this->storage->directories()];
        $rest = [...$this->storage->keys('', false)];
        foreach ($directories as $directory) {
            if (preg_match(ArchiveKeys::DIRECTORY, $directory) !== 1) {
                $rest = [...$rest, ...$this->listed($directory)];
            }
        }

        foreach (ArchiveKeys::prefixes() as $prefix) {
            $owned = $this->keys->prefix($prefix)['owned'];
            foreach ($this->listed($prefix) as $key) {
                if (! isset($owned[$key])) {
                    $this->candidate($key, $max, $result);
                }
            }
        }

        foreach ($rest as $key) {
            if (! $this->keys->referenced($key)) {
                $this->candidate($key, $max, $result);
            }
        }

        Log::info('Archive quarantine finished', ['moved' => $result['moved'], 'skipped' => $result['skipped'], 'remaining' => $result['remaining']]);

        return $result;
    }

    /**
     * @return list<string>
     */
    private function listed(string $directory): array
    {
        try {
            return array_values([...$this->storage->keys($directory)]);
        } catch (StorageUnavailableException) {
            return [];
        }
    }

    /**
     * An orphan older than the limit moves while the cap allows, otherwise it only counts as remaining.
     *
     * @param  array{moved: int, skipped: int, remaining: int, date: string}  $result
     */
    private function candidate(string $key, int $max, array &$result): void
    {
        if (! $this->oldEnough($key)) {
            return;
        }
        if ($result['moved'] >= $max) {
            $result['remaining']++;

            return;
        }
        if ($this->keys->referenced($key) || ! $this->oldEnough($key)) {
            $result['skipped']++;

            return;
        }

        try {
            $this->storage->move($key, $this->storage::QUARANTINE.'/'.$result['date'].'/'.$key);
            $result['moved']++;
        } catch (InvalidArgumentException|StorageUnavailableException) {
            $result['skipped']++;
        }
    }

    /**
     * Whether the file is older than the limit of orphans; asked again right before a move (the file may change).
     *
     * @phpstan-impure
     */
    private function oldEnough(string $key): bool
    {
        try {
            $modified = $this->storage->lastModified($key);
        } catch (StorageUnavailableException) {
            return false;
        }

        return $modified !== null && Carbon::now()->getTimestamp() - $modified >= ArchiveCheck::ORPHAN_AGE_SECONDS;
    }
}
