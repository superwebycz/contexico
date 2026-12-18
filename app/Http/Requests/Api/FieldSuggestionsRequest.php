<?php

namespace App\Http\Requests\Api;

use App\Documents\DocumentAccess;
use App\Models\InboxItem;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class FieldSuggestionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $item = $this->route('inboxItem');

        return $item instanceof InboxItem && $this->user()?->can('convert', $item) === true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return ['document_type_id' => ['required', 'numeric', 'integer', Rule::exists('document_types', 'id')->where('active', true)]];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $user = $this->user();
            if (! $validator->errors()->has('document_type_id') && $user instanceof User && ! $user->isAdmin() && ! app(DocumentAccess::class)->allowsType($user, $this->integer('document_type_id'))) {
                $validator->errors()->add('document_type_id', __('validation.exists', ['attribute' => __('validation.attributes.document_type_id')]));
            }
        }];
    }
}
