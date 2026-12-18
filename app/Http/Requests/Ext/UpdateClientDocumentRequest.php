<?php

namespace App\Http\Requests\Ext;

use App\Http\Requests\Api\UpdateDocumentRequest;
use App\Models\Document;

/**
 * Same validation as the web UI; the document was already resolved as one created by this client.
 */
class UpdateClientDocumentRequest extends UpdateDocumentRequest
{
    public function authorize(): bool
    {
        $document = $this->route('document');
        abort_unless($document instanceof Document && $document->isEditable(), 409, 'Only draft or rejected documents can be changed.');

        return true;
    }
}
