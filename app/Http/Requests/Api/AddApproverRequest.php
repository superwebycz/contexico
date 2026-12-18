<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AddApproverRequest extends FormRequest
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

    public function userId(): int
    {
        return $this->integer('user_id');
    }
}
