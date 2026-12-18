<?php

namespace App\Http\Requests\Api;

use App\Documents\DocumentEditRules;
use App\Documents\Summary;
use App\Models\Document;
use App\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDocumentRequest extends FormRequest
{
    private ?DocumentEditRules $editRules = null;

    public function authorize(): bool
    {
        $document = $this->document();
        $user = $this->user();

        if ($document === null || ! $user instanceof User) {
            return false;
        }
        $refusal = $this->editRules()->refusal($user, $document);

        abort_if($refusal === DocumentEditRules::STATE, 409, 'Only draft or rejected documents can be changed.');

        return $refusal === null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $document = $this->document();

        return [
            'name' => ['required', 'string', 'max:255'],
            'department_id' => ['required', 'numeric', 'integer', $this->editRules()->departmentRule($document)],
            'metadata' => ['sometimes', 'array'],
            'summary' => ['sometimes', 'nullable', 'string', 'max:'.Summary::MAX],
            'document_type_id' => ['prohibited'],
            'type_version' => ['prohibited'],
            'status' => ['prohibited'],
            'created_by' => ['prohibited'],
            ...($document !== null && $this->has('metadata') ? $this->editRules()->metadataRules($document) : []),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $document = $this->document();

        return $document === null ? [] : $this->editRules()->attributes($document);
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $document = $this->document();
            if ($document !== null) {
                $this->editRules()->rejectUnknownKeys($document, $validator, $this->input('metadata'));
            }
        }];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function metadata(): ?array
    {
        $document = $this->document();

        if ($document === null || ! $this->has('metadata')) {
            return null;
        }

        /** @var array<array-key, mixed> $metadata */
        $metadata = $this->validated('metadata');

        return $this->editRules()->normalize($document, $metadata);
    }

    /**
     * The new summary; false when the request leaves it unchanged.
     */
    public function summary(): string|false|null
    {
        if (! $this->has('summary')) {
            return false;
        }
        $summary = $this->validated('summary');

        return is_string($summary) ? $summary : null;
    }

    private function document(): ?Document
    {
        $document = $this->route('document');

        return $document instanceof Document ? $document : null;
    }

    /**
     * The rules of changing a document (milestone 31, T2), shared with the bulk change; one instance per request, so
     * the schema of the type version is read once.
     */
    private function editRules(): DocumentEditRules
    {
        return $this->editRules ??= app(DocumentEditRules::class);
    }
}
