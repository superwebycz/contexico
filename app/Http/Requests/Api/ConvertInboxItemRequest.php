<?php

namespace App\Http\Requests\Api;

use App\Enums\InboxItemStatus;
use App\Models\InboxItem;

/**
 * Filing an incoming item takes exactly the fields and validation of POST /api/documents, plus an optional
 * submit flag that sends the new document for approval in the same transaction.
 * Who may file is checked first (403), then the state of the item (409), then the input (422).
 */
class ConvertInboxItemRequest extends StoreDocumentRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [...parent::rules(), 'submit' => ['sometimes', 'boolean']];
    }

    public function authorize(): bool
    {
        $item = $this->route('inboxItem');

        if (! $item instanceof InboxItem || $this->user()?->can('convert', $item) !== true) {
            return false;
        }

        abort_unless($item->status === InboxItemStatus::New, 409, 'Only new incoming items can be filed.');

        return true;
    }
}
