<?php

namespace App\Http\Requests\Api;

use App\Models\RememberedName;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Zapamatovat jméno protistrany (milestone 19, part B3): the other document of the link and the name as the author
 * typed or pasted it. Whether the offer stands and the name may be remembered is decided in the controller after the
 * visibility (404) and who may link (403).
 */
class ProposeRememberedNameRequest extends FormRequest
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
        return [
            'document_id' => ['required', 'numeric', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:'.RememberedName::MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['name' => __('dms.related.remember.name')];
    }
}
