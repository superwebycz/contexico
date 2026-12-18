<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A candidate a person rejected for a document (Není to ono, milestone 19, part B2): permanent, whatever hint offered
 * it; written by DocumentLinks only.
 *
 * @property int $id
 * @property int $document_id
 * @property int $candidate_id
 * @property int|null $rejected_by
 */
class DocumentHintRejection extends Model
{
    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = ['document_id', 'candidate_id', 'rejected_by'];
}
