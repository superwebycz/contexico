<?php

namespace App\Http\Requests\Ext;

use App\Http\Requests\Api\UploadDocumentFileRequest;
use App\Models\Document;

/**
 * Same file checks and limits as the web UI (milestone 3).
 */
class UploadClientFileRequest extends UploadDocumentFileRequest
{
    public function authorize(): bool
    {
        $document = $this->route('document');
        abort_unless($document instanceof Document && $document->isEditable(), 409, 'Only draft or rejected documents can be changed.');

        return true;
    }
}
