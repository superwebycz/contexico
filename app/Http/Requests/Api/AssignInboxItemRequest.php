<?php

namespace App\Http\Requests\Api;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AssignInboxItemRequest extends FormRequest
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
        return ['user_id' => ['required', 'numeric', 'integer', Rule::exists('users', 'id')->where('active', true)]];
    }

    /**
     * The item may go only to someone who works with incoming items (milestone 14), or it would get stuck.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->has('user_id')) {
                return;
            }
            $user = User::query()->find($this->integer('user_id'));
            if ($user !== null && ! $user->isAdmin() && ! $user->role->can_process_inbox) {
                $validator->errors()->add('user_id', __('dms.inbox.errors_assign.cannot_process'));
            }
        }];
    }

    public function userId(): int
    {
        return $this->integer('user_id');
    }
}
