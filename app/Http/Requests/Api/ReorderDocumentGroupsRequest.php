<?php

namespace App\Http\Requests\Api;

use App\Models\DocumentGroup;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A new order of the groups: every existing group exactly once.
 */
class ReorderDocumentGroupsRequest extends FormRequest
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
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $given = $this->ids();
            $all = array_map('intval', DocumentGroup::query()->pluck('id')->all());
            sort($given);
            sort($all);
            if ($given !== $all) {
                $validator->errors()->add('ids', __('dms.document_groups.errors.order_incomplete'));
            }
        }];
    }

    /**
     * @return list<int>
     */
    public function ids(): array
    {
        return array_values(array_map('intval', (array) $this->input('ids')));
    }
}
