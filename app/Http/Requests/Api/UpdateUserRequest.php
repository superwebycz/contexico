<?php

namespace App\Http\Requests\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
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
        $user = $this->route('user');

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', Rule::unique('users', 'email')->ignore($user instanceof User ? $user->id : null)],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => trim($this->input('email'))]);
        }
        if (! $this->has('role_id') && $this->has('role')) {
            $this->merge(['role_id' => Role::legacyId($this->input('role'))]);
        }
    }

    /**
     * @return array{name: string, email: string, role_id: int}
     */
    public function account(): array
    {
        /** @var array{name: string, email: string, role_id: int|string} $data */
        $data = $this->validated();

        return ['name' => $data['name'], 'email' => $data['email'], 'role_id' => (int) $data['role_id']];
    }
}
