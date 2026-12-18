<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class StoreRelatedDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['document_id' => ['required', 'numeric', 'integer', 'min:1'], 'reference' => ['nullable', 'string', 'max:120']];
    }
}
