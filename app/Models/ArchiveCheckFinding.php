<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One stored finding of an archive check (milestone 29, T4, T5): its kind, severity, the attachment or incoming item
 * it belongs to and the sizes; never a storage key, a path or an archive path (P-19). At most 1 000 per run; the
 * counts of the run are always complete.
 *
 * @property int $id
 * @property int $run_id
 * @property string $kind
 * @property string $severity
 * @property int|null $document_file_id
 * @property int|null $inbox_item_id
 * @property int|null $expected_size
 * @property int|null $actual_size
 * @property Carbon|null $created_at
 */
class ArchiveCheckFinding extends Model
{
    public const UPDATED_AT = null;

    public const ERROR = 'error';

    public const WARNING = 'warning';

    public const INFO = 'info';

    /**
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['run_id' => 'integer', 'document_file_id' => 'integer', 'inbox_item_id' => 'integer', 'expected_size' => 'integer', 'actual_size' => 'integer'];
    }
}
