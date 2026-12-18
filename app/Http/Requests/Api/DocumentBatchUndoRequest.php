<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The start of the undo of a bulk change of documents (milestone 31, T12, T13): the expected_count and the fingerprint
 * of the dry run of the undo. The change to undo is the one of the route (its binding answers 404 for a change of
 * someone else); which documents it changed and with which values the undo reads from its items, never from the
 * request.
 */
class DocumentBatchUndoRequest extends FormRequest
{
    /**
     * Every signed-in user may ask; whether the change may be undone and each document are checked afterwards.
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
            'expected_count' => ['required', 'integer:strict', 'min:0'],
            'fingerprint' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
        ];
    }

    /**
     * The names of the parts of the request in the messages.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'expected_count' => __('dms.document_batches.attributes.expected_count'),
            'fingerprint' => __('dms.document_batches.attributes.fingerprint'),
        ];
    }

    /**
     * The number of documents the dry run of the undo gave (expected_count).
     */
    public function expectedCount(): int
    {
        return (int) $this->validated('expected_count');
    }

    /**
     * The fingerprint the dry run of the undo gave.
     */
    public function fingerprint(): string
    {
        return (string) $this->validated('fingerprint');
    }
}
