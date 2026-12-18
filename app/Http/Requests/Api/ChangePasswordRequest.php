<?php

namespace App\Http\Requests\Api;

use App\Models\User;
use App\Users\PasswordPolicy;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;

class ChangePasswordRequest extends FormRequest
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
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', PasswordPolicy::rule()],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $user = $this->user();

            if (! $user instanceof User || $validator->errors()->has('current_password')) {
                return;
            }

            if (! Hash::check((string) $this->input('current_password'), $user->getAuthPassword())) {
                $validator->errors()->add('current_password', __('dms.users.errors.wrong_current_password'));
            } elseif (! $validator->errors()->has('password') && Hash::check((string) $this->input('password'), $user->getAuthPassword())) {
                $validator->errors()->add('password', __('dms.users.errors.same_password'));
            }
        }];
    }
}
