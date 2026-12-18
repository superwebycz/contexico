<?php

namespace App\Http\Requests\Api;

use App\Models\Role;
use App\Roles\RoleNames;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * A role: name (2–60 characters, unique regardless of case and diacritics), description, all types or the
 * selected ones, processing of incoming items. A field left out of a change keeps its value; is_admin and
 * is_system are never accepted. The system role Správce cannot be changed (403).
 */
class RoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $role = $this->route('role');

        return ! ($role instanceof Role && $role->isLocked());
    }

    protected function failedAuthorization(): void
    {
        throw new AccessDeniedHttpException(__('dms.roles.errors.locked'));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'description' => ['nullable', 'string', 'max:255'],
            'all_types' => ['sometimes', 'boolean'],
            'sees_all_documents' => ['sometimes', 'boolean'],
            'can_process_inbox' => ['sometimes', 'boolean'],
            'document_type_ids' => ['sometimes', 'array', 'max:500'],
            'document_type_ids.*' => ['integer', 'distinct', Rule::exists('document_types', 'id')],
            'is_admin' => ['prohibited'],
            'is_system' => ['prohibited'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $role = $this->route('role');
            $current = $role instanceof Role ? $role : null;
            $ignore = $current?->id;
            $name = $this->input('name');
            if (! is_string($name) || $validator->errors()->has('name')) {
                return;
            }
            $stored = $current === null ? $name : RoleNames::stored($current, $name);
            if (RoleNames::isReservedFor($name, $current)) {
                $validator->errors()->add('name', __('dms.roles.errors.name_reserved'));
            } elseif (Role::query()->where('name_key', Role::key($stored))->when($ignore !== null, fn ($query) => $query->whereKeyNot($ignore))->exists()) {
                $validator->errors()->add('name', __('dms.roles.errors.name_taken'));
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim((string) preg_replace('/\s+/u', ' ', $this->input('name')))]);
        }
        if (is_string($this->input('description'))) {
            $description = trim($this->input('description'));
            $this->merge(['description' => $description === '' ? null : $description]);
        }
    }

    /**
     * @return array{name: string, description: string|null, all_types: bool, sees_all_documents: bool, can_process_inbox: bool, document_type_ids: list<int>}
     */
    public function role(?Role $current = null): array
    {
        $data = $this->validated();

        return [
            'name' => (string) $data['name'],
            'description' => array_key_exists('description', $data) ? (is_string($data['description']) ? $data['description'] : null) : $current?->description,
            'all_types' => array_key_exists('all_types', $data) ? (bool) $data['all_types'] : ($current !== null && $current->all_types),
            'sees_all_documents' => array_key_exists('sees_all_documents', $data) ? (bool) $data['sees_all_documents'] : ($current === null || $current->sees_all_documents),
            'can_process_inbox' => array_key_exists('can_process_inbox', $data) ? (bool) $data['can_process_inbox'] : ($current !== null && $current->can_process_inbox),
            'document_type_ids' => array_values(array_unique(array_map('intval', array_key_exists('document_type_ids', $data)
                ? (array) $data['document_type_ids']
                : ($current === null ? [] : $current->documentTypes()->pluck('document_types.id')->all())))),
        ];
    }
}
