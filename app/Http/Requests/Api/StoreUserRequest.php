<?php

namespace App\Http\Requests\Api;

use App\Models\Role;
use App\Users\PasswordPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', Rule::unique('users', 'email')],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')],
            'password' => ['nullable', 'string', PasswordPolicy::rule()],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => trim($this->input('email'))]);
        }
        if (! $this->has('role_id')) {
            $this->merge(['role_id' => $this->has('role') ? Role::legacyId($this->input('role')) : Role::defaultRole()?->id]);
        }
    }

    /**
     * @return array{name: string, email: string, role_id: int, password: string|null}
     */
    public function account(): array
    {
        /** @var array{name: string, email: string, role_id: int|string, password?: string|null} $data */
        $data = $this->validated();

        return ['name' => $data['name'], 'email' => $data['email'], 'role_id' => (int) $data['role_id'], 'password' => $data['password'] ?? null];
    }
}
