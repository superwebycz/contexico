<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The sample text of the test tool is never stored, logged or audited.
 */
class ClassificationTestRequest extends FormRequest
{
    public const TEXT_MAX = 50000;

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
            'inbox_item_id' => ['required_without_all:text,sender,subject,mailbox', 'prohibits:text', 'nullable', 'numeric', 'integer', Rule::exists('inbox_items', 'id')],
            'text' => ['required_without_all:inbox_item_id,sender,subject,mailbox', 'nullable', 'string', 'max:'.self::TEXT_MAX],
            'filename' => ['nullable', 'string', 'max:255'],
            'sender' => ['nullable', 'string', 'max:320'],
            'subject' => ['nullable', 'string', 'max:500'],
            'mailbox' => ['nullable', 'string', 'max:255'],
            'document_type_id' => ['nullable', 'numeric', 'integer', Rule::exists('document_types', 'id')->where('active', true)],
        ];
    }
}
