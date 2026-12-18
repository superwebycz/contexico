<?php

namespace App\Http\Requests\Api;

use App\Documents\DocumentBatchSettings;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The limit of the bulk changes of documents in Administrace → Nastavení (milestone 31, T14, P0-T3): a whole number of
 * documents from 1 to DocumentBatchSettings::MAX_LIMIT given as a JSON number ("500", 2.5, true and null are refused).
 * The route is for administrators only.
 */
class DocumentBatchSettingsRequest extends FormRequest
{
    /**
     * The administrator middleware of the route decides; nothing else to authorize.
     */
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
            'limit' => ['required', 'integer:strict', 'min:1', 'max:'.DocumentBatchSettings::MAX_LIMIT],
        ];
    }

    /**
     * One explanation for every refusal of the limit.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $message = __('dms.settings.document_batches.invalid_limit', ['max' => DocumentBatchSettings::MAX_LIMIT]);

        return ['limit.required' => $message, 'limit.integer' => $message, 'limit.min' => $message, 'limit.max' => $message];
    }

    /**
     * The validated limit.
     */
    public function limit(): int
    {
        return (int) $this->validated('limit');
    }
}
