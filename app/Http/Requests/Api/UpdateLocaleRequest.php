<?php

namespace App\Http\Requests\Api;

use App\Settings\Locales;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The own language of the user (milestone 21): one of the supported codes, or null for no own choice. The key must be
 * present; an empty string arrives as null (ConvertEmptyStringsToNull).
 */
class UpdateLocaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'locale' => ['present', 'nullable', 'string', Rule::in(Locales::codes())],
        ];
    }
}
