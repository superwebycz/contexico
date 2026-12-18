<?php

namespace App\Models;

use App\Enums\ExtractionError;
use App\Enums\ExtractionMethod;
use App\Enums\ExtractionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Extracted text of an incoming item; used only by the rules (no FULLTEXT index, never searched).
 *
 * @property int $id
 * @property int $inbox_item_id
 * @property ExtractionStatus $status
 * @property ExtractionMethod|null $method
 * @property int|null $pages
 * @property string|null $content
 * @property bool $content_truncated
 * @property ExtractionError|null $error_code
 * @property int $attempts
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 */
class InboxItemText extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['inbox_item_id', 'status', 'method', 'pages', 'content', 'content_truncated', 'error_code', 'attempts', 'started_at', 'finished_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ExtractionStatus::class,
            'method' => ExtractionMethod::class,
            'error_code' => ExtractionError::class,
            'pages' => 'integer',
            'content_truncated' => 'boolean',
            'attempts' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
