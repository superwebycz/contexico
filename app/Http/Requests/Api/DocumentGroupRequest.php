<?php

namespace App\Http\Requests\Api;

use App\Models\DocumentGroup;
use App\Models\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A group of documents: a name of 2–40 characters, unique regardless of case and diacritics.
 */
class DocumentGroupRequest extends FormRequest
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
        return ['name' => ['required', 'string', 'min:2', 'max:40']];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $group = $this->route('documentGroup');
            $ignore = $group instanceof DocumentGroup ? $group->id : null;
            $name = $this->input('name');
            if (is_string($name) && ! $validator->errors()->has('name')
                && DocumentGroup::query()->where('name_key', Role::key($name))->when($ignore !== null, fn ($query) => $query->whereKeyNot($ignore))->exists()) {
                $validator->errors()->add('name', __('dms.document_groups.errors.name_taken'));
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim((string) preg_replace('/\s+/u', ' ', $this->input('name')))]);
        }
    }
}
