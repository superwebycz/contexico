<?php

namespace App\Http\Requests\Api;

use App\Documents\DocumentAccess;
use App\Documents\MetadataSchema;
use App\Documents\Summary;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDocumentRequest extends FormRequest
{
    private ?DocumentType $type = null;

    private ?MetadataSchema $schema = null;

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
            'name' => ['required', 'string', 'max:255'],
            'document_type_id' => ['required', 'numeric', 'integer', ...$this->roleAllowsType() ? [Rule::exists('document_types', 'id')->where('active', true)] : []],
            'department_id' => ['required', 'numeric', 'integer', Rule::exists('departments', 'id')->where('active', true)],
            'metadata' => ['nullable', 'array'],
            'summary' => ['nullable', 'string', 'max:'.Summary::MAX],
            ...$this->schema()?->rules() ?? [],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return $this->schema()?->attributes() ?? [];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->schema()?->rejectUnknownKeys($validator, $this->input('metadata')),
            function (Validator $validator) {
                if (! $validator->errors()->has('document_type_id') && ! $this->roleAllowsType()) {
                    $validator->errors()->add('document_type_id', __('dms.validation.type_not_allowed'));
                }
            },
        ];
    }

    public function documentType(): DocumentType
    {
        $type = $this->type();
        abort_if($type === null, 422);

        return $type;
    }

    /**
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        /** @var array<array-key, mixed> $metadata */
        $metadata = $this->validated('metadata') ?? [];

        return $this->schema()?->normalize($metadata) ?? [];
    }

    public function summary(): ?string
    {
        $summary = $this->validated('summary');

        return is_string($summary) ? $summary : null;
    }

    private function type(): ?DocumentType
    {
        $id = $this->typeId();

        if ($this->type === null && $id !== false && $this->roleAllowsType()) {
            $this->type = DocumentType::query()->where('active', true)->find($id);
        }

        return $this->type;
    }

    private function typeId(): int|false
    {
        $id = $this->input('document_type_id');

        return is_bool($id) ? false : filter_var($id, FILTER_VALIDATE_INT);
    }

    private function roleAllowsType(): bool
    {
        $id = $this->typeId();
        $user = $this->user();

        return $id === false || ! $user instanceof User || app(DocumentAccess::class)->allowsType($user, $id);
    }

    private function schema(): ?MetadataSchema
    {
        $type = $this->type();

        if ($this->schema === null && $type !== null) {
            $this->schema = new MetadataSchema($type->fieldsAtVersion($type->version)->get());
        }

        return $this->schema;
    }
}
