<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One run of the archive check (milestone 29, T5): what it checks (light, full), who started it (schedule, admin,
 * terminal), its state and phase, how far it got (cursor), the progress of the content verification and the counts of
 * its findings by kind and severity. Written only by App\System\ArchiveCheck; the last 30 runs are kept.
 *
 * @property int $id
 * @property string $kind
 * @property string $source
 * @property int|null $requested_by
 * @property string $status
 * @property string $phase
 * @property array<string, mixed>|null $cursor
 * @property int $files_total
 * @property int $files_done
 * @property int $bytes_total
 * @property int $bytes_done
 * @property int|null $hash_limit_bytes
 * @property array<string, mixed>|null $counts
 * @property int $findings_stored
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ArchiveCheckRun extends Model
{
    public const LIGHT = 'light';

    public const FULL = 'full';

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const PHASE_LIGHT = 'light';

    public const PHASE_HASH = 'hash';

    public const PHASE_DONE = 'done';

    /**
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requested_by' => 'integer',
            'cursor' => 'array',
            'counts' => 'array',
            'files_total' => 'integer',
            'files_done' => 'integer',
            'bytes_total' => 'integer',
            'bytes_done' => 'integer',
            'hash_limit_bytes' => 'integer',
            'findings_stored' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * Queued or running, so no other check may start.
     */
    public function isActive(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true);
    }
}
