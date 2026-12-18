<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class ActiveFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $active = $this->query('active');

        if (is_string($active) && in_array(strtolower($active), ['true', 'false'], true)) {
            $this->query->set('active', strtolower($active) === 'true' ? '1' : '0');
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['active' => ['nullable', 'boolean']];
    }

    public function activeFilter(): ?bool
    {
        return $this->filled('active') ? $this->boolean('active') : null;
    }
}
