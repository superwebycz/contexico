<?php

namespace App\Http\Requests\Ext;

use App\Http\Requests\Api\StoreDocumentRequest;
use Illuminate\Validation\Rule;

/**
 * Same validation as a document created in the web UI (milestone 3) plus the active user the module acts for.
 */
class StoreClientDocumentRequest extends StoreDocumentRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'on_behalf_of_user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('active', true)],
        ];
    }
}
