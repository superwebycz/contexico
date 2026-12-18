<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A suggestion of a module (one per item and client); fields are validated and converted values.
 *
 * @property int $id
 * @property int $inbox_item_id
 * @property int $api_client_id
 * @property int|null $document_type_id
 * @property int|null $department_id
 * @property array<string, array{value: mixed, evidence: string, confidence?: string|null}>|null $fields
 * @property string|null $confidence
 * @property string|null $reason
 * @property bool $truncated
 * @property array<string, string>|null $dropped
 * @property string|null $summary
 * @property list<array{type_id: int, number: string, canonical: string, evidence: string}>|null $references
 * @property list<array{type_id: int, quote: string, dates: list<string>}>|null $relations
 * @property-read ApiClient $client
 */
class InboxItemExternalSuggestion extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['inbox_item_id', 'api_client_id', 'document_type_id', 'department_id', 'fields', 'confidence', 'reason', 'truncated', 'dropped', 'summary', 'references', 'relations'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['fields' => 'array', 'truncated' => 'boolean', 'dropped' => 'array', 'references' => 'array', 'relations' => 'array'];
    }

    /**
     * @return BelongsTo<ApiClient, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class, 'api_client_id');
    }
}
